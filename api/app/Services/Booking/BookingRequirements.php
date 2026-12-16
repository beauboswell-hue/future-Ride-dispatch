<?php

namespace App\Services\Booking;

use App\Observers\OrderObserver;
use Carbon\Carbon;
use Illuminate\Support\Str;

/**
 * What every ride needs before it may be created, shared by the MCP create_booking tool and the
 * console's Ask AI. Nothing is defaulted: a missing detail is reported so the caller asks for it.
 */
class BookingRequirements
{
    public const REQUIRED = [
        'passenger_name', 'passenger_phone', 'pickup_date', 'pickup_time', 'pickup_address', 'dropoff_address',
        'vehicle_type', 'passenger_count', 'child_seats',
    ];

    /** Vehicle => most passengers it takes. */
    public const VEHICLES = ['Executive Sedan' => 4, 'Luxury SUV' => 6];

    public const CONFIRMATION = 'Your booking request has been received. You will receive a confirmation shortly.';

    protected const MAX_CHILD_SEATS = 10;

    /** Filler a model may send instead of asking; the same as not answering. */
    protected const PLACEHOLDERS = ['tbd', 'tba', 'n/a', 'na', 'none', 'null', 'undefined', 'unknown', 'not provided', 'not given', 'not specified', 'to be determined', '-', '?'];

    /** JSON Schema properties for the required and optional fields. */
    public static function schemaProperties(string $timeNote): array
    {
        $string = fn (string $description, array $more = []) => ['type' => 'string', 'description' => $description] + $more;

        return [
            'passenger_name'  => $string('Passenger full name.', ['minLength' => 1]),
            'passenger_phone' => $string('Passenger phone number, e.g. +12125550100. US numbers may omit +1. Placeholders such as "TBD" are rejected.', ['minLength' => 1]),
            'pickup_date'     => $string('Pickup date, YYYY-MM-DD.', ['pattern' => '^\d{4}-\d{2}-\d{2}$']),
            'pickup_time'     => $string('Pickup time with AM/PM ("1:30 PM") or 24-hour ("13:30"). ' . $timeNote, ['minLength' => 1]),
            'pickup_address'  => $string('Pickup address, airport or venue.', ['minLength' => 1]),
            'dropoff_address' => $string('Drop-off address, airport or venue.', ['minLength' => 1]),
            'vehicle_type'    => $string('"Executive Sedan": up to 4 passengers. "Luxury SUV": up to 6 passengers.', ['enum' => array_keys(self::VEHICLES)]),
            'passenger_count' => ['type' => 'integer', 'minimum' => 1, 'maximum' => max(self::VEHICLES), 'description' => 'Number of passengers, 1 to 6. More than 4 needs a Luxury SUV.'],
            'child_seats'     => ['type' => 'integer', 'minimum' => 0, 'description' => 'Number of child seats. Ask; send 0 only when none are needed.'],
            'flight_number'   => $string('Optional. Airline and flight number, e.g. AA1234.'),
            'luggage_count'   => ['type' => 'integer', 'minimum' => 0, 'description' => 'Optional. Number of bags.'],
            'notes'           => $string('Optional. Any other instructions.'),
            'passenger_email' => $string('Optional. Passenger email.'),
        ];
    }

    /**
     * Check the booking fields and tidy their values.
     *
     * @param string|\Closure $timezone timezone the pickup time is in; a closure gets the pickup address
     *                                  and only runs once date, time and address are usable
     *
     * @return array{values: array, missing: string[], invalid: array<int, array{field: string, message: string}>, pickup_at: ?Carbon}
     */
    public static function check(array $in, string|\Closure $timezone): array
    {
        $values  = [];
        $missing = [];
        $invalid = [];
        $fail    = function (string $field, string $message) use (&$invalid) {
            $invalid[] = ['field' => $field, 'message' => $message];
        };

        foreach (self::REQUIRED as $field) {
            $value = $in[$field] ?? null;
            if (is_array($value) || is_bool($value)) {
                $fail($field, 'has the wrong type.');
            } elseif (self::isBlank($value)) {
                $missing[] = $field;
            } else {
                $values[$field] = is_string($value) ? trim($value) : $value;
            }
        }

        foreach (['passenger_name' => 120, 'pickup_address' => 255, 'dropoff_address' => 255] as $field => $max) {
            if (isset($values[$field])) {
                $values[$field] = Str::limit(trim(preg_replace('/\s+/u', ' ', strip_tags((string) $values[$field]))), $max, '');
                if ($values[$field] === '') {
                    unset($values[$field]);
                    $missing[] = $field;
                }
            }
        }

        if (isset($values['passenger_phone'])) {
            $phone = app(OrderObserver::class)->sanitizePhoneNumber((string) $values['passenger_phone']);
            $phone ? $values['passenger_phone'] = $phone : $fail('passenger_phone', 'must be a valid phone number, e.g. +12125550100.');
        }

        $dateOk = false;
        if (isset($values['pickup_date'])) {
            $dateOk = preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', (string) $values['pickup_date'], $m) && checkdate((int) $m[2], (int) $m[3], (int) $m[1]);
            if (!$dateOk) {
                $fail('pickup_date', 'must be a real date as YYYY-MM-DD.');
            }
        }
        $time = null;
        if (isset($values['pickup_time'])) {
            $time = self::time((string) $values['pickup_time']);
            $time ? $values['pickup_time'] = $time : $fail('pickup_time', 'must be a time such as "1:30 PM" or "13:30".');
        }

        $pickupAt = null;
        if ($dateOk && $time && isset($values['pickup_address'])) {
            $tz       = is_string($timezone) ? $timezone : $timezone($values['pickup_address']);
            $pickupAt = Carbon::parse("{$values['pickup_date']} {$time}", $tz);
            if ($pickupAt->lt(Carbon::now()->subMinutes(15))) {
                $fail('pickup_date', 'and pickup_time are in the past.');
            } elseif ($pickupAt->gt(Carbon::now()->addYear())) {
                $fail('pickup_date', 'is more than a year away.');
            }
        }

        if (isset($values['vehicle_type'])) {
            $given   = (string) $values['vehicle_type'];
            $vehicle = collect(array_keys(self::VEHICLES))->first(fn ($v) => strcasecmp($v, $given) === 0);
            $vehicle ? $values['vehicle_type'] = $vehicle
                : $fail('vehicle_type', 'must be "Executive Sedan" (up to 4 passengers) or "Luxury SUV" (up to 6 passengers), not "' . Str::limit(strip_tags($given), 40) . '".');
        }

        $most = max(self::VEHICLES);
        foreach (['passenger_count' => [1, $most], 'child_seats' => [0, self::MAX_CHILD_SEATS], 'luggage_count' => [0, 100]] as $field => [$min, $max]) {
            $value = $field === 'luggage_count' ? ($in[$field] ?? null) : ($values[$field] ?? null);
            if ($value === null || $value === '') {
                continue;
            }
            $int = self::integer($value);
            if ($int === null || $int < $min || $int > $max) {
                $fail($field, "must be a whole number from {$min} to {$max}.");
            } else {
                $values[$field] = $int;
                $limit = $field === 'passenger_count' ? (self::VEHICLES[$values['vehicle_type'] ?? ''] ?? $most) : null;
                if ($limit !== null && $int > $limit) {
                    $fail('passenger_count', "is {$int}, but an {$values['vehicle_type']} takes up to {$limit} passengers; use \"Luxury SUV\".");
                }
            }
        }

        $email = is_scalar($in['passenger_email'] ?? null) ? trim((string) $in['passenger_email']) : '';
        if (!self::isBlank($email)) {
            filter_var($email, FILTER_VALIDATE_EMAIL) ? $values['passenger_email'] = $email : $fail('passenger_email', 'is not a valid email address.');
        }

        return [
            'values'    => $values,
            'missing'   => array_values(array_intersect(self::REQUIRED, $missing)),
            'invalid'   => $invalid,
            'pickup_at' => $pickupAt,
        ];
    }

    /** The problems as sentences; empty when the booking is complete. */
    public static function messages(array $check): array
    {
        return array_merge(
            $check['missing'] ? ['Missing required fields: ' . implode(', ', $check['missing']) . '.'] : [],
            array_map(fn ($i) => "{$i['field']} {$i['message']}", $check['invalid'])
        );
    }

    protected static function isBlank($value): bool
    {
        return $value === null || (is_string($value) && in_array(Str::lower(trim($value)), ['', ...self::PLACEHOLDERS], true));
    }

    protected static function integer($value): ?int
    {
        if (is_float($value) && floor($value) === $value) {
            return (int) $value; // JSON 4.0
        }

        return is_int($value) || (is_string($value) && preg_match('/^\d{1,4}$/', trim($value))) ? (int) $value : null;
    }

    /** "1:30 PM", "1pm", "13:30" or "13:30:00" → "13:30"; null for anything else. */
    protected static function time(string $raw): ?string
    {
        if (!preg_match('/^(\d{1,2})(?::(\d{2}))?(?::\d{2})?\s*(?:([ap])\.?\s?m\.?)?$/i', trim($raw), $m)) {
            return null;
        }
        $hour   = (int) $m[1];
        $minute = (int) ($m[2] ?? 0);
        $half   = Str::lower($m[3] ?? '');
        if ($minute > 59 || ($half === '' && (($m[2] ?? '') === '' || $hour > 23)) || ($half !== '' && ($hour < 1 || $hour > 12) && $hour < 13) || $hour > 23) {
            return null;
        }
        if ($half !== '' && $hour <= 12) {
            $hour = $hour % 12 + ($half === 'p' ? 12 : 0);
        } elseif ($half === 'a') {
            return null; // "13:30 AM"
        }

        return sprintf('%02d:%02d', $hour, $minute);
    }
}
