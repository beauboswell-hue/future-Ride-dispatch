<?php

namespace App\Services\Timezone;

use App\Services\BookingPlaceResolver;
use Fleetbase\FleetOps\Models\Place;

/**
 * IANA timezone of a ride's pickup. Offline: coordinates first, then the US state in the address,
 * then DEFAULT. Stamped on every ride as order.meta.pickup_timezone (see OrderObserver).
 */
class PickupTimezone
{
    public const DEFAULT = 'America/New_York';

    /** States with two timezones use the one most of their population lives in. */
    protected const STATES = [
        'America/New_York'    => ['CT' => 'Connecticut', 'DC' => 'District of Columbia', 'DE' => 'Delaware', 'FL' => 'Florida', 'GA' => 'Georgia', 'IN' => 'Indiana', 'KY' => 'Kentucky', 'MA' => 'Massachusetts', 'MD' => 'Maryland', 'ME' => 'Maine', 'MI' => 'Michigan', 'NC' => 'North Carolina', 'NH' => 'New Hampshire', 'NJ' => 'New Jersey', 'NY' => 'New York', 'OH' => 'Ohio', 'PA' => 'Pennsylvania', 'RI' => 'Rhode Island', 'SC' => 'South Carolina', 'VA' => 'Virginia', 'VT' => 'Vermont', 'WV' => 'West Virginia'],
        'America/Chicago'     => ['AL' => 'Alabama', 'AR' => 'Arkansas', 'IA' => 'Iowa', 'IL' => 'Illinois', 'KS' => 'Kansas', 'LA' => 'Louisiana', 'MN' => 'Minnesota', 'MO' => 'Missouri', 'MS' => 'Mississippi', 'ND' => 'North Dakota', 'NE' => 'Nebraska', 'OK' => 'Oklahoma', 'SD' => 'South Dakota', 'TN' => 'Tennessee', 'TX' => 'Texas', 'WI' => 'Wisconsin'],
        'America/Denver'      => ['CO' => 'Colorado', 'ID' => 'Idaho', 'MT' => 'Montana', 'NM' => 'New Mexico', 'UT' => 'Utah', 'WY' => 'Wyoming'],
        'America/Los_Angeles' => ['CA' => 'California', 'NV' => 'Nevada', 'OR' => 'Oregon', 'WA' => 'Washington'],
        'America/Phoenix'     => ['AZ' => 'Arizona'],
        'America/Anchorage'   => ['AK' => 'Alaska'],
        'Pacific/Honolulu'    => ['HI' => 'Hawaii'],
    ];

    private static ?array $data = null;

    /** Timezone of a pickup place, or null when neither its coordinates nor its address tell. */
    public static function forPlace(?Place $place): ?string
    {
        if (!$place) {
            return null;
        }

        $point = $place->location;
        if (is_object($point) && method_exists($point, 'getLat') && ($tz = self::forCoordinates($point->getLat(), $point->getLng()))) {
            return $tz;
        }

        return self::forState((string) $place->province)
            ?? self::forAddressText(implode(', ', array_filter([$place->street1, $place->city, $place->province])))
            ?? self::forAddressText((string) $place->name);
    }

    /**
     * Timezone of a typed pickup address, before its Place exists. Geocodes the same way the booking
     * will (known airports are fixed, Google results are cached), so both agree.
     */
    public static function forAddress(string $address): string
    {
        if (trim($address) === '') {
            return self::DEFAULT;
        }

        try {
            if ($values = BookingPlaceResolver::normalize(['address' => $address])) {
                $airport = BookingPlaceResolver::AIRPORTS[$values['_airport'] ?? ''] ?? null;
                if ($airport) {
                    return self::forCoordinates($airport['lat'], $airport['lng']) ?? self::DEFAULT;
                }
                [$point] = BookingPlaceResolver::geocode(BookingPlaceResolver::geocodingQuery($values));
                if ($point && ($tz = self::forCoordinates($point->getLat(), $point->getLng()))) {
                    return $tz;
                }
            }
        } catch (\Throwable $e) {
            report($e); // fall through to the address text; a booking must never fail on this
        }

        return self::forAddressText($address) ?? self::DEFAULT;
    }

    /** Port of tz-lookup: walk a packed quadtree down to the timezone index. [0, 0] means "not geocoded" here. */
    public static function forCoordinates($lat, $lng): ?string
    {
        if (!is_numeric($lat) || !is_numeric($lng)) {
            return null;
        }
        $lat = (float) $lat;
        $lng = (float) $lng;
        if (abs($lat) >= 90 || abs($lng) > 180 || ($lat == 0.0 && $lng == 0.0)) {
            return null;
        }

        [$tree, $zones] = self::$data ??= require __DIR__ . '/tz-lookup-data.php';
        $count = count($zones);
        $read  = fn (int $at): int => 56 * ord($tree[$at]) + ord($tree[$at + 1]) - 1995;

        $node = -1;
        $x    = 48 * (180 + $lng) / 360.00000000000006;
        $y    = 24 * (90 - $lat) / 180.00000000000003;
        $u    = (int) $x;
        $v    = (int) $y;
        $k    = $read(96 * $v + 2 * $u);
        while ($k + $count < 3136) {
            $node = $node + $k + 1;
            $x    = fmod(2 * ($x - $u), 2);
            $y    = fmod(2 * ($y - $v), 2);
            $u    = (int) $x;
            $v    = (int) $y;
            $k    = $read(8 * $node + 4 * $v + 2 * $u + 2304);
        }

        return self::valid($zones[$k + $count - 3136] ?? null);
    }

    /** "NY", "New York" → timezone. */
    public static function forState(string $state): ?string
    {
        $state = trim($state);
        foreach (self::STATES as $tz => $states) {
            foreach ($states as $code => $name) {
                if (strcasecmp($state, $code) === 0 || strcasecmp($state, $name) === 0) {
                    return $tz;
                }
            }
        }

        return null;
    }

    /** The state at the end of an address: "…, Bronx, NY 10451 - UNITED STATES", "…, Los Angeles, California". */
    public static function forAddressText(string $address): ?string
    {
        $text = preg_replace('/[\s,\-]*\b(united states( of america)?|u\.?s\.?a?\.?)\s*$/i', '', trim($address));
        $text = preg_replace('/[\s,\-]*\b\d{5}(-\d{4})?$/', '', trim($text));

        return preg_match('/(?:^|,)\s*([A-Za-z][A-Za-z ]+)$/', trim($text), $m) ? self::forState($m[1]) : null;
    }

    /** A timezone name this PHP knows, or null. */
    public static function valid($tz): ?string
    {
        if (!is_string($tz) || $tz === '') {
            return null;
        }
        try {
            new \DateTimeZone($tz);
        } catch (\Throwable $e) {
            return null;
        }

        return str_contains($tz, '/') ? $tz : null;
    }
}
