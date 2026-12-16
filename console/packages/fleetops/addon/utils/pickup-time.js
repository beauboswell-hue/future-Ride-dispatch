import tzlookup from './tz-lookup';

/**
 * Pickup times are shown and edited in the pickup location's timezone, whatever timezone the dispatcher's
 * browser is in. The API stamps it on each ride as `meta.pickup_timezone` (App\Services\Timezone\PickupTimezone).
 *
 * This needs the browser's own DateTimeFormat, which the console saves before its polyfill replaces it
 * (app/initializers/load-intl-polyfills.js).
 */
export const DEFAULT_PICKUP_TIMEZONE = 'America/New_York';

const formatters = new Map();

function formatterFor(timeZone) {
    if (!formatters.has(timeZone)) {
        let formatter = null;
        try {
            const DateTimeFormat = globalThis.nativeDateTimeFormat ?? Intl.DateTimeFormat;
            formatter = new DateTimeFormat('en-US', {
                timeZone,
                weekday: 'short',
                year: 'numeric',
                month: 'short',
                day: 'numeric',
                hour: 'numeric',
                minute: '2-digit',
                second: '2-digit',
                hourCycle: 'h23',
                timeZoneName: 'short',
            });
        } catch {
            // Unknown timezone name.
        }
        formatters.set(timeZone, formatter);
    }
    return formatters.get(timeZone);
}

function validTimezone(timeZone) {
    return typeof timeZone === 'string' && timeZone && formatterFor(timeZone) ? timeZone : null;
}

function readMeta(order) {
    const meta = order?.meta;
    if (typeof meta !== 'string') return meta ?? {};
    try {
        return JSON.parse(meta) ?? {};
    } catch {
        return {};
    }
}

/** A Date from a Date or API datetime; the API sends UTC, with or without a "Z". Null when missing or invalid. */
export function toDate(value) {
    if (!value) return null;
    if (value instanceof Date) return isNaN(value.getTime()) ? null : value;
    let text = String(value).trim();
    if (!text || text.startsWith('0000-00-00')) return null;
    if (/^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}(:\d{2}(\.\d+)?)?$/.test(text)) text = `${text.replace(' ', 'T')}Z`;
    const date = new Date(text);
    return isNaN(date.getTime()) ? null : date;
}

/** The timezone saved on the ride. */
export function pickupTimezone(order) {
    return validTimezone(readMeta(order).pickup_timezone) ?? DEFAULT_PICKUP_TIMEZONE;
}

/** For forms: the pickup chosen right now wins over the timezone saved for the previous one. */
export function editingPickupTimezone(order) {
    const pickup = order?.payload?.pickup ?? order?.payload?.waypoints?.firstObject;
    const lat = Number(pickup?.latitude);
    const lng = Number(pickup?.longitude);
    if (Number.isFinite(lat) && Number.isFinite(lng) && (lat !== 0 || lng !== 0)) {
        try {
            return validTimezone(tzlookup(lat, lng)) ?? pickupTimezone(order);
        } catch {
            // Out-of-range coordinates.
        }
    }
    return pickupTimezone(order);
}

/** Wall-clock fields of an instant in a timezone, or null. */
export function zonedParts(value, timeZone) {
    const date = toDate(value);
    const formatter = formatterFor(timeZone);
    if (!date || !formatter) return null;
    const parts = {};
    for (const { type, value: text } of formatter.formatToParts(date)) parts[type] = text;
    const month = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'].indexOf(parts.month) + 1;
    return {
        year: Number(parts.year),
        month,
        day: Number(parts.day),
        hour: Number(parts.hour) % 24,
        minute: Number(parts.minute),
        second: Number(parts.second),
        monthName: parts.month,
        weekday: parts.weekday,
        zone: parts.timeZoneName,
    };
}

const pad = (n, length = 2) => String(n).padStart(length, '0');

/** "2026-12-26" in the given timezone. */
export function zonedDateString(value, timeZone) {
    const p = zonedParts(value, timeZone);
    return p ? `${pad(p.year, 4)}-${pad(p.month)}-${pad(p.day)}` : null;
}

/** "2026-12-26T13:30", the value of a datetime-local input. Empty when there is no time. */
export function toZonedInputValue(value, timeZone) {
    const p = zonedParts(value, timeZone);
    return p ? `${pad(p.year, 4)}-${pad(p.month)}-${pad(p.day)}T${pad(p.hour)}:${pad(p.minute)}` : '';
}

/** The instant at which clocks in `timeZone` show "2026-12-26T13:30". */
export function fromZonedInputValue(text, timeZone) {
    const m = String(text ?? '').match(/^(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2})/);
    if (!m) return null;
    const wall = Date.UTC(Number(m[1]), Number(m[2]) - 1, Number(m[3]), Number(m[4]), Number(m[5]));
    const offsetAt = (time) => {
        const p = zonedParts(new Date(time), timeZone);
        return Date.UTC(p.year, p.month - 1, p.day, p.hour, p.minute, p.second) - time;
    };
    // The offset at the guessed instant can be from the other side of a clock change, so look twice.
    const guess = wall - offsetAt(wall);
    return new Date(wall - offsetAt(guess));
}

/**
 * "1:30 PM EST"; with `date`: "Dec 26 · 1:30 PM EST" ("Dec 26 2027 · …" outside the current year);
 * with `full`: "Sat, Dec 26, 2026, 1:30 PM EST". Null when there is no time.
 */
export function formatPickupTime(value, timeZone, { date = false, full = false } = {}) {
    const p = zonedParts(value, timeZone);
    if (!p) return null;
    const time = `${p.hour % 12 || 12}:${pad(p.minute)} ${p.hour >= 12 ? 'PM' : 'AM'} ${p.zone}`;
    if (full) return `${p.weekday}, ${p.monthName} ${p.day}, ${p.year}, ${time}`;
    if (!date) return time;
    const year = p.year !== zonedParts(new Date(), timeZone).year ? ` ${p.year}` : '';
    return `${p.monthName} ${p.day}${year} · ${time}`;
}
