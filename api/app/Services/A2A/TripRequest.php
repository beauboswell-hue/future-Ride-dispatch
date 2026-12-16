<?php

namespace App\Services\A2A;

use App\Observers\OrderObserver;
use Carbon\Carbon;
use Illuminate\Support\Str;

/**
 * A partner's trip-quote request, normalised from A2A message parts.
 *
 * DataPart (`{"data": {...}}`) is preferred: keys may be snake_case or camelCase and may be nested
 * one level (`{"pickup": {"location": ..., "datetime": ...}, "contact": {"phone": ...}}`).
 * TextPart (`{"text": "..."}`) gets light extraction (emails, phones, ISO dates, "from X to Y",
 * passenger/bag counts, "N hours") and is always kept verbatim in notes.
 */
class TripRequest
{
    /** Canonical field => accepted keys (after snake_case + one-level flattening). */
    public const ALIASES = [
        'pickup_location'       => ['pickup_location', 'pickup_address', 'pickup', 'pickup_place', 'from', 'origin'],
        'dropoff_location'      => ['dropoff_location', 'dropoff_address', 'dropoff', 'drop_off_location', 'drop_off', 'to', 'destination'],
        'hourly_duration_hours' => ['hourly_duration_hours', 'hourly_duration', 'duration_hours', 'hourly_hours', 'hours', 'duration'],
        'pickup_datetime'       => ['pickup_datetime', 'pickup_date_time', 'pickup_time', 'pickup_at', 'datetime', 'date_time'],
        'passenger_count'       => ['passenger_count', 'passengers', 'pax', 'num_passengers'],
        'child_seats'           => ['child_seats', 'child_seat_count', 'car_seats', 'booster_seats'],
        'luggage_count'         => ['luggage_count', 'luggage', 'bags', 'num_bags', 'bag_count'],
        'vehicle_preference'    => ['vehicle_preference', 'vehicle_type', 'vehicle', 'vehicle_class'],
        'contact_phone'         => ['contact_phone', 'phone', 'passenger_phone', 'mobile'],
        'contact_email'         => ['contact_email', 'email', 'passenger_email'],
        'passenger_name'        => ['passenger_name', 'contact_name', 'name', 'lead_passenger'],
        'flight_number'         => ['flight_number', 'flight', 'flight_info', 'flight_details'],
        'notes'                 => ['notes', 'special_requests', 'special_instructions', 'comments'],
    ];

    /** Human labels for the input-required message. */
    public const LABELS = [
        'pickup_location'  => 'pickup_location (address, airport code or venue)',
        'pickup_datetime'  => 'pickup_datetime (ISO-8601, e.g. 2026-12-20T15:30:00-05:00)',
        'dropoff_or_hours' => 'dropoff_location, or hourly_duration_hours for hourly service',
        'contact'          => 'contact_phone or contact_email',
    ];

    /** Vehicle words found in free text → the label dispatch uses. First match wins. */
    protected const VEHICLE_WORDS = [
        'sprinter' => 'Sprinter', 'minibus' => 'Mini Bus', 'mini bus' => 'Mini Bus', 'coach' => 'Coach Bus',
        'stretch' => 'Stretch Limousine', 'limousine' => 'Limousine', 'limo' => 'Limousine',
        'suv' => 'SUV', 'sedan' => 'Sedan', 'van' => 'Van', 'bus' => 'Bus',
    ];

    /** @var array<string, mixed> canonical fields; null when not given */
    public array $fields;

    /** Text parts, verbatim, joined. */
    public string $text;

    public function __construct(array $fields = [], string $text = '')
    {
        $this->fields = array_merge(array_fill_keys(array_keys(self::ALIASES), null), array_intersect_key($fields, self::ALIASES));
        $this->text   = $text;
    }

    /**
     * Build from A2A message parts. Accepts v1.0 parts ({"text"}/{"data"}) and v0.3 ({"kind": "text"|"data", ...}).
     */
    public static function fromParts(array $parts): self
    {
        $fields = [];
        $texts  = [];
        foreach ($parts as $part) {
            if (!is_array($part)) {
                continue;
            }
            if (array_key_exists('data', $part) && is_array($part['data'])) {
                $fields = array_merge($fields, array_filter(self::fromData($part['data']), fn ($v) => $v !== null));
            } elseif (isset($part['text']) && is_string($part['text'])) {
                $texts[] = trim($part['text']);
            }
        }

        $text = trim(implode("\n", array_filter($texts)));
        if ($text !== '') {
            // Structured values win over anything guessed from prose.
            $fields = array_merge(array_filter(self::fromText($text), fn ($v) => $v !== null), $fields);
        }

        return new self($fields, $text);
    }

    /** Follow-up message on an input-required task: new values fill in or replace earlier ones. */
    public function mergedWith(self $next): self
    {
        $fields = array_merge($this->fields, array_filter($next->fields, fn ($v) => $v !== null));

        return new self($fields, trim($this->text . "\n" . $next->text));
    }

    public static function fromStored(array $stored): self
    {
        return new self((array) ($stored['fields'] ?? []), (string) ($stored['text'] ?? ''));
    }

    public function toStored(): array
    {
        return ['fields' => $this->fields, 'text' => $this->text];
    }

    // ------------------------------------------------------------------ parsing

    protected static function fromData(array $data): array
    {
        // Flatten one level: {"pickup": {"location": x}} → pickup_location; {"trip": {...}} → its keys.
        $flat = [];
        foreach ($data as $key => $value) {
            $key = Str::snake((string) $key);
            if (is_array($value) && !array_is_list($value)) {
                foreach ($value as $sub => $subValue) {
                    $sub = Str::snake((string) $sub);
                    $flat[$sub] ??= $subValue;
                    $flat["{$key}_{$sub}"] = $subValue;
                }
                // {"pickup": {"address": x}} should still answer "pickup"
                $flat[$key] ??= $value['location'] ?? $value['address'] ?? null;
            } else {
                $flat[$key] = $value;
            }
        }

        // future.limo form shape: separate first/last name and pickup date/time.
        $part = fn (string $k) => isset($flat[$k]) && is_scalar($flat[$k]) ? trim((string) $flat[$k]) : '';
        if ($name = trim($part('first_name') . ' ' . $part('last_name'))) {
            $flat['passenger_name'] = $name;
        }
        if ($part('pickup_date') !== '' && $part('pickup_datetime') === '') {
            // A date without a time stays "missing" rather than silently becoming midnight.
            $flat['pickup_datetime'] = $part('pickup_time') === '' ? null
                : (preg_match('/^\d{4}-\d{2}-\d{2}[T ]/', $part('pickup_time')) ? $part('pickup_time')
                    : preg_replace('/(?<=\d)T.*$/', '', $part('pickup_date')) . ' ' . $part('pickup_time'));
            unset($flat['pickup_time']);
        } elseif (preg_match('/^\d{1,2}(:\d{2})?\s*([ap]\.?m\.?)?$/i', $part('pickup_time'))) {
            unset($flat['pickup_time']); // a time alone would otherwise be read as today
        }

        $fields = [];
        foreach (self::ALIASES as $canonical => $keys) {
            foreach ($keys as $k) {
                if (isset($flat[$k]) && !is_array($flat[$k]) && trim((string) $flat[$k]) !== '') {
                    $fields[$canonical] = is_string($flat[$k]) ? trim($flat[$k]) : $flat[$k];
                    break;
                }
            }
        }

        return $fields;
    }

    protected static function fromText(string $text): array
    {
        $f = [];
        if (preg_match('/[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}/i', $text, $m)) {
            $f['contact_email'] = $m[0];
        }
        if (preg_match('/(?<![\d-])(\+?1[\s.-]?)?\(?\d{3}\)?[\s.-]?\d{3}[\s.-]?\d{4}(?![\d-])/', $text, $m)) {
            $f['contact_phone'] = $m[0];
        }
        if (preg_match('/\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}(:\d{2})?(\.\d+)?(Z|[+-]\d{2}:?\d{2})?/', $text, $m)) {
            $f['pickup_datetime'] = $m[0];
        }
        if (preg_match('/\bfrom\s+(.{3,120}?)\s+to\s+(.{3,120}?)(?=\s+(?:on|at|for|with)\b|[.;,\n]|$)/i', $text, $m)) {
            $f['pickup_location']  = trim($m[1]);
            $f['dropoff_location'] = trim($m[2]);
        } elseif (preg_match('/\bpick(?:\s|-)?up\s+(?:at|from)\s+(.{3,120}?)(?=\s+(?:on|at|for|with)\b|[.;,\n]|$)/i', $text, $m)) {
            $f['pickup_location'] = trim($m[1]);
        }
        if (preg_match('/\b(\d{1,2})\s*(?:passengers?|pax|people|persons|guests)\b/i', $text, $m)) {
            $f['passenger_count'] = (int) $m[1];
        }
        if (preg_match('/\b(\d{1,3})\s*(?:bags?|pieces of luggage|luggage|suitcases?)\b/i', $text, $m)) {
            $f['luggage_count'] = (int) $m[1];
        }
        if (empty($f['dropoff_location']) && preg_match('/\b(\d{1,2}(?:\.\d)?)\s*(?:-\s*)?(?:hours?|hrs?)\b/i', $text, $m)) {
            $f['hourly_duration_hours'] = (float) $m[1];
        }
        foreach (self::VEHICLE_WORDS as $word => $label) {
            if (preg_match('/\b' . preg_quote($word, '/') . '\b/i', $text)) {
                $f['vehicle_preference'] = $label;
                break;
            }
        }
        if (preg_match('/\b([A-Z]{2}|[A-Z]\d|\d[A-Z])\s?(\d{1,4})\b/', $text, $m) && preg_match('/\bflight\b/i', $text)) {
            $f['flight_number'] = $m[1] . $m[2];
        }

        return $f;
    }

    // --------------------------------------------------------------- validation

    /**
     * Problems that block creating an order (missing or invalid), as sentences for the partner.
     *
     * @param bool $contactRequired false for our own team (MCP quick intake): a missing or unusable
     *                              phone/email is then left for dispatch to confirm
     *
     * @return string[]
     */
    public function problems(string $timezone, bool $contactRequired = true): array
    {
        $p = [];
        $f = $this->fields;

        if ($this->str('pickup_location') === '') {
            $p[] = 'Missing ' . self::LABELS['pickup_location'] . '.';
        }

        if ($this->str('pickup_datetime') === '') {
            $p[] = 'Missing ' . self::LABELS['pickup_datetime'] . '.';
        } elseif (!($at = $this->pickupAt($timezone))) {
            $p[] = 'pickup_datetime could not be parsed; send ISO-8601 such as 2026-12-20T15:30:00-05:00.';
        } elseif ($at->lt(Carbon::now()->subMinutes(15))) {
            $p[] = 'pickup_datetime is in the past.';
        } elseif ($at->gt(Carbon::now()->addYear())) {
            $p[] = 'pickup_datetime is more than a year away.';
        }

        $hours = $this->hours();
        if ($this->str('dropoff_location') === '' && $hours === null) {
            $p[] = 'Missing ' . self::LABELS['dropoff_or_hours'] . '.';
        }
        if ($f['hourly_duration_hours'] !== null && ($hours === null || $hours < 1 || $hours > 24)) {
            $p[] = 'hourly_duration_hours must be a number of hours between 1 and 24.';
        }

        if ($contactRequired && $this->str('contact_phone') === '' && $this->str('contact_email') === '') {
            $p[] = 'Missing ' . self::LABELS['contact'] . '.';
        }
        if ($contactRequired && $this->str('contact_phone') !== '' && !$this->phone()) {
            $p[] = 'contact_phone is not a valid phone number (use E.164, e.g. +12125550100).';
        }
        if ($contactRequired && $this->str('contact_email') !== '' && !filter_var($this->str('contact_email'), FILTER_VALIDATE_EMAIL)) {
            $p[] = 'contact_email is not a valid email address.';
        }

        foreach (['passenger_count' => [1, 60], 'child_seats' => [0, 10], 'luggage_count' => [0, 100]] as $key => [$min, $max]) {
            if ($f[$key] !== null && (!is_numeric($f[$key]) || (int) $f[$key] < $min || (int) $f[$key] > $max)) {
                $p[] = "{$key} must be a whole number between {$min} and {$max}.";
            }
        }

        return $p;
    }

    // ---------------------------------------------------------------- accessors

    public function str(string $key, int $max = 255): string
    {
        $v = $this->fields[$key] ?? null;
        if ($v === null || is_array($v)) {
            return '';
        }

        return Str::limit(trim(preg_replace('/\s+/u', ' ', strip_tags((string) $v))), $max, '');
    }

    public function int(string $key): ?int
    {
        $v = $this->fields[$key] ?? null;

        return is_numeric($v) ? (int) $v : null;
    }

    public function isHourly(): bool
    {
        return $this->hours() !== null && $this->str('dropoff_location') === '';
    }

    /** Hours from a number, "4", "4 hours" or an ISO-8601 duration ("PT4H", "PT90M"). */
    public function hours(): ?float
    {
        $v = $this->fields['hourly_duration_hours'] ?? null;
        if ($v === null || is_array($v)) {
            return null;
        }
        if (is_numeric($v)) {
            return (float) $v;
        }
        $v = trim((string) $v);
        if (preg_match('/^P(?:T(?:(\d+(?:\.\d+)?)H)?(?:(\d+)M)?)$/i', $v, $m) && ($m[1] ?? '') . ($m[2] ?? '') !== '') {
            return (float) ($m[1] ?? 0) + ((int) ($m[2] ?? 0)) / 60;
        }
        if (preg_match('/^(\d+(?:\.\d+)?)\s*(h|hr|hrs|hour|hours)?$/i', $v, $m)) {
            return (float) $m[1];
        }

        return null;
    }

    /** Pickup time; a value without an offset is read in $timezone (the pickup's, see A2ABookingService::pickupTimezone). */
    public function pickupAt(string $timezone): ?Carbon
    {
        $raw = $this->str('pickup_datetime', 64);
        if ($raw === '') {
            return null;
        }
        try {
            return Carbon::parse($raw, $timezone);
        } catch (\Throwable $e) {
            return null;
        }
    }

    public function phone(): ?string
    {
        $raw = $this->str('contact_phone', 40);

        return $raw === '' ? null : app(OrderObserver::class)->sanitizePhoneNumber($raw);
    }

    public function email(): ?string
    {
        $email = $this->str('contact_email', 191);

        return $email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) ? $email : null;
    }

    /** One line for task messages and SMS, e.g. "Sat Dec 20 3:30 PM EST · JFK → 30 Rock · 2 pax". */
    public function summary(string $timezone): string
    {
        $at    = $this->pickupAt($timezone)?->setTimezone($timezone)->format('D M j g:i A T');
        $route = $this->isHourly()
            ? $this->str('pickup_location', 80) . ' (hourly, ' . rtrim(rtrim(number_format($this->hours(), 1), '0'), '.') . ' h)'
            : $this->str('pickup_location', 80) . ' → ' . $this->str('dropoff_location', 80);
        $pax = $this->int('passenger_count');

        return implode(' · ', array_filter([$at, $route, $pax ? "{$pax} pax" : null]));
    }
}
