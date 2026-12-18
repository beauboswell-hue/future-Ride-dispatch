import Component from '@glimmer/component';
import { tracked } from '@glimmer/tracking';
import { inject as service } from '@ember/service';
import { isArray } from '@ember/array';
import { action } from '@ember/object';
import { later } from '@ember/runloop';
import { seriesOf } from '../services/ride-series';
import { DEFAULT_PICKUP_TIMEZONE, formatPickupTime, pickupTimezone, toDate, zonedDateString } from '../utils/pickup-time';

/** Today at the office (New York), so every dispatcher opens the same day whatever timezone they are in. */
function getTodayDateString() {
    return zonedDateString(new Date(), DEFAULT_PICKUP_TIMEZONE);
}

function parseIsoDate(iso) {
    if (typeof iso !== 'string') return null;
    const m = iso.match(/^(\d{4})-(\d{2})-(\d{2})$/);
    if (!m) return null;
    const d = new Date(Number(m[1]), Number(m[2]) - 1, Number(m[3]));
    return isNaN(d.getTime()) ? null : d;
}

function toIsoDate(d) {
    const y = d.getFullYear();
    const m = String(d.getMonth() + 1).padStart(2, '0');
    const day = String(d.getDate()).padStart(2, '0');
    return `${y}-${m}-${day}`;
}

function shiftIsoDate(iso, days) {
    const base = parseIsoDate(iso) || parseIsoDate(getTodayDateString());
    return toIsoDate(new Date(base.getFullYear(), base.getMonth(), base.getDate() + days));
}

const US_STATE_CODES = new Set([
    'AL', 'AK', 'AZ', 'AR', 'CA', 'CO', 'CT', 'DE', 'DC', 'FL',
    'GA', 'HI', 'ID', 'IL', 'IN', 'IA', 'KS', 'KY', 'LA', 'ME',
    'MD', 'MA', 'MI', 'MN', 'MS', 'MO', 'MT', 'NE', 'NV', 'NH',
    'NJ', 'NM', 'NY', 'NC', 'ND', 'OH', 'OK', 'OR', 'PA', 'RI',
    'SC', 'SD', 'TN', 'TX', 'UT', 'VT', 'VA', 'WA', 'WV', 'WI', 'WY',
]);

const PRESERVED_UPPER_TOKENS = new Set([
    // Common airport codes & acronyms
    'JFK', 'LGA', 'EWR', 'ORD', 'MDW', 'DPA', 'RSW', 'MIA', 'FLL',
    'TPA', 'MCO', 'LAX', 'SFO', 'DFW', 'ATL', 'BOS', 'DCA', 'IAD',
    'BWI', 'PHL', 'CLT', 'DEN', 'SEA', 'LAS', 'PHX', 'MSP', 'DTW',
    'IAH', 'HOU', 'TEB', 'HPN', 'ISP', 'SWF', 'PWK', 'APF',
    'USA', 'VIP', 'PO', 'NW', 'SW', 'SE', 'II', 'III', 'IV',
]);

const SPECIAL_MIXED_CASE = {
    LAGUARDIA: 'LaGuardia',
    DUPAGE: 'DuPage',
    MCCORMICK: 'McCormick',
    SOHO: 'SoHo',
};

/**
 * Convert ALL-CAPS strings (e.g., geocoded addresses stored uppercase in DB) into
 * readable mixed/title case while leaving already mixed-case strings untouched.
 */
function formatDisplayCase(value) {
    if (typeof value !== 'string') return value;
    const trimmed = value.trim();
    if (!trimmed) return trimmed;
    // Leave strings that already contain lowercase letters untouched
    if (!/[A-Z]/.test(trimmed) || /[a-z]/.test(trimmed)) {
        return trimmed;
    }

    return trimmed.replace(/[A-Za-z0-9']+/g, (word, offset, full) => {
        const upper = word.toUpperCase();
        if (SPECIAL_MIXED_CASE[upper]) {
            return SPECIAL_MIXED_CASE[upper];
        }
        if (PRESERVED_UPPER_TOKENS.has(upper)) {
            return upper;
        }
        // Preserve 2-letter US state codes when preceded by a comma or followed by a ZIP code
        if (US_STATE_CODES.has(upper)) {
            const before = full.slice(Math.max(0, offset - 3), offset);
            const after = full.slice(offset + word.length, offset + word.length + 7);
            if (/,\s*$/.test(before) || /^\s+\d{5}/.test(after)) {
                return upper;
            }
        }
        // Keep ordinal suffixes like 1ST, 2ND, 3RD, 4TH lowercase after digits
        if (/^\d+(ST|ND|RD|TH)$/.test(upper)) {
            return upper.toLowerCase();
        }
        // Keep minor prepositions/conjunctions lowercase when not at start
        if (offset > 0 && /^(AND|OF|AT|BY|FOR|TO|THE|IN|OR)$/.test(upper)) {
            return upper.toLowerCase();
        }
        return upper.charAt(0) + upper.slice(1).toLowerCase();
    });
}

const CALENDAR_WEEKDAYS = ['Su', 'Mo', 'Tu', 'We', 'Th', 'Fr', 'Sa'];

/** Epoch ms of a Date or API datetime string; null when missing/invalid. */
function toTimestamp(raw) {
    return toDate(raw)?.getTime() ?? null;
}

/**
 * Chronological ride order, matching the API's sort=pickup_time:
 * COALESCE(scheduled_at, created_at) ASC, then numeric orders.id (row_id) ASC; rides with no time last.
 * public_id breaks any remaining tie (e.g. a socket-pushed record without row_id) so order never flickers.
 */
export function comparePickupTime(a, b) {
    const ta = toTimestamp(a?.scheduled_at || a?.scheduledAt) ?? toTimestamp(a?.created_at || a?.createdAt);
    const tb = toTimestamp(b?.scheduled_at || b?.scheduledAt) ?? toTimestamp(b?.created_at || b?.createdAt);
    if (ta !== tb) {
        if (ta === null) return 1;
        if (tb === null) return -1;
        return ta - tb;
    }
    const ia = Number(a?.row_id);
    const ib = Number(b?.row_id);
    const hasA = Number.isFinite(ia) && a?.row_id != null;
    const hasB = Number.isFinite(ib) && b?.row_id != null;
    if (hasA && hasB && ia !== ib) return ia - ib;
    if (hasA !== hasB) return hasA ? -1 : 1;
    return String(a?.public_id || '').localeCompare(String(b?.public_id || ''));
}

const _driverAvatarCache = new Map();
function _resolveDriverAvatar(d) {
    if (!d) return '/images/no-avatar.png';
    const key = d.id || d.public_id || d.name || 'unassigned';
    if (_driverAvatarCache.has(key)) {
        return _driverAvatarCache.get(key);
    }
    let url = d.avatar_url || d.photo_url || '/images/no-avatar.png';
    if (typeof url !== 'string' || !url.trim() || url.includes('localhost:8000') || url.includes('futurelimo.website/storage/uploads/fleetbase-optimized-avatar.png')) {
        url = '/images/no-avatar.png';
    }
    _driverAvatarCache.set(key, url);
    return url;
}

export default class DispatchGridComponent extends Component {
    @service orderActions;

    @tracked searchQuery = '';
    @tracked statusFilter = 'all';
    /** Local date state, used only when no @date/@onDateChange pair is passed in. */
    @tracked localDate = null;
    @tracked isCalendarOpen = false;
    /** Right-click menu state: { row, x, y } or null. */
    @tracked contextMenu = null;
    /** First day (YYYY-MM-01) of the month shown in the calendar dropdown. */
    @tracked calendarMonth = null;

    calendarWeekdays = CALENDAR_WEEKDAYS;

    get todayDateString() {
        return getTodayDateString();
    }

    get isDateControlled() {
        return typeof this.args.onDateChange === 'function';
    }

    /**
     * The active grid date: a YYYY-MM-DD string, or 'all'.
     * When controlled, it comes from the `date` query param via @date (empty = today).
     */
    get activeDate() {
        const raw = this.isDateControlled ? this.args.date : this.localDate;
        if (raw === 'all') return 'all';
        return parseIsoDate(raw) ? raw : this.todayDateString;
    }

    get isAllDates() {
        return this.activeDate === 'all';
    }

    get isToday() {
        return this.activeDate === this.todayDateString;
    }

    /** Kept for backwards compatibility with older templates/scripts. */
    get dateFilterMode() {
        if (this.isAllDates) return 'all';
        return this.isToday ? 'today' : 'custom';
    }

    get customSelectedDate() {
        return this.isAllDates ? this.todayDateString : this.activeDate;
    }

    get activeDateLabel() {
        if (this.isAllDates) return 'All dates';
        const d = parseIsoDate(this.activeDate);
        return d ? d.toLocaleDateString('en-US', { weekday: 'short', month: 'short', day: 'numeric', year: 'numeric' }) : this.activeDate;
    }

    get activeDateRelative() {
        if (this.isAllDates) return null;
        const today = this.todayDateString;
        if (this.activeDate === today) return 'Today';
        if (this.activeDate === shiftIsoDate(today, -1)) return 'Yesterday';
        if (this.activeDate === shiftIsoDate(today, 1)) return 'Tomorrow';
        return null;
    }

    get calendarMonthLabel() {
        const d = parseIsoDate(this.calendarMonth) || new Date();
        return d.toLocaleDateString('en-US', { month: 'long', year: 'numeric' });
    }

    get calendarWeeks() {
        const first = parseIsoDate(this.calendarMonth) || parseIsoDate(this.todayDateString);
        const year = first.getFullYear();
        const month = first.getMonth();
        const start = new Date(year, month, 1 - new Date(year, month, 1).getDay());
        const today = this.todayDateString;
        const selected = this.activeDate;
        const weeks = [];
        for (let w = 0; w < 6; w++) {
            const week = [];
            for (let i = 0; i < 7; i++) {
                const d = new Date(start.getFullYear(), start.getMonth(), start.getDate() + w * 7 + i);
                const iso = toIsoDate(d);
                week.push({
                    iso,
                    day: d.getDate(),
                    inMonth: d.getMonth() === month,
                    isToday: iso === today,
                    isSelected: iso === selected,
                });
            }
            // Drop a trailing week that lies entirely in the next month.
            if (w > 3 && !week.some((day) => day.inMonth)) break;
            weeks.push(week);
        }
        return weeks;
    }

    get orders() {
        const orders = this.args.orders ?? [];
        if (isArray(orders)) {
            return orders;
        }
        return orders.toArray ? orders.toArray() : [];
    }

    /** The pickup time, or the created time for rides without one. */
    getOrderTime(order) {
        return toDate(order?.scheduled_at) ?? toDate(order?.created_at);
    }

    /** The ride's day at its pickup location. */
    getOrderDateString(order) {
        return zonedDateString(this.getOrderTime(order), pickupTimezone(order));
    }

    /** "1:30 PM EST" at the pickup location; "Dec 26 · 1:30 PM EST" under All dates, where rows span many days. */
    formatPickupTime(order) {
        return formatPickupTime(this.getOrderTime(order), pickupTimezone(order), { date: this.isAllDates }) ?? '--:--';
    }

    /** Rows for the active date (or all dates), always in chronological pickup order. */
    get dateFilteredOrders() {
        const orders = this.orders;
        const targetDate = this.activeDate;
        const list = this.isAllDates ? [...orders] : orders.filter((order) => this.getOrderDateString(order) === targetDate);
        return list.sort(comparePickupTime);
    }

    get statusCounts() {
        const orders = this.dateFilteredOrders;
        const counts = {
            all: orders.length,
            created: 0,
            dispatched: 0,
            enroute_pickup: 0,
            on_location: 0,
            pob: 0,
            completed: 0,
            canceled: 0,
        };

        for (let i = 0; i < orders.length; i++) {
            const order = orders[i];
            const st = (order.status || '').toLowerCase();
            if (st === 'created' || st === 'draft' || st === 'pending' || st === 'unassigned') {
                counts.created++;
            } else if (st === 'dispatched') {
                counts.dispatched++;
            } else if (st === 'enroute_pickup' || st === 'enroute' || st === 'driver_enroute') {
                counts.enroute_pickup++;
            } else if (st === 'on_location' || st === 'arrived') {
                counts.on_location++;
            } else if (st === 'pob' || st === 'in_progress' || st === 'started' || st === 'passenger_on_board') {
                counts.pob++;
            } else if (st === 'completed') {
                counts.completed++;
            } else if (st === 'canceled' || st === 'cancelled') {
                counts.canceled++;
            }
        }

        return counts;
    }

    get filteredOrders() {
        let list = this.dateFilteredOrders;
        if (this.searchQuery && this.searchQuery.trim()) {
            const q = this.searchQuery.trim().toLowerCase();
            list = list.filter((order) => {
                const id = (order.public_id || '').toLowerCase();
                const trk = (order.tracking || '').toLowerCase();
                const cust = (order.customer?.name || order.customer_name || '').toLowerCase();
                const drv = (order.driver_assigned?.name || order.driver_name || '').toLowerCase();
                const veh = (order.vehicle_assigned?.displayName || order.vehicle_assigned?.name || order.vehicle_assigned?.plate_number || '').toLowerCase();
                const p = (order.pickup_name || order.payload?.pickup?.address || '').toLowerCase();
                const d = (order.dropoff_name || order.payload?.dropoff?.address || '').toLowerCase();
                const n = (order.notes || '').toLowerCase();
                return id.includes(q) || trk.includes(q) || cust.includes(q) || drv.includes(q) || veh.includes(q) || p.includes(q) || d.includes(q) || n.includes(q);
            });
        }

        if (this.statusFilter && this.statusFilter !== 'all') {
            list = list.filter((order) => {
                const st = (order.status || '').toLowerCase();
                if (this.statusFilter === 'created') {
                    return st === 'created' || st === 'draft' || st === 'pending' || st === 'unassigned';
                }
                if (this.statusFilter === 'dispatched') {
                    return st === 'dispatched';
                }
                if (this.statusFilter === 'enroute_pickup' || this.statusFilter === 'enroute' || this.statusFilter === 'driver_enroute') {
                    return st === 'enroute_pickup' || st === 'enroute' || st === 'driver_enroute';
                }
                if (this.statusFilter === 'on_location' || this.statusFilter === 'arrived') {
                    return st === 'on_location' || st === 'arrived';
                }
                if (this.statusFilter === 'pob' || this.statusFilter === 'in_progress' || this.statusFilter === 'passenger_on_board') {
                    return st === 'pob' || st === 'in_progress' || st === 'started' || st === 'passenger_on_board';
                }
                if (this.statusFilter === 'completed') {
                    return st === 'completed';
                }
                if (this.statusFilter === 'canceled' || this.statusFilter === 'cancelled') {
                    return st === 'canceled' || st === 'cancelled';
                }
                return st === this.statusFilter;
            });
        }

        return list;
    }

    hasConflict(order) {
        if (!order) return false;
        if (order.has_conflict || order.meta?.has_conflict || order.meta?.conflict) return true;
        const notes = (order.notes || '').toLowerCase();
        if (notes.includes('conflict') || notes.includes('⚠️') || notes.includes('warning: pickup and dropoff')) return true;
        return false;
    }

    getRowClass(order) {
        const st = (order?.status || '').toLowerCase();
        switch (st) {
            case 'completed':
                return 'bg-emerald-200 hover:bg-emerald-300 border-b border-emerald-400 border-l-[6px] border-l-emerald-600';
            case 'dispatched':
                return 'bg-blue-200 hover:bg-blue-300 border-b border-blue-400 border-l-[6px] border-l-blue-600';
            case 'enroute':
            case 'enroute_pickup':
            case 'driver_enroute':
                return 'bg-amber-200 hover:bg-amber-300 border-b border-amber-400 border-l-[6px] border-l-amber-600';
            case 'on_location':
            case 'arrived':
                return 'bg-purple-200 hover:bg-purple-300 border-b border-purple-400 border-l-[6px] border-l-purple-600';
            case 'pob':
            case 'passenger_on_board':
            case 'in_progress':
            case 'started':
                return 'bg-orange-200 hover:bg-orange-300 border-b border-orange-400 border-l-[6px] border-l-orange-600';
            case 'canceled':
            case 'cancelled':
                return 'bg-rose-200 hover:bg-rose-300 border-b border-rose-400 border-l-[6px] border-l-rose-600';
            case 'created':
            case 'draft':
            case 'pending':
            case 'unassigned':
            default:
                return 'bg-slate-200 hover:bg-slate-300 border-b border-slate-400 border-l-[6px] border-l-slate-500';
        }
    }

    getStatusBadge(status) {
        const st = (status || '').toLowerCase();
        switch (st) {
            case 'dispatched':
                return {
                    title: 'Dispatched',
                    class: 'bg-white text-blue-900 border border-blue-500 shadow-sm',
                };
            case 'enroute':
            case 'enroute_pickup':
            case 'driver_enroute':
                return {
                    title: 'En Route',
                    class: 'bg-white text-amber-900 border border-amber-500 shadow-sm',
                };
            case 'on_location':
            case 'arrived':
                return {
                    title: 'On Location',
                    class: 'bg-white text-purple-900 border border-purple-500 shadow-sm',
                };
            case 'pob':
            case 'passenger_on_board':
            case 'in_progress':
            case 'started':
                return {
                    title: 'POB',
                    class: 'bg-white text-orange-900 border border-orange-500 shadow-sm',
                };
            case 'completed':
                return {
                    title: 'Completed',
                    class: 'bg-white text-emerald-900 border border-emerald-500 shadow-sm',
                };
            case 'canceled':
            case 'cancelled':
                return {
                    title: 'Canceled',
                    class: 'bg-white text-rose-900 border border-rose-500 shadow-sm',
                };
            case 'created':
            case 'draft':
            case 'pending':
            case 'unassigned':
            default:
                return {
                    title: 'Created',
                    class: 'bg-white text-slate-900 border border-slate-500 shadow-sm',
                };
        }
    }

    getStatusBadgeClass(status) {
        return this.getStatusBadge(status).class;
    }

    getOrderInfo(order) {
        const id = order.public_id || order.id || 'N/A';
        const internalId = order.internal_id || order.tracking || '';
        const scheduledAt = order.scheduled_at_formatted || order.scheduled_at || order.createdAtShort || '';
        const st = order.status || 'created';
        const statusBadge = this.getStatusBadge(st);
        return { id, internalId, scheduledAt, status: st, statusTitle: statusBadge.title };
    }

    getPassengerInfo(order) {
        const meta = typeof order.meta === 'string' ? (function() { try { return JSON.parse(order.meta); } catch(e) { return {}; } })() : (order.meta || {});
        
        // Extract Name with multiple fallback paths
        let name = order.customer?.name 
            || order.payload?.customer?.name 
            || meta?.passenger_name 
            || meta?.name;

        if (!name) {
            const pickupName = order.payload?.pickup?.name || order.payload?.pickup_place?.name;
            if (pickupName) {
                const extracted = pickupName.split(' (')[0].trim();
                if (extracted && !['pickup', 'pickup place', 'pickup location'].includes(extracted.toLowerCase())) {
                    name = extracted;
                }
            }
        }
        if (!name) {
            name = 'Guest Passenger';
        }
        name = formatDisplayCase(name);

        // Extract Phone with multiple fallback paths
        let phone = order.customer?.phone 
            || order.payload?.customer?.phone 
            || meta?.phone 
            || meta?.passenger_phone 
            || meta?.contact_phone 
            || order.payload?.pickup?.phone 
            || order.payload?.pickup_place?.phone;

        if (!phone) {
            phone = '--';
        }

        let note = '';
        if (order.notes) {
            const lines = order.notes.split('\n').filter((l) => !l.includes('Coordinates:') && !l.includes('Locations:'));
            note = lines.slice(0, 2).join(' ').trim();
        }
        return { name, phone, note };
    }

    getRouteInfo(order) {
        const p = order.payload?.pickup;
        const d = order.payload?.dropoff;
        const pickupName = formatDisplayCase(p?.name || order.pickup_name || p?.address || p?.street1 || 'Unspecified Pickup');
        const dropoffName = formatDisplayCase(d?.name || order.dropoff_name || d?.address || d?.street1 || 'Unspecified Dropoff');
        const text = `${pickupName} ➔ ${dropoffName}`;
        return {
            pickup: pickupName,
            dropoff: dropoffName,
            text,
        };
    }

    getVehicleInfo(order) {
        const v = order.vehicle_assigned;
        if (!v && !order.meta?.vehicle) {
            return { assigned: false, type: 'Unassigned', plate: null };
        }
        const type = v?.type || v?.name || order.meta?.vehicle_type || 'Executive Vehicle';
        const plate = v?.plate_number || v?.displayName || order.meta?.plate || null;
        return { assigned: true, type, plate };
    }

    getDriverInfo(order) {
        const d = order.driver_assigned;
        if (!d && !order.driver_name) {
            return {
                assigned: false,
                name: 'Unassigned',
                avatar_url: '/images/no-avatar.png',
                avatarUrl: '/images/no-avatar.png',
                photoUrl: '/images/no-avatar.png',
                status: 'Unassigned',
                dotClass: 'bg-gray-500',
                statusClass: 'text-gray-400 font-normal italic',
            };
        }
        const name = d?.name || order.driver_name || 'Assigned Driver';
        const avatar_url = _resolveDriverAvatar(d);

        let status = 'Online';
        let dotClass = 'bg-emerald-500';
        let statusClass = 'text-emerald-400 font-medium';

        if (order.status === 'enroute_pickup' || order.status === 'enroute') {
            status = 'En Route';
            dotClass = 'bg-amber-400';
            statusClass = 'text-amber-300 font-medium';
        } else if (order.status === 'on_location' || order.status === 'arrived') {
            status = 'On Location';
            dotClass = 'bg-purple-400';
            statusClass = 'text-purple-300 font-medium';
        } else if (order.status === 'pob' || order.status === 'in_progress' || order.status === 'passenger_on_board') {
            status = 'POB';
            dotClass = 'bg-orange-400 animate-pulse';
            statusClass = 'text-orange-300 font-medium';
        } else if (order.status === 'completed') {
            status = 'Completed';
            dotClass = 'bg-emerald-500';
            statusClass = 'text-emerald-400 font-medium';
        } else if (order.status === 'canceled' || order.status === 'cancelled') {
            status = 'Canceled';
            dotClass = 'bg-red-500';
            statusClass = 'text-red-400 font-medium';
        } else if (d?.online === false) {
            status = 'Offline';
            dotClass = 'bg-gray-500';
            statusClass = 'text-gray-400 font-medium';
        }

        return {
            assigned: true,
            name,
            avatar_url,
            avatarUrl: avatar_url,
            photoUrl: avatar_url,
            status,
            dotClass,
            statusClass,
        };
    }

    getPickupInfo(order) {
        const p = order.payload?.pickup;
        const name = p?.name || order.pickup_name || '';
        const address = p?.address || p?.street1 || 'No pickup specified';
        return { name, address };
    }

    getDropoffInfo(order) {
        const d = order.payload?.dropoff;
        const name = d?.name || order.dropoff_name || '';
        const address = d?.address || d?.street1 || 'No dropoff specified';
        return { name, address };
    }

    getFlags(order) {
        const flags = [];
        const notes = (order.notes || '').toLowerCase();
        const meta = order.meta || {};

        if (this.hasConflict(order)) {
            flags.push({
                type: 'conflict',
                label: 'Conflict Alert',
                icon: 'exclamation-triangle',
                badgeClass: 'bg-red-900/80 text-red-200 border-red-500/60 shadow-sm',
            });
        }

        if (notes.includes('meet') || notes.includes('greet') || meta.meet_and_greet || notes.includes('inside pickup')) {
            flags.push({
                type: 'meet_greet',
                label: 'Meet & Greet',
                icon: 'user-tag',
                badgeClass: 'bg-amber-900/80 text-amber-200 border-amber-500/60 shadow-sm',
            });
        }

        if (notes.includes('vip') || meta.vip || notes.includes('priority: high')) {
            flags.push({
                type: 'vip',
                label: 'VIP',
                icon: 'crown',
                badgeClass: 'bg-purple-900/80 text-purple-200 border-purple-500/60 shadow-sm',
            });
        }

        if (notes.includes('airport') || notes.includes('flight') || meta.airport || notes.includes('lga') || notes.includes('jfk') || notes.includes('ewr')) {
            flags.push({
                type: 'airport',
                label: 'Airport Transfer',
                icon: 'plane',
                badgeClass: 'bg-blue-900/80 text-blue-200 border-blue-500/60 shadow-sm',
            });
        }

        return flags;
    }

    _cachedRows = null;
    _cacheKey = null;

    get gridRows() {
        const orders = this.filteredOrders;
        // Include per-order fields the row renders from, so edits (Quick Edit, assign driver, cancel,
        // socket updates) re-render the row instead of serving a stale cached copy.
        const signature = orders
            .map((o) => {
                const scheduled = o.scheduled_at instanceof Date ? o.scheduled_at.getTime() : o.scheduled_at;
                return `${o.id}:${o.status}:${o.driver_assigned?.id ?? o.driver_assigned_uuid ?? ''}:${o.vehicle_assigned?.id ?? o.vehicle_assigned_uuid ?? ''}:${scheduled ?? ''}:${pickupTimezone(o)}:${seriesOf(o)?.id ?? ''}`;
            })
            .join('|');
        const key = `${this.statusFilter}_${this.activeDate}_${this.searchQuery}_${signature}`;
        if (this._cacheKey === key && this._cachedRows !== null) {
            return this._cachedRows;
        }

        const rows = orders.map((order) => {
            const resolveObject = (val) => {
                if (!val) return {};
                if (typeof val === 'string') {
                    try {
                        return JSON.parse(val);
                    } catch (e) {
                        return {};
                    }
                }
                if (typeof val.get === 'function') {
                    try {
                        const keys = Object.keys(val);
                        const obj = {};
                        for (let k of keys) {
                            obj[k] = val.get(k);
                        }
                        return obj;
                    } catch(e) {}
                }
                return val;
            };

            const safeMeta = resolveObject(order.meta);
            const safePayloadMeta = resolveObject(order.payload?.meta);
            let firstEntityMeta = {};
            try {
                const ents = order.payload?.hasMany ? order.payload.hasMany('entities').value() : order.payload?.entities;
                if (ents && ents.length > 0) {
                    const firstEnt = ents.objectAt ? ents.objectAt(0) : ents[0];
                    firstEntityMeta = resolveObject(firstEnt?.meta);
                }
            } catch (e) {}
            const safeFirstEntityMeta = firstEntityMeta || {};

            const getValFromSources = (keys) => {
                for (const key of keys) {
                    if (safeMeta && safeMeta[key] !== undefined && safeMeta[key] !== null) {
                        return safeMeta[key];
                    }
                    if (safePayloadMeta && safePayloadMeta[key] !== undefined && safePayloadMeta[key] !== null) {
                        return safePayloadMeta[key];
                    }
                    if (safeFirstEntityMeta && safeFirstEntityMeta[key] !== undefined && safeFirstEntityMeta[key] !== null) {
                        return safeFirstEntityMeta[key];
                    }
                    try {
                        const directMetaVal = order.get(`meta.${key}`);
                        if (directMetaVal !== undefined && directMetaVal !== null) {
                            return directMetaVal;
                        }
                    } catch(e) {}
                    try {
                        const directPayloadMetaVal = order.get(`payload.meta.${key}`);
                        if (directPayloadMetaVal !== undefined && directPayloadMetaVal !== null) {
                            return directPayloadMetaVal;
                        }
                    } catch(e) {}

                    const customFields = order.custom_field_values || order.customFieldValues || [];
                    if (customFields && typeof customFields.forEach === 'function') {
                        let cfVal = null;
                        customFields.forEach(f => {
                            const fKey = f.key || f.name || f.field_key;
                            if (fKey === key) {
                                cfVal = f.value;
                            }
                        });
                        if (cfVal !== undefined && cfVal !== null) {
                            return cfVal;
                        }
                    }

                    const plainCustomFields = order.custom_fields || order.customFields || [];
                    if (Array.isArray(plainCustomFields)) {
                        const field = plainCustomFields.find(f => f.key === key || f.name === key || f.field_key === key);
                        if (field && field.value !== undefined && field.value !== null) {
                            return field.value;
                        }
                    }
                }
                return null;
            };

            const cleanVal = (val) => {
                if (val === undefined || val === null) return null;
                const clean = String(val).trim().toLowerCase();
                if (clean === '' || clean === 'n/a' || clean === 'none' || clean === 'null' || clean === 'undefined' || clean === '-') {
                    return null;
                }
                return String(val).trim();
            };

            const getValFromNotes = (regexes) => {
                const notes = order.notes;
                if (!notes || typeof notes !== 'string') return null;
                for (const regex of regexes) {
                    const match = notes.match(regex);
                    if (match && match[1]) {
                        return match[1].trim();
                    }
                }
                return null;
            };

            // VEHICLE column = the service class the client requested (meta, then the notes'
            // VEHICLE: line). The assigned vehicle record is only a fallback: it is often the
            // driver's own car, named after the driver, which is not what was booked.
            const canonicalVehicleClass = (val) => {
                const clean = cleanVal(val);
                if (!clean) return null;
                if (/executive\s*sedan/i.test(clean)) return 'Executive Sedan';
                if (/luxury\s*suv/i.test(clean)) return 'Luxury SUV';
                return clean;
            };
            const requestedVehicleClass = canonicalVehicleClass(getValFromSources([
                'vehicle_selection', 'vehicle_type', 'vehicle', 'selected_vehicle', 'vehicleChoice', 'vehicle_name', 'carChoice', 'car_choice', 'car'
            ])) || canonicalVehicleClass(getValFromNotes([
                /VEHICLE:\s*([^|\r\n]+)/i,
                /Car:\s*([^|\r\n]+)/i,
                /CAR_CHOICE:\s*([^|\r\n]+)/i,
                /Vehicle\s*Choice:\s*([^|\r\n]+)/i
            ]));
            const assigned = order.vehicle_assigned;
            const vehicleChoice = requestedVehicleClass
                || cleanVal(assigned?.displayName || assigned?.display_name || assigned?.name)
                || cleanVal(order.vehicleChoice !== '-' ? order.vehicleChoice : null)
                || '-';

            const paxCount = cleanVal(order.paxCount !== '-' ? order.paxCount : null) || cleanVal(getValFromSources([
                'passenger_count', 'passengers', 'pax', 'pax_count', 'paxCount', 'num_passengers'
            ]) || getValFromNotes([
                /PASSENGERS:\s*([^|\r\n]+)/i,
                /PAX:\s*([^|\r\n]+)/i,
                /Passenger\s*Count:\s*([^|\r\n]+)/i
            ])) || '-';

            const childSeatsCount = cleanVal(order.childSeatsCount !== '-' ? order.childSeatsCount : null) || cleanVal(getValFromSources([
                'child_seats', 'seats', 'childSeats', 'childSeatsCount', 'child_seat_count', 'booster_seats', 'child_seats_count', 'car_seats'
            ]) || getValFromNotes([
                /CHILD\s*SEATS?:\s*([^|\r\n]+)/i,
                /CHILD_SEATS:\s*([^|\r\n]+)/i,
                /SEATS:\s*([^|\r\n]+)/i
            ])) || '-';

            const notes = order.notes || (order.meta && (order.meta.notes || order.meta.special_instructions)) || null;

            return {
                order,
                rowClass: this.getRowClass(order),
                formattedTime: this.formatPickupTime(order),
                statusBadge: this.getStatusBadge(order.status),
                statusBadgeClass: this.getStatusBadgeClass(order.status),
                orderInfo: this.getOrderInfo(order),
                passenger: this.getPassengerInfo(order),
                route: this.getRouteInfo(order),
                vehicle: this.getVehicleInfo(order),
                driver: this.getDriverInfo(order),
                pickup: this.getPickupInfo(order),
                dropoff: this.getDropoffInfo(order),
                flags: this.getFlags(order),
                vehicleChoice,
                paxCount,
                childSeatsCount,
                notes,
                series: seriesOf(order),
            };
        });

        this._cacheKey = key;
        this._cachedRows = rows;
        return rows;
    }

    /** Single entry point for changing the grid date, so every control stays in sync. */
    @action
    setActiveDate(date) {
        const next = date === 'all' ? 'all' : parseIsoDate(date) ? date : this.todayDateString;
        if (this.isDateControlled) {
            this.args.onDateChange(next === this.todayDateString ? null : next);
        } else {
            this.localDate = next;
        }
    }

    @action
    goToPreviousDay() {
        this.setActiveDate(shiftIsoDate(this.isAllDates ? this.todayDateString : this.activeDate, -1));
    }

    @action
    goToNextDay() {
        this.setActiveDate(shiftIsoDate(this.isAllDates ? this.todayDateString : this.activeDate, 1));
    }

    @action
    goToToday() {
        this.setActiveDate(this.todayDateString);
    }

    @action
    setDateMode(mode) {
        this.setActiveDate(mode === 'all' ? 'all' : this.todayDateString);
    }

    @action
    onCustomDateChange(event) {
        const val = event?.target?.value || event;
        if (val) {
            this.setActiveDate(val);
        }
    }

    /** Public id of the row the AI assistant asked us to highlight. */
    get highlightedOrderId() {
        return this.args.focusRequest?.publicId ?? null;
    }

    /**
     * Fired when @focusRequest changes ({ publicId, at }). Adjusts filters so
     * the row is visible (if the order is loaded), then scrolls it into view.
     */
    @action
    onFocusRequest() {
        const publicId = this.highlightedOrderId;
        if (!publicId) return;

        const order = this.orders.find((o) => (o.public_id || o.publicId) === publicId);
        if (order) {
            const visible = this.gridRows.some((row) => row.order === order);
            if (!visible) {
                // Jump the shared date control (dropdown + arrows) to the order's day.
                const orderDate = this.getOrderDateString(order);
                this.searchQuery = '';
                this.statusFilter = 'all';
                this.setActiveDate(orderDate || 'all');
            }
        }

        // Wait for the re-render, then scroll the row into view.
        later(
            this,
            () => {
                const row = document.querySelector(`.dispatch-grid-row[data-order-id="${CSS.escape(publicId)}"]`);
                row?.scrollIntoView({ block: 'center', behavior: 'smooth' });
            },
            100
        );
    }

    @action
    toggleCalendar() {
        if (this.isCalendarOpen) {
            this.closeCalendar();
            return;
        }
        const base = this.isAllDates ? this.todayDateString : this.activeDate;
        this.calendarMonth = `${base.substring(0, 7)}-01`;
        this.isCalendarOpen = true;
    }

    @action
    closeCalendar() {
        this.isCalendarOpen = false;
    }

    @action
    onCalendarKeydown(event) {
        if (event?.key === 'Escape') {
            this.closeCalendar();
        }
    }

    @action
    shiftCalendarMonth(delta) {
        const d = parseIsoDate(this.calendarMonth) || parseIsoDate(this.todayDateString);
        this.calendarMonth = toIsoDate(new Date(d.getFullYear(), d.getMonth() + delta, 1));
    }

    @action
    pickCalendarDate(date) {
        this.setActiveDate(date);
        this.closeCalendar();
    }

    @action
    onRowContextMenu(row, event) {
        event.preventDefault();
        event.stopPropagation();
        this.contextMenu = { row, x: event.clientX, y: event.clientY };
    }

    @action
    closeContextMenu() {
        this.contextMenu = null;
    }

    @action
    onOrderChanged() {
        // Drop the row cache; the signature in gridRows covers most changes, this covers the rest.
        this._cacheKey = null;
        this._cachedRows = null;
        this.contextMenu = null;
    }

    @action
    setStatusFilter(filter) {
        this.statusFilter = filter;
    }

    @action
    clearSearch() {
        this.searchQuery = '';
    }

    @action
    openOrderDetails(order) {
        if (typeof this.args.onOrderClick === 'function') {
            this.args.onOrderClick(order);
        } else if (this.orderActions?.transition?.view) {
            this.orderActions.transition.view(order);
        }
    }

    @action
    onClickRow(order) {
        return this.openOrderDetails(order);
    }

    @action
    stopEventPropagation(e) {
        e?.stopPropagation?.();
    }
}
