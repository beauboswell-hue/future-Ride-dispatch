import Component from '@glimmer/component';
import { tracked } from '@glimmer/tracking';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';
import { task } from 'ember-concurrency';
import { seriesOf } from '../../services/ride-series';
import { editingPickupTimezone, formatPickupTime, fromZonedInputValue, pickupTimezone, toZonedInputValue, zonedParts } from '../../utils/pickup-time';

/**
 * Dispatch Grid right-click menu (Limo Anywhere style, Phase 1).
 *
 * Rendered once by <DispatchGrid>. `@menu` is `{ row, x, y }` while the menu is open, otherwise null.
 * The Quick Edit and Logs overlays are owned here so they survive the menu closing.
 */

export const STATUS_OPTIONS = [
    { value: 'created', label: 'Created', codes: ['created', 'draft', 'pending', 'unassigned'] },
    { value: 'dispatched', label: 'Dispatched', codes: ['dispatched'] },
    { value: 'enroute_pickup', label: 'En Route', codes: ['enroute_pickup', 'enroute', 'driver_enroute', 'started'] },
    { value: 'on_location', label: 'On Location', codes: ['on_location', 'arrived'] },
    { value: 'pob', label: 'POB', codes: ['pob', 'in_progress', 'passenger_on_board'] },
    { value: 'completed', label: 'Completed', codes: ['completed'] },
    { value: 'canceled', label: 'Canceled', codes: ['canceled', 'cancelled'] },
];

const FULL_ORDER_INCLUDES = ['payload', 'driverAssigned', 'vehicleAssigned', 'orderConfig', 'customer', 'facilitator', 'trackingNumber', 'trackingStatuses'];

export function statusBucket(status) {
    const st = String(status || '').toLowerCase();
    const match = STATUS_OPTIONS.find((option) => option.codes.includes(st));
    return match ? match.value : st || 'created';
}

function statusLabel(status) {
    const bucket = statusBucket(status);
    return STATUS_OPTIONS.find((option) => option.value === bucket)?.label ?? bucket;
}

/**
 * Find a flight code such as "UA123" in the order notes ("Flight: United UA 123") or meta.
 * Only labeled flight fields are searched: free text (addresses, zip codes) produces false positives.
 */
export function extractFlightCode(order) {
    const candidates = [];
    const notes = typeof order?.notes === 'string' ? order.notes : '';
    for (const match of notes.matchAll(/flight(?:\s*(?:#|no\.?|number)\s*[:#-]?|\s*[:#-])\s*([^|\r\n]+)/gi)) {
        candidates.push(match[1]);
    }

    let meta = order?.meta;
    if (typeof meta === 'string') {
        try {
            meta = JSON.parse(meta);
        } catch {
            meta = null;
        }
    }
    if (meta && typeof meta === 'object') {
        for (const [key, value] of Object.entries(meta)) {
            if (/flight/i.test(key) && (typeof value === 'string' || typeof value === 'number')) {
                candidates.push(String(value));
            }
        }
    }

    for (const text of candidates) {
        // IATA (2 chars, may contain one digit) or ICAO (3 letters) airline code, then 1-4 digits.
        const match = String(text)
            .toUpperCase()
            .match(/\b([A-Z]{2,3}|[A-Z]\d|\d[A-Z])\s?-?(\d{1,4}[A-Z]?)\b/);
        if (match) {
            return `${match[1]}${match[2]}`;
        }
    }
    return null;
}

/*
 * Eastern-time formatting for activity and log timestamps. Pickup times use utils/pickup-time instead.
 * US rule: EDT (UTC-4) from the 2nd Sunday of March 2:00 local to the 1st Sunday of November 2:00 local, else EST (UTC-5).
 */
const MONTH_NAMES = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
const WEEKDAY_NAMES = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'];

function nthSundayUtc(year, month, n) {
    const firstWeekday = new Date(Date.UTC(year, month, 1)).getUTCDay();
    return 1 + ((7 - firstWeekday) % 7) + (n - 1) * 7;
}

export function easternOffsetHours(date) {
    const year = date.getUTCFullYear();
    const dstStart = Date.UTC(year, 2, nthSundayUtc(year, 2, 2), 7); // 2:00 EST
    const dstEnd = Date.UTC(year, 10, nthSundayUtc(year, 10, 1), 6); // 2:00 EDT
    const t = date.getTime();
    return t >= dstStart && t < dstEnd ? -4 : -5;
}

/** "Dec 9, 2026, 7:04 PM ET" (or "Wed, Dec 9, 2026, 7:04 PM ET" with weekday). */
export function formatEastern(value, { weekday = false } = {}) {
    const d = value instanceof Date ? value : value ? new Date(value) : null;
    if (!d || isNaN(d.getTime())) return null;
    const e = new Date(d.getTime() + easternOffsetHours(d) * 3600000);
    const hours = e.getUTCHours();
    const time = `${hours % 12 || 12}:${String(e.getUTCMinutes()).padStart(2, '0')} ${hours >= 12 ? 'PM' : 'AM'}`;
    const date = `${MONTH_NAMES[e.getUTCMonth()]} ${e.getUTCDate()}, ${e.getUTCFullYear()}`;
    return `${weekday ? `${WEEKDAY_NAMES[e.getUTCDay()]}, ` : ''}${date}, ${time} ET`;
}

function formatTimestamp(value) {
    return formatEastern(value);
}

function escapeHtml(value) {
    return String(value ?? '')
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#39;');
}

/**
 * Await a route transition but ignore TransitionAborted: Ember aborts and retries transitions
 * (e.g. on query-param changes) and swallows these rejections itself unless they are awaited.
 */
async function settleTransition(transition) {
    try {
        await transition;
    } catch (error) {
        if (error?.name !== 'TransitionAborted') {
            throw error;
        }
    }
}

function cleanText(value) {
    const s = value === null || value === undefined ? '' : String(value).trim();
    return s && !['-', 'n/a', 'null', 'undefined'].includes(s.toLowerCase()) ? s : '';
}

/** Swap the PICKUP:/DROPOFF: lines of a booking note for the return leg. */
function swapNoteLocations(notes) {
    if (typeof notes !== 'string') return notes;
    const pickup = notes.match(/^PICKUP:[^\n]*$/m);
    const dropoff = notes.match(/^DROPOFF:[^\n]*$/m);
    if (!pickup || !dropoff) return notes;
    const pickupValue = pickup[0].replace(/^PICKUP:/, '');
    const dropoffValue = dropoff[0].replace(/^DROPOFF:/, '');
    return notes.replace(pickup[0], '\u0000PICKUP').replace(dropoff[0], `DROPOFF:${pickupValue}`).replace('\u0000PICKUP', `PICKUP:${dropoffValue}`);
}

/* -------------------------------------------------------------------- Copy Pickup / Copy Drop-off */

const NO_ADDRESS_VALUES = ['n/a', 'na', 'none', 'tbd', 'as directed', 'as-directed', 'hourly', 'unspecified pickup', 'unspecified dropoff', 'no pickup specified', 'no dropoff specified'];

/**
 * Reduce a stored address to what a ride app's search box accepts:
 * no "PICKUP:"/"Pickup Location -" labels, coordinates, warnings or trailing country.
 */
export function cleanAddressForCopy(value) {
    let s = cleanText(value);
    if (!s) return '';
    s = s
        .replace(/^(?:pick[\s-]?up|drop[\s-]?off)\s*(?:location|destination|address)?\s*[:-]\s*/i, '')
        .replace(/\s*⚠️.*$/s, '')
        .replace(/\s*\(?coordinates:\s*[-\d.]+\s*,\s*[-\d.]+\)?/gi, '')
        .replace(/\s*,(\s*,)+/g, ',')
        .replace(/,\s*(?:united states(?: of america)?|usa|us)\s*$/i, '')
        .replace(/\s+/g, ' ')
        .replace(/^[\s,]+|[\s,]+$/g, '');
    return s && !NO_ADDRESS_VALUES.includes(s.toLowerCase()) ? s : '';
}

/** Address string for a place/waypoint record (sync relations on the payload model). */
function placeAddress(place) {
    if (!place) return '';
    const address = cleanAddressForCopy(place.address);
    if (address) return address;
    const composed = cleanAddressForCopy(
        [place.street1, place.street2, place.city, [place.province, place.postal_code].filter((part) => cleanText(part)).join(' ')]
            .map((part) => cleanText(part))
            .filter(Boolean)
            .join(', ')
    );
    if (composed) return composed;
    // Web bookings name places "<passenger> (Pickup)": never copy those.
    const name = cleanText(place.name);
    return name && !/\((?:pick[\s-]?up|drop[\s-]?off)\)\s*$/i.test(name) ? cleanAddressForCopy(name) : '';
}

function waypointList(payload) {
    const waypoints = payload?.waypoints;
    if (!waypoints) return [];
    return typeof waypoints.toArray === 'function' ? waypoints.toArray() : Array.from(waypoints);
}

function notesAddress(notes, kind) {
    if (typeof notes !== 'string') return '';
    const pattern = kind === 'pickup' ? /^\s*PICK[\s-]?UP\s*:[ \t]*(.*)$/im : /^\s*DROP[\s-]?OFF\s*:[ \t]*(.*)$/im;
    return cleanAddressForCopy(notes.match(pattern)?.[1]);
}

/**
 * Clean pickup or drop-off address for an order: payload place, then first/last waypoint,
 * then the PICKUP:/DROPOFF: line of the booking note. Empty string when there is none (e.g. hourly charter).
 */
export function orderAddress(order, kind) {
    const payload = order?.payload;
    const waypoints = waypointList(payload);
    let address = placeAddress(kind === 'pickup' ? payload?.pickup : payload?.dropoff);
    if (!address && waypoints.length) {
        const waypoint = kind === 'pickup' ? waypoints[0] : waypoints.length > 1 ? waypoints[waypoints.length - 1] : null;
        address = placeAddress(waypoint) || placeAddress(waypoint?.place);
    }
    return address || notesAddress(order?.notes, kind);
}

/** Copy text inside the click handler: async Clipboard API, falling back to a hidden textarea + execCommand. */
async function copyToClipboard(text) {
    if (navigator.clipboard?.writeText && window.isSecureContext) {
        try {
            await navigator.clipboard.writeText(text);
            return true;
        } catch {
            // fall through to the legacy path
        }
    }
    const textarea = document.createElement('textarea');
    textarea.value = text;
    textarea.setAttribute('readonly', '');
    textarea.style.cssText = 'position:fixed;top:0;left:0;width:1px;height:1px;opacity:0;';
    document.body.appendChild(textarea);
    textarea.select();
    let ok = false;
    try {
        ok = document.execCommand('copy');
    } catch {
        ok = false;
    }
    textarea.remove();
    return ok;
}

/* -------------------------------------------------------------------- Phase 2 option lists */

export const EMAIL_TEMPLATES = [
    { value: 'reservation_confirmation', label: 'Reservation Confirmation', audience: 'passenger' },
    { value: 'passenger_receipt', label: 'Passenger Receipt', audience: 'passenger' },
    { value: 'chauffeur_trip_sheet', label: 'Chauffeur Trip Sheet', audience: 'driver' },
];

export const PAYMENT_STATUS_OPTIONS = [
    { value: 'paid', label: 'Paid' },
    { value: 'authorized', label: 'Authorized' },
    { value: 'pending', label: 'Pending' },
    { value: 'comp', label: 'Comp' },
];

export const PAYMENT_METHOD_OPTIONS = [
    { value: 'card', label: 'Card' },
    { value: 'cash', label: 'Cash' },
    { value: 'corporate_account', label: 'Corporate Account' },
    { value: 'zelle_venmo', label: 'Zelle/Venmo' },
];

export const FAX_DOCUMENTS = [
    { value: 'trip_sheet', label: 'Trip Sheet' },
    { value: 'confirmation', label: 'Confirmation' },
];

/** Shown before the server has answered, and if the capabilities check itself fails. */
const MAIL_PENDING_MESSAGE = 'SMTP App Password pending — copy text or configure MAIL_PASSWORD in .env';
const CAPABILITIES_TTL_MS = 60000;
const EMAIL_PATTERN = /[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}/i;

function readMeta(order) {
    let meta = order?.meta;
    if (typeof meta === 'string') {
        try {
            meta = JSON.parse(meta);
        } catch {
            meta = null;
        }
    }
    return meta && typeof meta === 'object' ? meta : {};
}

function validEmail(value) {
    const s = cleanText(value);
    const match = s.match(EMAIL_PATTERN);
    return match ? match[0] : '';
}

/** Passenger email: customer record, then booking meta, then an "EMAIL:" line in the booking notes. */
export function findPassengerEmail(order) {
    const fromCustomer = validEmail(order?.customer?.email);
    if (fromCustomer) return fromCustomer;
    const meta = readMeta(order);
    for (const key of ['passenger_email', 'customer_email', 'email', 'contact_email']) {
        const found = validEmail(meta[key]);
        if (found) return found;
    }
    const notes = typeof order?.notes === 'string' ? order.notes : '';
    const labeled = notes.match(/e-?mail\s*:\s*([^\s|]+)/i);
    return labeled ? validEmail(labeled[1]) : '';
}

function paymentLabel(options, value) {
    return options.find((option) => option.value === value)?.label ?? value ?? '';
}

function formatMoney(amount) {
    const n = Number(amount);
    return amount === null || amount === undefined || amount === '' || isNaN(n) ? '' : n.toLocaleString('en-US', { style: 'currency', currency: 'USD' });
}

export default class DispatchGridContextMenuComponent extends Component {
    @service store;
    @service fetch;
    @service notifications;
    @service orderActions;
    @service orderCreation;
    @service rideSeries;

    statusOptions = STATUS_OPTIONS;
    emailTemplates = EMAIL_TEMPLATES;
    paymentStatusOptions = PAYMENT_STATUS_OPTIONS;
    paymentMethodOptions = PAYMENT_METHOD_OPTIONS;
    faxDocuments = FAX_DOCUMENTS;

    /** Quick Edit overlay state: { order, status, driver, vehicle, scheduledAt } */
    @tracked quickEdit = null;
    /** Logs overlay state: { order, entries, isLoading } */
    @tracked logs = null;
    /** Phase 2 overlays. Each is null while closed. */
    @tracked email = null;
    @tracked appDispatch = null;
    @tracked payment = null;
    @tracked fax = null;
    /** Ride Series submenu expanded inside the open menu. */
    @tracked seriesOpen = false;

    /** Cached GET dispatch-grid/capabilities: { value, at } */
    capabilitiesCache = null;

    menuElement = null;

    get row() {
        return this.args.menu?.row ?? null;
    }

    get order() {
        return this.row?.order ?? null;
    }

    get isClosedOrder() {
        const bucket = statusBucket(this.order?.status);
        return bucket === 'canceled' || bucket === 'completed';
    }

    get headerTitle() {
        const row = this.row;
        if (!row) return '';
        return cleanText(row.passenger?.name) || this.order?.tracking || this.order?.public_id || 'Ride';
    }

    get headerSubtitle() {
        const order = this.order;
        if (!order) return '';
        return [order.public_id, statusLabel(order.status), this.row?.formattedTime].filter(Boolean).join(' · ');
    }

    get menuItems() {
        const closed = this.isClosedOrder;
        return [
            { id: 'quick-edit', label: 'Quick Edit', icon: 'pen-to-square', action: this.openQuickEdit },
            { id: 'edit-reservation', label: 'Edit Reservation', icon: 'file-pen', action: this.editReservation },
            { id: 'assign-driver', label: 'Driver / Assign Chauffeur', icon: 'id-card', action: this.assignDriver, disabled: closed },
            { id: 'app-dispatch', label: 'App Dispatch', icon: 'mobile-screen-button', action: this.openAppDispatch, disabled: closed },
            { divider: true, id: 'd1' },
            { id: 'copy-trip', label: 'Copy Trip', icon: 'copy', action: this.copyTrip },
            { id: 'copy-pickup', label: 'Copy Pickup', icon: 'location-dot', action: this.copyPickup, disabled: !orderAddress(this.order, 'pickup') },
            { id: 'copy-dropoff', label: 'Copy Drop-off', icon: 'flag-checkered', action: this.copyDropoff, disabled: !orderAddress(this.order, 'dropoff') },
            { id: 'copy-return', label: 'Copy as Return', icon: 'right-left', action: this.copyAsReturn },
            { divider: true, id: 'd2' },
            { id: 'email', label: 'Email', icon: 'envelope', action: this.openEmail },
            { id: 'fax', label: 'Fax', icon: 'fax', action: this.openFax },
            { id: 'print', label: 'Print Trip Sheet / Greeting Sign', icon: 'print', action: this.printTripSheet },
            { id: 'flight', label: 'Flight Tracker', icon: 'plane', action: this.openFlightTracker },
            { divider: true, id: 'd3' },
            { id: 'settle-payment', label: 'Settle Payment', icon: 'credit-card', action: this.openSettlePayment },
            { id: 'logs', label: 'Reservation & Dispatch Logs', icon: 'clock-rotate-left', action: this.openLogs },
            { divider: true, id: 'd4' },
            ...this.seriesMenuItems,
            { divider: true, id: 'd5' },
            { id: 'cancel', label: 'Cancel Trip', icon: 'ban', action: this.cancelTrip, danger: true, disabled: closed },
        ];
    }

    /** "Ride Series ▸" parent; its items show indented below it while expanded. */
    get seriesMenuItems() {
        const order = this.order;
        const series = seriesOf(order);
        const parent = {
            id: 'ride-series',
            label: series ? `Ride Series (${series.label.replace(' ride series', '')})` : 'Ride Series',
            icon: 'repeat',
            submenu: true,
            expanded: this.seriesOpen,
            action: this.toggleSeriesMenu,
        };
        if (!this.seriesOpen) return [parent];

        const children = [
            {
                id: 'series-make',
                label: 'Make Series…',
                icon: 'calendar-plus',
                child: true,
                action: this.makeSeries,
                disabled: !this.rideSeries.canMakeSeries(order),
                title: series ? 'This ride is already in a series.' : null,
            },
        ];
        if (series) {
            children.push(
                { id: 'series-cancel', label: 'Cancel Series…', icon: 'ban', child: true, danger: true, action: this.cancelSeries },
                { id: 'series-skip', label: 'Skip This Ride', icon: 'forward', child: true, action: this.skipRide, disabled: !this.rideSeries.canSkip(order) }
            );
        }
        return [parent, ...children];
    }

    @action toggleSeriesMenu() {
        this.seriesOpen = !this.seriesOpen;
        // Re-fit the taller/shorter menu on screen and keep focus on the parent item.
        requestAnimationFrame(() => {
            if (!this.menuElement) return;
            this.positionMenu(this.menuElement);
            this.menuElement.querySelector('[data-action="' + (this.seriesOpen ? 'series-make' : 'ride-series') + '"]')?.focus({ preventScroll: true });
        });
    }

    @action makeSeries(row) {
        this.rideSeries.makeSeries(row.order, { onDone: () => this.notifyChanged(row.order) });
    }

    @action cancelSeries(row) {
        this.rideSeries.cancelSeries(row.order, { onDone: () => this.notifyChanged(row.order) });
    }

    @action skipRide(row) {
        this.rideSeries.skip(row.order, { onDone: () => this.notifyChanged(row.order) });
    }

    /* ---------------------------------------------------------------- menu lifecycle */

    @action setupMenu(element) {
        this.menuElement = element;
        this.seriesOpen = false;
        this.positionMenu(element);
        document.addEventListener('mousedown', this.onDocumentMouseDown, true);
        document.addEventListener('keydown', this.onDocumentKeyDown, true);
        document.addEventListener('scroll', this.close, true);
        window.addEventListener('resize', this.close);
        window.addEventListener('blur', this.close);
        element.querySelector('[role="menuitem"]:not([disabled])')?.focus({ preventScroll: true });
    }

    @action teardownMenu() {
        this.menuElement = null;
        document.removeEventListener('mousedown', this.onDocumentMouseDown, true);
        document.removeEventListener('keydown', this.onDocumentKeyDown, true);
        document.removeEventListener('scroll', this.close, true);
        window.removeEventListener('resize', this.close);
        window.removeEventListener('blur', this.close);
    }

    /** Keep the menu fully on screen: flip left/up when the cursor is near the right/bottom edge. */
    @action positionMenu(element) {
        const { x = 0, y = 0 } = this.args.menu ?? {};
        const margin = 8;
        const rect = element.getBoundingClientRect();
        let left = x;
        let top = y;
        if (left + rect.width + margin > window.innerWidth) left = Math.max(margin, x - rect.width);
        if (top + rect.height + margin > window.innerHeight) top = Math.max(margin, window.innerHeight - rect.height - margin);
        element.style.left = `${left}px`;
        element.style.top = `${top}px`;
        element.style.visibility = 'visible';
    }

    @action onDocumentMouseDown(event) {
        if (this.menuElement && !this.menuElement.contains(event.target)) {
            this.close();
        }
    }

    @action onDocumentKeyDown(event) {
        if (event.key === 'Escape') {
            event.stopPropagation();
            this.close();
            return;
        }
        const focusedAction = document.activeElement?.dataset?.action || '';
        if ((event.key === 'ArrowRight' && focusedAction === 'ride-series' && !this.seriesOpen) || (event.key === 'ArrowLeft' && this.seriesOpen && (focusedAction === 'ride-series' || focusedAction.startsWith('series-')))) {
            event.preventDefault();
            this.toggleSeriesMenu();
            return;
        }
        if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
            event.preventDefault();
            const items = [...(this.menuElement?.querySelectorAll('[role="menuitem"]:not([disabled])') ?? [])];
            if (!items.length) return;
            const index = items.indexOf(document.activeElement);
            const next = event.key === 'ArrowDown' ? (index + 1) % items.length : (index - 1 + items.length) % items.length;
            items[next].focus();
        }
    }

    @action close() {
        if (typeof this.args.onClose === 'function') {
            this.args.onClose();
        }
    }

    @action suppressContextMenu(event) {
        event.preventDefault();
    }

    @action runItem(item) {
        if (item.disabled) return;
        if (item.submenu) {
            item.action();
            return;
        }
        const row = this.row;
        this.close();
        if (row) {
            item.action(row);
        }
    }

    /* ---------------------------------------------------------------- helpers */

    async loadFullOrder(order) {
        try {
            return await this.store.queryRecord('order', { public_id: order.public_id, single: true, with: FULL_ORDER_INCLUDES });
        } catch (error) {
            this.notifications.serverError(error);
            return null;
        }
    }

    notifyChanged(order) {
        if (typeof this.args.onOrderChanged === 'function') {
            this.args.onOrderChanged(order);
        }
    }

    /* ---------------------------------------------------------------- Quick Edit */

    @action async openQuickEdit(row) {
        const order = await this.loadFullOrder(row.order);
        if (!order) return;
        this.quickEdit = {
            order,
            title: cleanText(row.passenger?.name) || order.tracking,
            status: statusBucket(order.status),
            driver: order.driver_assigned ?? null,
            vehicle: order.vehicle_assigned ?? null,
            timezone: editingPickupTimezone(order),
            scheduledAt: toZonedInputValue(order.scheduled_at, editingPickupTimezone(order)),
        };
    }

    /** Timezone abbreviation of the time being edited, e.g. "EST". */
    get quickEditZone() {
        const { scheduledAt, timezone } = this.quickEdit ?? {};
        return timezone ? zonedParts(fromZonedInputValue(scheduledAt, timezone) ?? new Date(), timezone)?.zone : null;
    }

    @action closeQuickEdit() {
        if (this.saveQuickEdit.isRunning) return;
        this.quickEdit = null;
    }

    @action setQuickEditField(field, value) {
        const next = value?.target ? value.target.value : value;
        this.quickEdit = { ...this.quickEdit, [field]: next ?? null };
    }

    @action onOverlayKeyDown(close, event) {
        if (event.key === 'Escape') {
            event.stopPropagation();
            close();
        }
    }

    @task *saveQuickEdit(event) {
        event?.preventDefault?.();
        const { order, status, driver, vehicle, scheduledAt, timezone } = this.quickEdit;

        // 1. Driver / vehicle / pickup time go through a normal order save, like Fleet-Ops' own edit modal.
        const currentDriverId = order.driver_assigned?.id ?? null;
        const currentVehicleId = order.vehicle_assigned?.id ?? null;
        // Typed in the pickup's timezone, not the browser's.
        const nextScheduled = fromZonedInputValue(scheduledAt, timezone);
        const scheduleChanged = toZonedInputValue(order.scheduled_at, timezone) !== (scheduledAt || '');
        const driverChanged = (driver?.id ?? null) !== currentDriverId;
        const vehicleChanged = (vehicle?.id ?? null) !== currentVehicleId;

        try {
            if (driverChanged || vehicleChanged || scheduleChanged) {
                if (driverChanged) {
                    order.set('driver_assigned', driver);
                    if (!driver) order.set('driver_assigned_uuid', null);
                }
                if (vehicleChanged) {
                    order.set('vehicle_assigned', vehicle);
                    if (!vehicle) order.set('vehicle_assigned_uuid', null);
                }
                if (scheduleChanged) {
                    order.set('scheduled_at', nextScheduled);
                }
                yield order.save();
            }
        } catch (error) {
            order.rollbackAttributes?.();
            this.notifications.serverError(error);
            return;
        }

        // 2. Status changes go through the order's activity flow, the same way the Kanban board moves cards.
        const statusChanged = status !== statusBucket(order.status);
        if (statusChanged) {
            const applied = yield this.applyStatus(order, status);
            if (!applied) {
                this.notifyChanged(order);
                return;
            }
        }

        if (driverChanged || vehicleChanged || scheduleChanged || statusChanged) {
            this.notifications.success(`${order.tracking ?? order.public_id} updated.`);
        }
        this.notifyChanged(order);
        this.quickEdit = null;
    }

    async applyStatus(order, target) {
        const option = STATUS_OPTIONS.find((o) => o.value === target);
        try {
            if (target === 'canceled') {
                await this.fetch.patch('orders/cancel', { order: order.id });
                order.set('status', 'canceled');
                return true;
            }

            const nextActivities = await this.fetch.get(`orders/next-activity/${order.id}`);
            const activity = Array.isArray(nextActivities) ? nextActivities.find((a) => option.codes.includes(String(a.code || '').toLowerCase())) : null;
            if (activity) {
                await this.fetch.patch(`orders/update-activity/${order.id}`, { activity });
                order.set('status', activity.code || target);
                return true;
            }

            if (target === 'dispatched' && statusBucket(order.status) === 'created') {
                await this.fetch.patch('orders/dispatch', { order: order.id });
                order.set('status', 'dispatched');
                return true;
            }

            const allowed = Array.isArray(nextActivities) ? nextActivities.map((a) => statusLabel(a.code) || a.status).filter(Boolean) : [];
            this.notifications.warning(
                `Can't move ${order.tracking ?? order.public_id} from ${statusLabel(order.status)} to ${option.label}.` +
                    (allowed.length ? ` Next allowed: ${[...new Set(allowed)].join(', ')}.` : '')
            );
            return false;
        } catch (error) {
            this.notifications.serverError(error);
            return false;
        }
    }

    /* ---------------------------------------------------------------- Edit / Assign / Cancel */

    @action async editReservation(row) {
        const order = await this.loadFullOrder(row.order);
        if (!order) return;
        await settleTransition(this.orderActions.transition.view(order));
        this.orderActions.editOrderDetails(order);
    }

    @action async assignDriver(row) {
        const order = await this.loadFullOrder(row.order);
        if (order) {
            await this.orderActions.assignDriver(order);
        }
    }

    @action async cancelTrip(row) {
        const order = await this.loadFullOrder(row.order);
        if (order) {
            this.orderActions.cancel(order);
        }
    }

    /* ---------------------------------------------------------------- Copy Trip / Copy as Return */

    @action copyTrip(row) {
        return this.copyOrder(row, false);
    }

    @action copyAsReturn(row) {
        return this.copyOrder(row, true);
    }

    /* ---------------------------------------------------------------- Copy Pickup / Copy Drop-off */

    @action copyPickup(row) {
        return this.copyAddress(row, 'pickup');
    }

    @action copyDropoff(row) {
        return this.copyAddress(row, 'dropoff');
    }

    // Runs synchronously from the menu click (payload relations are sync), so the clipboard write keeps the user gesture.
    async copyAddress(row, kind) {
        const label = kind === 'pickup' ? 'Pickup' : 'Drop-off';
        const address = orderAddress(row?.order, kind);
        if (!address) {
            this.notifications.info(`No ${label.toLowerCase()} address on ${row?.order?.public_id ?? 'this order'}.`);
            return;
        }
        if (await copyToClipboard(address)) {
            this.notifications.success(`${label} address copied`);
        } else {
            this.notifications.warning(`Could not access the clipboard. ${label}: ${address}`);
        }
    }

    async copyOrder(row, isReturn) {
        const source = await this.loadFullOrder(row.order);
        if (!source) return;

        const pickup = source.payload?.pickup ?? null;
        const dropoff = source.payload?.dropoff ?? null;
        const payload = this.store.createRecord('payload', {
            type: source.payload?.type ?? source.type,
            pickup: isReturn ? dropoff : pickup,
            dropoff: isReturn ? pickup : dropoff,
        });

        const meta = source.meta && typeof source.meta === 'object' ? { ...source.meta } : {};
        meta.copied_from = source.public_id;
        if (isReturn) meta.return_of = source.public_id;

        this.orderCreation.setPendingDraft({
            payload,
            customer: source.customer ?? null,
            customer_type: source.customer_type,
            facilitator: source.facilitator ?? null,
            facilitator_type: source.facilitator_type,
            order_config: source.order_config ?? null,
            order_config_uuid: source.order_config_uuid,
            type: source.type,
            vehicle_assigned: source.vehicle_assigned ?? null,
            notes: isReturn ? swapNoteLocations(source.notes) : source.notes,
            meta,
            // A copy keeps the pickup time; a return leg needs a new time from the dispatcher.
            scheduled_at: isReturn ? null : source.scheduled_at,
        });

        await settleTransition(this.orderActions.transition.create());
        this.notifications.info(
            isReturn ? `Return trip for ${source.public_id}: pickup and drop-off swapped. Set the pickup time, then save.` : `Copy of ${source.public_id} ready. Review, then save.`
        );
    }

    /* ---------------------------------------------------------------- Print */

    @action printTripSheet(row) {
        // Open synchronously so popup blockers treat it as a user action.
        const win = window.open('', '_blank', 'width=900,height=1000');
        if (!win) {
            this.notifications.warning('Allow pop-ups for the console to print trip sheets.');
            return;
        }
        win.document.open();
        win.document.write(this.buildPrintHtml(row));
        win.document.close();
    }

    buildPrintHtml(row) {
        const order = row.order;
        const name = cleanText(row.passenger?.name) || 'Guest';
        const phone = cleanText(row.passenger?.phone);
        const pickup = [cleanText(row.pickup?.name), cleanText(row.pickup?.address)].filter((v, i, a) => v && a.indexOf(v) === i).join(' — ');
        const dropoff = [cleanText(row.dropoff?.name), cleanText(row.dropoff?.address)].filter((v, i, a) => v && a.indexOf(v) === i).join(' — ');
        const flight = extractFlightCode(order);
        const vehicle = cleanText(row.vehicleChoice) || cleanText(row.vehicle?.type);
        const plate = cleanText(row.vehicle?.plate);
        const driver = cleanText(row.driver?.name);
        const when = formatPickupTime(order.scheduled_at, pickupTimezone(order), { full: true }) || cleanText(row.formattedTime);
        const notes = cleanText(order.notes);
        const field = (label, value) => `<tr><th>${escapeHtml(label)}</th><td>${value ? escapeHtml(value) : '<span class="muted">—</span>'}</td></tr>`;

        return `<!DOCTYPE html>
<html lang="en"><head><meta charset="utf-8"><title>Trip Sheet ${escapeHtml(order.public_id)}</title>
<style>
  * { box-sizing: border-box; }
  body { font-family: -apple-system, "Segoe UI", Roboto, Helvetica, Arial, sans-serif; color: #111; margin: 0; padding: 32px; }
  h1 { font-size: 20px; margin: 0 0 4px; } .sub { color: #555; font-size: 13px; margin-bottom: 20px; }
  table { width: 100%; border-collapse: collapse; font-size: 14px; }
  th { text-align: left; width: 150px; padding: 8px 12px 8px 0; color: #444; vertical-align: top; font-weight: 600; }
  td { padding: 8px 0; border-bottom: 1px solid #e5e7eb; }
  .muted { color: #9ca3af; } pre { white-space: pre-wrap; font: 12px/1.5 ui-monospace, Menlo, monospace; background: #f9fafb; border: 1px solid #e5e7eb; padding: 12px; border-radius: 6px; }
  .sign { page-break-before: always; height: calc(100vh - 64px); display: flex; flex-direction: column; align-items: center; justify-content: center; text-align: center; }
  .sign .welcome { font-size: 28px; letter-spacing: .3em; text-transform: uppercase; color: #444; }
  .sign .name { font-size: 96px; font-weight: 800; line-height: 1.05; margin: 24px 0; word-break: break-word; }
  .sign .brand { font-size: 24px; letter-spacing: .2em; text-transform: uppercase; color: #444; }
  .actions { margin-bottom: 20px; } @media print { .actions { display: none; } body { padding: 0; } .sign { height: 100vh; } }
</style></head>
<body>
  <div class="actions"><button onclick="window.print()">Print</button></div>
  <section>
    <h1>Trip Sheet</h1>
    <div class="sub">${escapeHtml(order.public_id)}${order.tracking ? ` · ${escapeHtml(order.tracking)}` : ''} · ${escapeHtml(statusLabel(order.status))}</div>
    <table>
      ${field('Pickup time', when)}
      ${field('Passenger', name)}
      ${field('Phone', phone)}
      ${field('Passengers', cleanText(row.paxCount))}
      ${field('Child seats', cleanText(row.childSeatsCount))}
      ${field('Flight', flight)}
      ${field('Pickup', pickup)}
      ${field('Drop-off', dropoff)}
      ${field('Vehicle', [vehicle, plate].filter(Boolean).join(' · '))}
      ${field('Chauffeur', driver)}
    </table>
    ${notes ? `<h1 style="margin-top:24px;font-size:16px">Notes</h1><pre>${escapeHtml(notes)}</pre>` : ''}
  </section>
  <section class="sign">
    <div class="welcome">Welcome</div>
    <div class="name">${escapeHtml(name)}</div>
    <div class="brand">Future Limo</div>
  </section>
  <script>window.addEventListener('load', function () { setTimeout(function () { window.focus(); window.print(); }, 150); });</script>
</body></html>`;
    }

    /* ---------------------------------------------------------------- Flight Tracker */

    @action openFlightTracker(row) {
        const code = extractFlightCode(row.order);
        if (!code) {
            this.notifications.info(`No flight number found on ${row.order.public_id}.`);
            return;
        }
        window.open(`https://www.flightaware.com/live/flight/${encodeURIComponent(code)}`, '_blank', 'noopener');
    }

    /* ---------------------------------------------------------------- Logs */

    @action async openLogs(row) {
        this.logs = { order: row.order, title: cleanText(row.passenger?.name) || row.order.public_id, entries: [], isLoading: true };
        const order = await this.loadFullOrder(row.order);
        if (!order) {
            this.logs = null;
            return;
        }
        try {
            await order.loadTrackingActivity();
        } catch (error) {
            this.notifications.serverError(error);
        }
        if (this.logs?.order !== row.order) return;
        this.logs = { ...this.logs, order, entries: this.buildLogEntries(order), isLoading: false };
    }

    buildLogEntries(order) {
        const entries = [];
        const push = (at, title, detail, kind) => {
            const time = at instanceof Date ? at : at ? new Date(at) : null;
            if (time && !isNaN(time.getTime())) {
                entries.push({ time, when: formatTimestamp(time), title, detail, kind });
            }
        };

        push(order.created_at, 'Reservation created', order.created_by_name ? `by ${order.created_by_name}` : null, 'reservation');
        for (const status of order.tracking_statuses?.toArray?.() ?? order.tracking_statuses ?? []) {
            push(status.created_at, status.status || statusLabel(status.code), [status.code, status.details].filter(Boolean).join(' — '), 'dispatch');
        }
        if (order.updated_at && Math.abs(new Date(order.updated_at) - new Date(order.created_at)) > 60000) {
            push(order.updated_at, 'Reservation last updated', order.updated_by_name ? `by ${order.updated_by_name}` : null, 'reservation');
        }
        return entries.sort((a, b) => a.time - b.time);
    }

    @action closeLogs() {
        this.logs = null;
    }

    /* ================================================================ Phase 2 */

    /** Which outbound channels the server can use right now (SMTP, Twilio, fax). Cached for a minute. */
    async loadCapabilities() {
        const cached = this.capabilitiesCache;
        if (cached && Date.now() - cached.at < CAPABILITIES_TTL_MS) {
            return cached.value;
        }
        try {
            const value = await this.fetch.get('dispatch-grid/capabilities');
            this.capabilitiesCache = { value, at: Date.now() };
            return value;
        } catch {
            return null;
        }
    }

    /** Plain-text trip fields shared by the email templates. Empty values are left out of the text. */
    tripDetails(row, order) {
        const meta = readMeta(order);
        const place = (p) => [cleanText(p?.name), cleanText(p?.address)].filter((v, i, a) => v && a.indexOf(v) === i).join(' — ');
        return {
            id: order.public_id,
            name: cleanText(row.passenger?.name) || cleanText(order.customer?.name) || 'Guest',
            phone: cleanText(row.passenger?.phone),
            when: formatPickupTime(order.scheduled_at, pickupTimezone(order), { full: true }) || cleanText(row.formattedTime),
            pickup: place(row.pickup),
            dropoff: place(row.dropoff),
            flight: extractFlightCode(order),
            vehicle: cleanText(row.vehicleChoice) || cleanText(row.vehicle?.type),
            pax: cleanText(row.paxCount),
            seats: cleanText(row.childSeatsCount),
            driver: cleanText(order.driver_assigned?.name) || cleanText(row.driver?.name),
            notes: cleanText(order.notes),
            payment: meta.payment && typeof meta.payment === 'object' ? meta.payment : null,
        };
    }

    buildEmail(templateId, row, order) {
        const t = this.tripDetails(row, order);
        const lines = (pairs) =>
            pairs
                .filter(([, value]) => value)
                .map(([label, value]) => `${label}: ${value}`)
                .join('\n');

        if (templateId === 'chauffeur_trip_sheet') {
            return {
                to: validEmail(order.driver_assigned?.email),
                subject: `Trip Sheet ${t.id}${t.when ? ` — ${t.when}` : ''}`,
                body: [
                    `Hello${t.driver ? ` ${t.driver}` : ''},`,
                    '',
                    'Here is your trip sheet:',
                    '',
                    lines([
                        ['Reservation', t.id],
                        ['Pickup time', t.when],
                        ['Passenger', t.name],
                        ['Passenger phone', t.phone],
                        ['Passengers', t.pax],
                        ['Child seats', t.seats],
                        ['Flight', t.flight],
                        ['Pickup', t.pickup],
                        ['Drop-off', t.dropoff],
                        ['Vehicle', t.vehicle],
                    ]),
                    t.notes ? `\nNotes:\n${t.notes}` : '',
                    '',
                    'Future Limo Dispatch',
                ].join('\n'),
            };
        }

        if (templateId === 'passenger_receipt') {
            const p = t.payment;
            return {
                to: findPassengerEmail(order),
                subject: `Future Limo Receipt — ${t.id}`,
                body: [
                    `Dear ${t.name},`,
                    '',
                    'Thank you for riding with Future Limo. Here is your receipt:',
                    '',
                    lines([
                        ['Reservation', t.id],
                        ['Trip date', t.when],
                        ['Pickup', t.pickup],
                        ['Drop-off', t.dropoff],
                        ['Vehicle', t.vehicle],
                        ['Amount', p ? formatMoney(p.amount) : ''],
                        ['Payment status', p ? paymentLabel(PAYMENT_STATUS_OPTIONS, p.status) : ''],
                        ['Payment method', p ? paymentLabel(PAYMENT_METHOD_OPTIONS, p.method) : ''],
                    ]),
                    '',
                    'We look forward to serving you again.',
                    '',
                    'Future Limo',
                ].join('\n'),
            };
        }

        return {
            to: findPassengerEmail(order),
            subject: `Future Limo Reservation Confirmation — ${t.id}`,
            body: [
                `Dear ${t.name},`,
                '',
                'Thank you for choosing Future Limo. Your reservation is confirmed:',
                '',
                lines([
                    ['Confirmation #', t.id],
                    ['Pickup time', t.when],
                    ['Pickup', t.pickup],
                    ['Drop-off', t.dropoff],
                    ['Vehicle', t.vehicle],
                    ['Passengers', t.pax],
                    ['Flight', t.flight],
                ]),
                '',
                'If anything changes, simply reply to this email.',
                '',
                'Future Limo',
            ].join('\n'),
        };
    }

    /** Shared result handling: 2xx answers carry a status; non-2xx reject with Error(message). */
    errorMessage(error) {
        return error?.message || (typeof error === 'string' ? error : 'Request failed. Please try again.');
    }

    /* ---------------------------------------------------------------- Email */

    @action async openEmail(row) {
        const order = await this.loadFullOrder(row.order);
        if (!order) return;
        const templateId = EMAIL_TEMPLATES[0].value;
        this.email = { row, order, template: templateId, ...this.buildEmail(templateId, row, order), notice: null, capabilities: null };
        const capabilities = await this.loadCapabilities();
        if (this.email?.order === order) {
            const mail = capabilities?.mail;
            this.email = {
                ...this.email,
                capabilities,
                notice: mail && mail.configured ? null : { tone: 'warning', text: mail?.message || MAIL_PENDING_MESSAGE },
            };
        }
    }

    @action closeEmail() {
        if (this.sendEmail.isRunning) return;
        this.email = null;
    }

    /** Switching template re-fills To/Subject/Body for that audience (passenger or chauffeur). */
    @action setEmailTemplate(event) {
        const template = event?.target ? event.target.value : event;
        const { row, order } = this.email;
        this.email = { ...this.email, template, ...this.buildEmail(template, row, order) };
    }

    @action setEmailField(field, event) {
        this.email = { ...this.email, [field]: event?.target ? event.target.value : event };
    }

    @action async copyEmailText() {
        const { to, subject, body } = this.email;
        const text = `To: ${to || ''}\nSubject: ${subject || ''}\n\n${body || ''}`;
        try {
            await navigator.clipboard.writeText(text);
            this.notifications.success('Email text copied to the clipboard.');
        } catch {
            this.notifications.warning('Could not access the clipboard. Select the message text and copy it manually.');
        }
    }

    @task *sendEmail(event) {
        event?.preventDefault?.();
        const { order, to, subject, body, template } = this.email;
        try {
            const result = yield this.fetch.post(`dispatch-grid/orders/${order.public_id}/email`, { to, subject, body, template });
            if (result?.status === 'sent') {
                this.notifications.success(result.message);
                this.email = null;
                return;
            }
            this.email = { ...this.email, notice: { tone: result?.status === 'pending' ? 'warning' : 'error', text: result?.message || 'The email was not sent.' } };
        } catch (error) {
            this.email = { ...this.email, notice: { tone: 'error', text: this.errorMessage(error) } };
        }
    }

    /* ---------------------------------------------------------------- App Dispatch */

    @action async openAppDispatch(row) {
        const order = await this.loadFullOrder(row.order);
        if (!order) return;
        const driver = order.driver_assigned ?? null;
        this.appDispatch = {
            row,
            order,
            driver,
            driverName: cleanText(driver?.name),
            driverPhone: cleanText(driver?.phone),
            alreadyDispatched: Boolean(order.dispatched),
            smsConfigured: null,
            notice: driver ? null : { tone: 'warning', text: `No chauffeur is assigned to ${order.public_id} yet. Assign a chauffeur first, then App Dispatch.` },
        };
        const capabilities = await this.loadCapabilities();
        if (this.appDispatch?.order === order) {
            this.appDispatch = { ...this.appDispatch, smsConfigured: Boolean(capabilities?.sms?.configured) };
        }
    }

    @action closeAppDispatch() {
        if (this.runAppDispatch.isRunning) return;
        this.appDispatch = null;
    }

    /** From the "no chauffeur" notice: hand over to the Phase 1 Assign Chauffeur flow. */
    @action assignFromAppDispatch() {
        const row = this.appDispatch?.row;
        this.appDispatch = null;
        if (row) this.assignDriver(row);
    }

    @task *runAppDispatch(event) {
        event?.preventDefault?.();
        const { order } = this.appDispatch;
        try {
            const result = yield this.fetch.post(`dispatch-grid/orders/${order.public_id}/app-dispatch`, {});
            if (result?.status === 'ok' || result?.status === 'partial') {
                if (result.order_status) order.set('status', result.order_status);
                if (result.dispatched) order.set('dispatched', true);
                this.notifications[result.status === 'ok' ? 'success' : 'warning'](result.message);
                this.notifyChanged(order);
                this.appDispatch = null;
                return;
            }
            this.appDispatch = { ...this.appDispatch, notice: { tone: 'warning', text: result?.message || 'The order was not dispatched.' } };
        } catch (error) {
            this.appDispatch = { ...this.appDispatch, notice: { tone: 'error', text: this.errorMessage(error) } };
        }
    }

    /* ---------------------------------------------------------------- Settle Payment */

    @action async openSettlePayment(row) {
        const order = await this.loadFullOrder(row.order);
        if (!order) return;
        const current = readMeta(order).payment;
        const ledger = readMeta(order).payment_ledger;
        const last = current && typeof current === 'object' ? current : null;
        this.payment = {
            row,
            order,
            title: cleanText(row.passenger?.name) || order.public_id,
            status: last?.status || 'paid',
            method: last?.method || 'card',
            amount: last?.amount ?? '',
            reference: last?.reference || '',
            last: last
                ? `${paymentLabel(PAYMENT_STATUS_OPTIONS, last.status)} · ${paymentLabel(PAYMENT_METHOD_OPTIONS, last.method)}${last.amount !== null && last.amount !== undefined ? ` · ${formatMoney(last.amount)}` : ''}${
                      last.settled_at ? ` · ${formatTimestamp(last.settled_at)}` : ''
                  }${last.settled_by ? ` by ${last.settled_by}` : ''}`
                : null,
            ledgerCount: Array.isArray(ledger) ? ledger.length : 0,
            notice: null,
        };
    }

    @action closeSettlePayment() {
        if (this.savePayment.isRunning) return;
        this.payment = null;
    }

    @action setPaymentField(field, event) {
        this.payment = { ...this.payment, [field]: event?.target ? event.target.value : event, notice: null };
    }

    @task *savePayment(event) {
        event?.preventDefault?.();
        const { order, status, method, amount, reference } = this.payment;
        try {
            const result = yield this.fetch.post(`dispatch-grid/orders/${order.public_id}/settle-payment`, { status, method, amount, reference });
            if (result?.status === 'saved') {
                if (result.meta) order.set('meta', result.meta);
                this.notifications.success(result.message);
                this.notifyChanged(order);
                this.payment = null;
                return;
            }
            this.payment = { ...this.payment, notice: { tone: 'error', text: result?.message || 'The payment was not saved.' } };
        } catch (error) {
            this.payment = { ...this.payment, notice: { tone: 'error', text: this.errorMessage(error) } };
        }
    }

    /* ---------------------------------------------------------------- Fax */

    @action async openFax(row) {
        this.fax = { row, order: row.order, number: '', document: FAX_DOCUMENTS[0].value, configured: null, notice: null };
        const capabilities = await this.loadCapabilities();
        if (this.fax?.row === row) {
            const configured = Boolean(capabilities?.fax?.configured);
            this.fax = { ...this.fax, configured, notice: configured ? null : { tone: 'warning', text: capabilities?.fax?.message || 'Fax gateway not configured' } };
        }
    }

    @action closeFax() {
        if (this.sendFax.isRunning) return;
        this.fax = null;
    }

    @action setFaxField(field, event) {
        this.fax = { ...this.fax, [field]: event?.target ? event.target.value : event };
    }

    /** Fallback when no fax gateway exists: the Phase 1 printable trip sheet (opened synchronously for popup blockers). */
    @action printInsteadOfFax() {
        const row = this.fax?.row;
        this.fax = null;
        if (row) this.printTripSheet(row);
    }

    @task *sendFax(event) {
        event?.preventDefault?.();
        const { order, number, document: documentType } = this.fax;
        const digits = String(number || '').replace(/\D/g, '');
        if (digits.length < 10) {
            this.fax = { ...this.fax, notice: { tone: 'error', text: 'Enter a 10-digit destination fax number.' } };
            return;
        }
        try {
            const result = yield this.fetch.post(`dispatch-grid/orders/${order.public_id}/fax`, { number: digits, document: documentType });
            if (result?.status === 'sent') {
                this.notifications.success(result.message);
                this.fax = null;
                return;
            }
            this.fax = {
                ...this.fax,
                configured: result?.status === 'not_configured' ? false : this.fax.configured,
                notice: { tone: 'warning', text: result?.message || 'The fax was not sent.' },
            };
        } catch (error) {
            this.fax = { ...this.fax, notice: { tone: 'error', text: this.errorMessage(error) } };
        }
    }
}
