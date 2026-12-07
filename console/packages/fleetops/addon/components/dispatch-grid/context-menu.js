import Component from '@glimmer/component';
import { tracked } from '@glimmer/tracking';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';
import { task } from 'ember-concurrency';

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

function toDateTimeLocal(value) {
    const d = value instanceof Date ? value : value ? new Date(value) : null;
    if (!d || isNaN(d.getTime())) return '';
    const pad = (n) => String(n).padStart(2, '0');
    return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}T${pad(d.getHours())}:${pad(d.getMinutes())}`;
}

function formatTimestamp(value) {
    const d = value instanceof Date ? value : value ? new Date(value) : null;
    if (!d || isNaN(d.getTime())) return null;
    return d.toLocaleString('en-US', { month: 'short', day: 'numeric', year: 'numeric', hour: 'numeric', minute: '2-digit' });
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

export default class DispatchGridContextMenuComponent extends Component {
    @service store;
    @service fetch;
    @service notifications;
    @service orderActions;
    @service orderCreation;

    statusOptions = STATUS_OPTIONS;

    /** Quick Edit overlay state: { order, status, driver, vehicle, scheduledAt } */
    @tracked quickEdit = null;
    /** Logs overlay state: { order, entries, isLoading } */
    @tracked logs = null;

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
        return cleanText(row.passenger?.name) || this.order?.tracking || this.order?.public_id || 'Order';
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
            { divider: true, id: 'd1' },
            { id: 'copy-trip', label: 'Copy Trip', icon: 'copy', action: this.copyTrip },
            { id: 'copy-return', label: 'Copy as Return', icon: 'right-left', action: this.copyAsReturn },
            { divider: true, id: 'd2' },
            { id: 'print', label: 'Print Trip Sheet / Greeting Sign', icon: 'print', action: this.printTripSheet },
            { id: 'flight', label: 'Flight Tracker', icon: 'plane', action: this.openFlightTracker },
            { id: 'logs', label: 'Reservation & Dispatch Logs', icon: 'clock-rotate-left', action: this.openLogs },
            { divider: true, id: 'd3' },
            { id: 'cancel', label: 'Cancel Trip', icon: 'ban', action: this.cancelTrip, danger: true, disabled: closed },
        ];
    }

    /* ---------------------------------------------------------------- menu lifecycle */

    @action setupMenu(element) {
        this.menuElement = element;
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
            scheduledAt: toDateTimeLocal(order.scheduled_at),
        };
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
        const { order, status, driver, vehicle, scheduledAt } = this.quickEdit;

        // 1. Driver / vehicle / pickup time go through a normal order save, like Fleet-Ops' own edit modal.
        const currentDriverId = order.driver_assigned?.id ?? null;
        const currentVehicleId = order.vehicle_assigned?.id ?? null;
        const nextScheduled = scheduledAt ? new Date(scheduledAt) : null;
        const scheduleChanged = toDateTimeLocal(order.scheduled_at) !== (scheduledAt || '');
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
        const when = formatTimestamp(order.scheduled_at) || cleanText(row.formattedTime);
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
}
