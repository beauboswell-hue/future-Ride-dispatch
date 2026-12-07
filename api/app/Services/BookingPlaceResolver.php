<?php

namespace App\Services;

use Fleetbase\FleetOps\Models\Place;
use Fleetbase\LaravelMysqlSpatial\Types\Point;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Resolves raw booking-portal place arrays into Place records with real coordinates
 * before Fleetbase's own Place::createFromMixed() runs.
 *
 * Order of precedence for coordinates:
 *   1. Explicit coordinates in the payload (latitude/longitude, lat/lng, location)
 *   2. Known NYC-area airports (EWR/JFK/LGA/TEB/HPN) -> canonical address + fixed coordinates
 *   3. Google geocoding of the *normalized* address (successes cached, failures never cached)
 *   4. [0, 0] with meta.geocode_failed = true (surfaced as a dispatch warning in the order notes)
 *
 * The resolved Place's uuid replaces the raw array in the request payload, so the vendor
 * controller does not geocode the messy string a second time.
 */
class BookingPlaceResolver
{
    public const GEOCODE_FAILED_WARNING = '[WARNING: Address geocoding failed - verify route coordinates]';

    /**
     * Canonical, geocodable airport records. Coordinates are [lat, lng].
     */
    public const AIRPORTS = [
        'EWR' => [
            'name'        => 'Newark Liberty International Airport (EWR)',
            'street1'     => '3 Brewster Rd',
            'city'        => 'Newark',
            'province'    => 'NJ',
            'postal_code' => '07114',
            'lat'         => 40.689500,
            'lng'         => -74.174500,
            'pattern'     => '/\bnewark\s+(liberty\s+)?(international|intl|int\'?l|airport)\b/i',
        ],
        'JFK' => [
            'name'        => 'John F. Kennedy International Airport (JFK)',
            'street1'     => 'JFK Airport',
            'city'        => 'Queens',
            'province'    => 'NY',
            'postal_code' => '11430',
            'lat'         => 40.641300,
            'lng'         => -73.778100,
            'pattern'     => '/\b(john\s+f\.?\s+)?kennedy\s+(international|intl|airport)\b/i',
        ],
        'LGA' => [
            'name'        => 'LaGuardia Airport (LGA)',
            'street1'     => 'LaGuardia Airport',
            'city'        => 'East Elmhurst',
            'province'    => 'NY',
            'postal_code' => '11371',
            'lat'         => 40.776900,
            'lng'         => -73.874000,
            'pattern'     => '/\bla\s?guardia\b/i',
        ],
        'TEB' => [
            'name'        => 'Teterboro Airport (TEB)',
            'street1'     => '111 Industrial Ave',
            'city'        => 'Teterboro',
            'province'    => 'NJ',
            'postal_code' => '07608',
            'lat'         => 40.850100,
            'lng'         => -74.060800,
            'pattern'     => '/\bteterboro\s+(airport|airfield)\b/i',
        ],
        'HPN' => [
            'name'        => 'Westchester County Airport (HPN)',
            'street1'     => '240 Airport Rd',
            'city'        => 'White Plains',
            'province'    => 'NY',
            'postal_code' => '10604',
            'lat'         => 41.067000,
            'lng'         => -73.707600,
            'pattern'     => '/\b(westchester\s+(county\s+)?airport|white\s+plains\s+airport)\b/i',
        ],
    ];

    /**
     * Generic label names that portals put in `name` and that should never be shown as a place name.
     */
    protected const LABEL_NAMES = '/^(online\s+booking\s+)?(pickup|pick-up|drop-?off|destination|return)(\s+(location|destination|address|place|point))?$/i';

    /**
     * Resolve every array place in payload.pickup / payload.dropoff / payload.return
     * into a Place uuid. Returns the modified payload.
     */
    public static function resolvePayloadPlaces(array $payload, ?string $passengerName = null): array
    {
        foreach (['pickup', 'dropoff', 'return'] as $type) {
            if (!isset($payload[$type]) || !is_array($payload[$type])) {
                continue;
            }

            $raw = $payload[$type];

            // Already referencing an existing place -> leave for the vendor logic.
            if (Str::isUuid((string) data_get($raw, 'uuid')) || Str::startsWith((string) (data_get($raw, 'id') ?? data_get($raw, 'public_id')), 'place_')) {
                continue;
            }

            try {
                $place = static::resolve($raw, $type, $passengerName);
                if ($place) {
                    $payload[$type] = $place->uuid;
                }
            } catch (\Throwable $e) {
                // Never block a booking: fall back to the vendor's own handling.
                Log::error('BookingPlaceResolver failed; falling back to vendor place creation', [
                    'type'  => $type,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return $payload;
    }

    /**
     * Build (or reuse) a Place from a raw portal place array.
     */
    public static function resolve(array $raw, string $type = 'pickup', ?string $passengerName = null): ?Place
    {
        $values = static::normalize($raw, $type, $passengerName);
        if ($values === null) {
            return null;
        }

        $point  = static::explicitPoint($raw);
        $source = 'payload';

        if (!$point && !empty($values['_airport'])) {
            $airport = static::AIRPORTS[$values['_airport']];
            $point   = new Point($airport['lat'], $airport['lng']);
            $source  = 'airport:' . $values['_airport'];
        }

        if (!$point) {
            [$point, $status] = static::geocode(static::geocodingQuery($values));
            $source           = $point ? 'google' : 'failed:' . $status;
        }

        unset($values['_airport']);

        $meta = is_array($raw['meta'] ?? null) ? $raw['meta'] : [];
        $meta['geocode_source'] = $source;
        if ($point) {
            unset($meta['geocode_failed']);
        } else {
            $meta['geocode_failed'] = true;
            Log::warning('Booking place geocoding failed', [
                'type'   => $type,
                'query'  => static::geocodingQuery($values),
                'source' => $source,
            ]);
        }

        $values['location'] = $point ?: new Point(0, 0);
        if (session('company')) {
            $values['company_uuid'] = session('company');
        }
        $values['meta']     = $meta;

        if ($existing = Place::findExistingSharedPlace($values)) {
            $existing = Place::hydrateSharedPlace($existing, $values);
            // hydrateSharedPlace only fills a [0,0] location; make sure a stale failure flag doesn't stick.
            if ($point && data_get($existing->meta, 'geocode_failed')) {
                $existing->meta = array_merge((array) $existing->meta, ['geocode_failed' => false, 'geocode_source' => $source]);
                $existing->save();
            }

            return $existing;
        }

        return Place::create($values);
    }

    /**
     * Normalize the raw place array into clean Place attributes.
     */
    public static function normalize(array $raw, string $type = 'pickup', ?string $passengerName = null): ?array
    {
        $street1 = static::cleanString($raw['street1'] ?? $raw['address'] ?? $raw['location_string'] ?? '');
        $street2 = static::cleanString($raw['street2'] ?? '');
        $city    = static::cleanString($raw['city'] ?? '');
        $prov    = static::cleanString($raw['province'] ?? $raw['state'] ?? '');
        $zip     = static::cleanString($raw['postal_code'] ?? $raw['zip'] ?? '');
        $country = static::cleanString($raw['country'] ?? '') ?: 'US';
        $name    = static::cleanString($raw['name'] ?? '');
        $haystack = implode(' ', [$raw['name'] ?? '', $raw['street1'] ?? '', $raw['street2'] ?? '', $raw['location_string'] ?? '']);

        if ($street1 === '' && $city === '' && $zip === '' && !static::explicitPoint($raw)) {
            return null;
        }

        // Known airport -> canonical record, keeping terminal info for the chauffeur.
        if ($code = static::detectAirport($haystack)) {
            $airport  = static::AIRPORTS[$code];
            $terminal = static::extractTerminal($haystack);

            return array_filter([
                '_airport'    => $code,
                'name'        => $airport['name'],
                'street1'     => $airport['street1'],
                'street2'     => $terminal,
                'city'        => $airport['city'],
                'province'    => $airport['province'],
                'postal_code' => $airport['postal_code'],
                'country'     => 'US',
                'phone'       => $raw['phone'] ?? null,
            ], fn ($v) => $v !== null && $v !== '');
        }

        // "NEW YORK HILTON MIDTOWN 1335 AVE. OF THE AMERICAS" -> venue name + street address.
        $venue = null;
        if (preg_match('/^([^\d,]{3,}?)\s+(\d+[A-Za-z]?(?:-\d+)?\s+[A-Za-z].*)$/', $street1, $m) && str_word_count($m[1]) >= 2) {
            $venue   = trim($m[1]);
            $street1 = trim($m[2]);
        }

        // Generic labels, passenger names and "(Pickup)" tags are not place names.
        $isLabel = $name === ''
            || preg_match(static::LABEL_NAMES, $name)
            || preg_match('/\((pickup|drop-?off)\)/i', $name)
            || ($passengerName && trim($passengerName) !== '' && stripos($name, trim($passengerName)) !== false);
        if ($isLabel) {
            $name = $venue ?? $street1;
        }

        // US state names are not countries; keep country a 2-letter code where obvious.
        if (preg_match('/^(usa?|united states( of america)?)$/i', $country)) {
            $country = 'US';
        }

        return array_filter([
            'name'        => $name,
            'street1'     => $street1,
            'street2'     => $street2,
            'city'        => $city,
            'province'    => strlen($prov) === 2 ? strtoupper($prov) : $prov,
            'postal_code' => $zip,
            'country'     => $country,
            'phone'       => $raw['phone'] ?? null,
        ], fn ($v) => $v !== null && $v !== '');
    }

    /**
     * Strip pasted-in noise from a single address field.
     */
    public static function cleanString($value): string
    {
        if (!is_scalar($value)) {
            return '';
        }

        $s = (string) $value;
        $s = str_replace(["\t", "\r", "\n"], ' ', $s);
        // Leading pickup time copied from an itinerary: "11:59 PM ..."
        $s = preg_replace('/^\s*\d{1,2}:\d{2}\s*(am|pm|a\.m\.|p\.m\.)?\s+/i', '', $s);
        // Leading labels: "DROPOFF DESTINATION - ", "Pickup Location: ", "Destination – "
        $s = preg_replace('/^\s*(pickup|pick-up|drop-?off|destination)(\s+(location|destination|address))?\s*[-:–—]\s*/iu', '', $s);
        // Duplicate / dangling separators.
        $s = preg_replace('/\s*,(\s*,)+/', ',', $s);
        $s = preg_replace('/\s+,/', ',', $s);
        $s = preg_replace('/\s{2,}/', ' ', $s);
        $s = preg_replace('/,\s*united states\s*$/i', '', $s);

        return trim($s, " \t,;-");
    }

    /**
     * Detect one of the supported airports in free text.
     */
    public static function detectAirport(string $text): ?string
    {
        foreach (static::AIRPORTS as $code => $airport) {
            // Bare code, but not street names like "JFK Blvd" or "JFK Expressway".
            if (preg_match('/\b' . $code . '\b(?!\s+(blvd|boulevard|ave|avenue|st|street|rd|road|dr|drive|expy|expressway|pkwy|parkway|plaza|way)\b)/i', $text)) {
                return $code;
            }
            if (preg_match($airport['pattern'], $text)) {
                return $code;
            }
        }

        return null;
    }

    protected static function extractTerminal(string $text): ?string
    {
        if (preg_match('/\b(terminal|term\.?)\s*([A-Z0-9]{1,2})\b/i', $text, $m)) {
            return 'Terminal ' . strtoupper($m[2]);
        }
        if (preg_match('/\b(FBO|private\s+aviation|signature|atlantic\s+aviation|meridian|jet\s+aviation)\b/i', $text, $m)) {
            return ucwords(strtolower($m[1]));
        }

        return null;
    }

    /**
     * Read explicit coordinates from the payload. Accepts:
     *   latitude/longitude, lat/lng, lat/lon, location {lat,lng}, location {type:Point, coordinates:[lng,lat]}
     */
    public static function explicitPoint(array $raw): ?Point
    {
        $lat = $raw['latitude'] ?? $raw['lat'] ?? data_get($raw, 'location.lat') ?? data_get($raw, 'location.latitude') ?? null;
        $lng = $raw['longitude'] ?? $raw['lng'] ?? $raw['lon'] ?? data_get($raw, 'location.lng') ?? data_get($raw, 'location.longitude') ?? null;

        if (($lat === null || $lng === null) && is_array(data_get($raw, 'location.coordinates'))) {
            $c   = data_get($raw, 'location.coordinates');
            $lng = $c[0] ?? null;
            $lat = $c[1] ?? null;
        }

        if (!is_numeric($lat) || !is_numeric($lng)) {
            return null;
        }

        $lat = (float) $lat;
        $lng = (float) $lng;

        if (abs($lat) > 90 || abs($lng) > 180 || (abs($lat) < 0.0001 && abs($lng) < 0.0001)) {
            return null;
        }

        return new Point($lat, $lng);
    }

    public static function geocodingQuery(array $values): string
    {
        $parts = array_filter([
            $values['street1'] ?? null,
            $values['city'] ?? null,
            trim(($values['province'] ?? '') . ' ' . ($values['postal_code'] ?? '')),
            $values['country'] ?? null,
        ]);

        return implode(', ', array_unique($parts));
    }

    /**
     * Geocode via Google directly so we get the API status for logging and only cache successes
     * (the geocoder-laravel cache stores empty results for months).
     *
     * @return array{0: ?Point, 1: string} [point, status]
     */
    public static function geocode(string $query): array
    {
        $query = trim($query);
        if ($query === '') {
            return [null, 'EMPTY_QUERY'];
        }

        $key = env('GOOGLE_MAPS_API_KEY');
        if (!$key) {
            return [null, 'NO_API_KEY'];
        }

        $cacheKey = 'booking-geocode:' . sha1(strtolower($query));
        $store    = config('geocoder.cache.store');
        $cache    = $store ? Cache::store($store) : Cache::store();

        if ($hit = $cache->get($cacheKey)) {
            return [new Point($hit[0], $hit[1]), 'OK_CACHED'];
        }

        try {
            $response = Http::timeout(8)->get('https://maps.googleapis.com/maps/api/geocode/json', [
                'address' => $query,
                'region'  => 'us',
                'key'     => $key,
            ]);
        } catch (\Throwable $e) {
            return [null, 'HTTP_ERROR'];
        }

        $status = (string) $response->json('status', 'HTTP_' . $response->status());
        if ($status !== 'OK') {
            if ($status === 'REQUEST_DENIED' || $status === 'OVER_QUERY_LIMIT') {
                Log::error('Google geocoding unavailable: ' . $status, ['error_message' => $response->json('error_message')]);
            }

            return [null, $status];
        }

        $lat = $response->json('results.0.geometry.location.lat');
        $lng = $response->json('results.0.geometry.location.lng');
        if (!is_numeric($lat) || !is_numeric($lng)) {
            return [null, 'NO_GEOMETRY'];
        }

        $cache->put($cacheKey, [(float) $lat, (float) $lng], now()->addDays(90));

        return [new Point((float) $lat, (float) $lng), 'OK'];
    }
}
