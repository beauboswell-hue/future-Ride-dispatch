<?php

namespace App\Services\AiDispatch;

use App\Observers\OrderObserver;
use App\Services\BookingPlaceResolver;
use App\Services\RideSeries\RideSeriesService;
use App\Services\WebBookingNoteFormatter;
use Carbon\Carbon;
use Fleetbase\FleetOps\Events\OrderReady;
use Fleetbase\FleetOps\Flow\Activity;
use Fleetbase\FleetOps\Models\Contact;
use Fleetbase\FleetOps\Models\Driver;
use Fleetbase\FleetOps\Models\Order;
use Fleetbase\FleetOps\Models\OrderConfig;
use Fleetbase\FleetOps\Models\Payload;
use Fleetbase\FleetOps\Models\Place;
use Fleetbase\Models\Permission;
use Fleetbase\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * "Prepare & Confirm" write actions for the AI dispatch assistant.
 *
 * The model can only call prepare*(). Each validates its input against the
 * session company and stores a short-lived, single-use pending action in the
 * cache. Nothing is written to the database until a human approves the card,
 * which calls execute() via POST /int/v1/ai/dispatch-assistant/confirm.
 * execute() re-validates everything and goes through Fleetbase's own Order /
 * Driver model methods so OrderObserver (SMS, Google Calendar, live cache)
 * and the FleetOps activity/tracking events fire exactly as they do for
 * console and booking-portal changes.
 */
class DispatchActions
{
    public const TTL_MINUTES = 30;

    protected const CACHE_PREFIX = 'ai-dispatch:pending:';

    /** Spoken/typed status words → this company's flow activity codes. */
    public const STATUS_ALIASES = [
        'dispatched'         => 'dispatched',
        'dispatch'           => 'dispatched',
        'en_route'           => 'enroute_pickup',
        'enroute'            => 'enroute_pickup',
        'en-route'           => 'enroute_pickup',
        'enroute_pickup'     => 'enroute_pickup',
        'on_the_way'         => 'enroute_pickup',
        'on_location'        => 'on_location',
        'arrived'            => 'on_location',
        'pob'                => 'pob',
        'passenger_on_board' => 'pob',
        'completed'          => 'completed',
        'complete'           => 'completed',
        'done'               => 'completed',
        'canceled'           => 'canceled',
        'cancelled'          => 'canceled',
        'cancel'             => 'canceled',
    ];

    /** Permission required to execute each action (checked at prepare and at confirm). */
    protected const PERMISSIONS = [
        'create_order'     => 'create order',
        'assign_driver'    => 'assign-driver-for order',
        'status:dispatched'=> 'dispatch order',
        'status:canceled'  => 'cancel order',
        'status:*'         => 'update order',
    ];

    public function __construct(
        protected string $companyUuid,
        protected string $userUuid,
        protected string $timezone = 'UTC'
    ) {
    }

    // ================================================================ prepare

    /**
     * @param array|null $copy set by prepareCopyTrip(): source order, source place uuids to duplicate,
     *                         extra meta to carry over and an optional driver to assign
     */
    public function prepareCreateOrder(array $in, ?array $copy = null): array
    {
        if ($denied = $this->denied('create_order')) {
            return $denied;
        }
        $tool = $copy ? (($copy['kind'] ?? 'trip') === 'ride' ? 'prepare_duplicate_ride' : 'prepare_copy_trip') : 'prepare_create_order';

        $errors   = [];
        $warnings = [];

        $name  = $this->clean($in['passenger_name'] ?? '', 120);
        $phone = $this->normalizePhone($in['passenger_phone'] ?? null);
        $email = $this->clean($in['passenger_email'] ?? '', 191);

        if ($name === '') {
            $errors[] = 'passenger_name is required.';
        }
        if (!empty($in['passenger_phone']) && !$phone) {
            $errors[] = 'passenger_phone is not a valid phone number.';
        }
        if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $errors[] = 'passenger_email is not a valid email address.';
        }
        if (!$phone && $email === '') {
            $errors[] = 'Provide at least a passenger phone or email.';
        }

        $pickupAt = null;
        if (empty($in['pickup_datetime'])) {
            $errors[] = 'pickup_datetime is required (YYYY-MM-DD HH:MM, company local time).';
        } else {
            try {
                $pickupAt = Carbon::parse((string) $in['pickup_datetime'], $this->timezone);
                if ($pickupAt->lt(Carbon::now($this->timezone)->subMinutes(15))) {
                    $errors[] = 'pickup_datetime is in the past.';
                } elseif ($pickupAt->gt(Carbon::now($this->timezone)->addYear())) {
                    $errors[] = 'pickup_datetime is more than a year away.';
                }
            } catch (\Throwable $e) {
                $errors[] = 'pickup_datetime could not be understood.';
            }
        }

        $pickupAddress  = $this->clean($in['pickup_address'] ?? '', 255);
        $dropoffAddress = $this->clean($in['dropoff_address'] ?? '', 255);
        if ($pickupAddress === '') {
            $errors[] = 'pickup_address is required.';
        }
        if ($dropoffAddress === '') {
            $errors[] = 'dropoff_address is required.';
        }

        $pax     = $this->intOrNull($in['passenger_count'] ?? null);
        $luggage = $this->intOrNull($in['luggage_count'] ?? null);
        $seats   = $this->intOrNull($in['child_seats'] ?? null);
        if ($seats !== null && ($seats < 0 || $seats > 10)) {
            $errors[] = 'child_seats must be between 0 and 10.';
        }
        if ($pax !== null && ($pax < 1 || $pax > 60)) {
            $errors[] = 'passenger_count must be between 1 and 60.';
        }
        if ($luggage !== null && ($luggage < 0 || $luggage > 100)) {
            $errors[] = 'luggage_count must be between 0 and 100.';
        }

        $flight = Str::upper(preg_replace('/\s+/', '', (string) ($in['flight_number'] ?? '')));
        if ($flight !== '' && !preg_match('/^[A-Z0-9]{2,3}\d{1,4}[A-Z]?$/', $flight)) {
            $errors[] = 'flight_number should look like "AA1234".';
        }

        $vehicle = $this->clean($in['vehicle_type'] ?? '', 80);
        $notes   = $this->clean($in['notes'] ?? '', 1000);

        if ($errors) {
            return ['ok' => false, 'errors' => $errors, 'hint' => "Ask the dispatcher for the missing or invalid details, then call {$tool} again."];
        }

        // Verify addresses up front so the dispatcher sees problems before approving.
        // Places reused from a copied order are already on the map; only geocode typed addresses.
        $pickupCheck  = !empty($copy['pickup_place_uuid']) ? ['found' => true, 'status' => 'SOURCE', 'label' => $pickupAddress] : $this->checkAddress($pickupAddress);
        $dropoffCheck = !empty($copy['dropoff_place_uuid']) ? ['found' => true, 'status' => 'SOURCE', 'label' => $dropoffAddress] : $this->checkAddress($dropoffAddress);
        foreach (['Pickup' => $pickupCheck, 'Drop-off' => $dropoffCheck] as $label => $check) {
            if (!$check['found']) {
                $warnings[] = "{$label} address could not be verified on the map ({$check['status']}); it will be saved as typed.";
            }
        }

        if ($pax === null) {
            $warnings[] = 'Passenger count not given.';
        }

        $customer = $this->findCustomer($phone, $email);
        if ($customer) {
            $warnings[] = "Will link to existing customer {$customer->name} ({$customer->public_id}).";
        }

        if ($duplicate = $this->nearbyTripFor($name, $phone, $pickupAt)) {
            $warnings[] = "Possible duplicate: {$duplicate->public_id} for this passenger is already scheduled at " . $this->localTime($duplicate->scheduled_at)->format('M j g:i A') . '.';
        }

        $driver = $copy['driver'] ?? null;
        if ($driver) {
            $warnings[] = "Also assigns {$driver->name}" . ($driver->online ? '.' : ' (currently offline).');
        }
        foreach ($copy['warnings'] ?? [] as $w) {
            $warnings[] = $w;
        }

        $params = [
            'passenger_name'  => $name,
            'passenger_phone' => $phone,
            'passenger_email' => $email ?: null,
            'pickup_at_utc'   => $pickupAt->copy()->utc()->toDateTimeString(),
            'pickup_address'  => $pickupAddress,
            'dropoff_address' => $dropoffAddress,
            'vehicle_type'    => $vehicle ?: null,
            'passenger_count' => $pax,
            'luggage_count'   => $luggage,
            'flight_number'   => $flight ?: null,
            'notes'           => $notes ?: null,
            'child_seats'     => $seats,
            'customer_uuid'   => $customer?->uuid,
        ];
        if ($copy) {
            $params += [
                'source_order_public_id' => $copy['source']->public_id,
                'pickup_place_uuid'      => $copy['pickup_place_uuid'] ?? null,
                'dropoff_place_uuid'     => $copy['dropoff_place_uuid'] ?? null,
                'waypoint_place_uuids'   => $copy['waypoint_place_uuids'] ?? [],
                'extra_meta'             => $copy['extra_meta'] ?? [],
                'driver_uuid'            => $driver?->uuid,
            ];
        }
        $stops = $copy['waypoint_labels'] ?? [];

        $fields = array_values(array_filter([
            ['label' => 'Passenger', 'value' => $name],
            $phone ? ['label' => 'Phone', 'value' => $phone] : null,
            $email ? ['label' => 'Email', 'value' => $email] : null,
            ['label' => 'Pickup time', 'value' => $pickupAt->format('D M j, Y g:i A T')],
            ['label' => 'Pickup', 'value' => $pickupCheck['label'] ?? $pickupAddress],
            $stops ? ['label' => 'Stops', 'value' => implode(' → ', $stops)] : null,
            ['label' => 'Drop-off', 'value' => $dropoffCheck['label'] ?? $dropoffAddress],
            $vehicle ? ['label' => 'Vehicle', 'value' => $vehicle] : null,
            ['label' => 'Passengers', 'value' => $pax ?? '—'],
            ['label' => 'Luggage', 'value' => $luggage ?? '—'],
            $seats !== null ? ['label' => 'Child seats', 'value' => $seats] : null,
            $flight ? ['label' => 'Flight', 'value' => $flight] : null,
            $notes ? ['label' => 'Notes', 'value' => $notes] : null,
            $copy ? ['label' => 'Driver', 'value' => $driver ? $driver->name : 'Unassigned'] : null,
            $copy ? ['label' => 'Copied from', 'value' => $copy['source']->public_id] : null,
        ]));

        $effects = ['Sends the dispatch SMS alert and the customer confirmation SMS', 'Adds a Google Calendar event'];
        if ($driver) {
            $effects[] = "Assigns {$driver->name} (driver assignment notifications apply)";
        }

        return $this->storePending('create_order', $params, [
            'title'   => ($copy && ($copy['kind'] ?? 'trip') !== 'ride') ? 'Copy Trip' : 'Create Ride',
            'summary' => ($copy ? ((($copy['kind'] ?? 'trip') === 'ride' ? 'Duplicate of ' : 'Trip copied from ') . "{$copy['source']->public_id} ") : 'New ride ') . "for {$name} on " . $pickupAt->format('M j \a\t g:i A') . '.',
            'fields'  => $fields,
            'effects' => $effects,
            'date'    => $pickupAt->toDateString(),
        ], $warnings);
    }

    /** Meta keys copied as-is from the source order (besides the passenger/vehicle/pax/seats fields). */
    protected const COPY_META_KEYS = ['luggage', 'bags', 'num_bags', 'bag_count', 'suitcases', 'special_instructions', 'comments'];

    /** Meta key fragments that identify a stored quote / rate, also copied. */
    protected const COPY_META_PRICE_PATTERN = '/(^|[_-])(quote|quoted|price|fare|rate|amount|currency|gratuity|tip|tolls?|surcharge|discount|total|subtotal)([_-]|$)/i';

    /**
     * What a copy of $source carries over: passenger, vehicle, pax, seats, luggage and notes
     * (fields), the source places and stops, stored fare/quote meta (extra_meta) and the
     * flight number (reported, never copied). Shared by prepareCopyTrip() and RideSeriesService.
     *
     * @return array{fields: array, pickup_place: ?Place, dropoff_place: ?Place, waypoints: \Illuminate\Support\Collection, extra_meta: array, flight: mixed}
     */
    public function copySource(Order $source): array
    {
        $source->loadMissing(['payload.pickup', 'payload.dropoff', 'payload.waypoints', 'customer']);

        $meta = $source->meta;
        $meta = is_array($meta) ? $meta : (json_decode(json_encode($meta), true) ?: []);
        $pick = function (array $keys) use ($meta) {
            foreach ($keys as $key) {
                $val = $meta[$key] ?? null;
                if (is_scalar($val) && trim((string) $val) !== '' && !in_array(Str::lower(trim((string) $val)), ['n/a', 'none', 'null', '-'], true)) {
                    return $val;
                }
            }

            return null;
        };

        $pickupPlace  = data_get($source, 'payload.pickup');
        $dropoffPlace = data_get($source, 'payload.dropoff');

        $notes = $pick(['notes']);
        if ($notes === null && $source->notes && !Str::contains($source->notes, ['PASSENGER:', 'Future Limo Dispatch'])) {
            $notes = $source->notes; // generated web-booking blocks are rebuilt by OrderObserver for the new order
        }

        $copied = [
            'passenger_name'  => $pick(['passenger_name', 'customer_name']) ?? data_get($source, 'customer.name'),
            'passenger_phone' => $pick(['passenger_phone', 'customer_phone']) ?? data_get($source, 'customer.phone'),
            'passenger_email' => $pick(['passenger_email', 'customer_email']) ?? data_get($source, 'customer.email'),
            'pickup_address'  => $this->placeLabel($pickupPlace),
            'dropoff_address' => $this->placeLabel($dropoffPlace),
            'vehicle_type'    => $pick(['vehicle_selection', 'vehicle_type', 'vehicle']),
            'passenger_count' => $pick(['passenger_count', 'passengers', 'pax', 'num_passengers', 'pax_count']),
            'luggage_count'   => $pick(['luggage_count', 'luggage', 'bags', 'num_bags', 'bag_count']),
            'child_seats'     => $pick(['child_seats', 'seats', 'child_seats_count', 'child_seat_count']),
            'notes'           => $notes,
        ];

        $extraMeta = [];
        foreach ($meta as $key => $val) {
            if (!is_string($key) || !(is_scalar($val) || is_array($val))) {
                continue;
            }
            if (in_array($key, self::COPY_META_KEYS, true) || preg_match(self::COPY_META_PRICE_PATTERN, $key)) {
                $extraMeta[$key] = $val;
            }
        }

        return [
            'fields'        => $copied,
            'pickup_place'  => $pickupPlace,
            'dropoff_place' => $dropoffPlace,
            'waypoints'     => collect(data_get($source, 'payload.waypoints') ?? []),
            'extra_meta'    => $extraMeta,
            'flight'        => $pick(['flight_number', 'flight', 'flight_no']),
        ];
    }


    /**
     * PREPARE a new ride (Order) copied from an existing one (same company). Passenger, trip
     * (pickup, stops, drop-off), vehicle, pax, seats, luggage, notes and any stored fare carry over;
     * the pickup time is new; no driver unless one is asked for. Fields in $in override the copied
     * values. $kind only changes the card: 'ride' = "Create Ride" (duplicate a whole ride),
     * 'trip' = "Copy Trip" (reuse the pickup/drop-off legs).
     */
    public function prepareCopyTrip(array $in, string $kind = 'trip'): array
    {
        if ($denied = $this->denied('create_order')) {
            return $denied;
        }

        $source = $this->findOrder((string) ($in['source_order_id'] ?? ''));
        if (!$source) {
            return ['ok' => false, 'errors' => ['Source order not found for this company. Use search_orders_by_customer to find it.']];
        }
        $src    = $this->copySource($source);
        $copied = $src['fields'];
        $pickupPlace  = $src['pickup_place'];
        $dropoffPlace = $src['dropoff_place'];

        // Dispatcher-supplied values win over the copy.
        $merged = $copied;
        foreach (['passenger_name', 'passenger_phone', 'passenger_email', 'pickup_address', 'dropoff_address', 'vehicle_type', 'passenger_count', 'luggage_count', 'child_seats', 'notes', 'flight_number'] as $key) {
            if (array_key_exists($key, $in) && $in[$key] !== null && $in[$key] !== '') {
                $merged[$key] = $in[$key];
            }
        }
        $merged['pickup_datetime'] = $in['pickup_datetime'] ?? null;

        // Reuse the source places (exact coordinates) unless the dispatcher changed that address.
        $pickupChanged  = !empty($in['pickup_address']) && trim((string) $in['pickup_address']) !== (string) $copied['pickup_address'];
        $dropoffChanged = !empty($in['dropoff_address']) && trim((string) $in['dropoff_address']) !== (string) $copied['dropoff_address'];

        $copyWarnings = [];
        if ($flight = $src['flight']) {
            if (empty($in['flight_number'])) {
                $copyWarnings[] = "The source trip had flight {$flight}; flight numbers are not copied.";
            }
        }

        $driver = null;
        if (!empty($in['driver'])) {
            if ($denied = $this->denied('assign_driver')) {
                return $denied;
            }
            $match = $this->matchDriver((string) $in['driver']);
            if (isset($match['error'])) {
                return ['ok' => false, 'errors' => [$match['error']], 'candidates' => $match['candidates'] ?? []];
            }
            $driver = $match['driver'];
        }

        $extraMeta = $src['extra_meta'];
        $waypoints = $src['waypoints'];

        return $this->prepareCreateOrder($merged, [
            'source'               => $source,
            'pickup_place_uuid'    => !$pickupChanged ? $pickupPlace?->uuid : null,
            'dropoff_place_uuid'   => !$dropoffChanged ? $dropoffPlace?->uuid : null,
            'waypoint_place_uuids' => $waypoints->pluck('uuid')->filter()->values()->all(),
            'waypoint_labels'      => $waypoints->map(fn ($p) => $this->placeLabel($p))->filter()->values()->all(),
            'extra_meta'           => $extraMeta,
            'driver'               => $driver,
            'warnings'             => $copyWarnings,
            'kind'                 => $kind === 'ride' ? 'ride' : 'trip',
        ]);
    }

    public function prepareAssignDriver(array $in): array
    {
        if ($denied = $this->denied('assign_driver')) {
            return $denied;
        }

        $order = $this->findOrder((string) ($in['order_id'] ?? ''));
        if (!$order) {
            return ['ok' => false, 'errors' => ['Order not found for this company.']];
        }
        if ($this->isTerminal($order)) {
            return ['ok' => false, 'errors' => ["Order {$order->public_id} is {$order->status}; drivers can't be assigned."]];
        }

        $match = $this->matchDriver((string) ($in['driver'] ?? ''));
        if (isset($match['error'])) {
            return ['ok' => false, 'errors' => [$match['error']], 'candidates' => $match['candidates'] ?? []];
        }
        /** @var Driver $driver */
        $driver = $match['driver'];

        if ($order->driver_assigned_uuid === $driver->uuid) {
            return ['ok' => false, 'errors' => ["{$driver->name} is already assigned to {$order->public_id}."]];
        }

        $warnings = [];
        if ($order->driver_assigned_uuid) {
            $current    = Driver::where('uuid', $order->driver_assigned_uuid)->with('user')->first();
            $warnings[] = 'Replaces the current driver ' . ($current?->name ?? 'on file') . '.';
        }
        if (!$driver->online) {
            $warnings[] = "{$driver->name} is currently offline.";
        }

        $when = $this->localTime($order->scheduled_at ?? $order->created_at);

        return $this->storePending('assign_driver', [
            'order_uuid'  => $order->uuid,
            'driver_uuid' => $driver->uuid,
        ], [
            'title'           => 'Assign driver',
            'summary'         => "Assign {$driver->name} to {$order->public_id}.",
            'order_public_id' => $order->public_id,
            'fields'          => [
                ['label' => 'Ride', 'value' => $order->public_id],
                ['label' => 'Pickup time', 'value' => $when?->format('D M j, g:i A') ?? '—'],
                ['label' => 'Pickup', 'value' => $this->placeLabel(data_get($order, 'payload.pickup')) ?? '—'],
                ['label' => 'Driver', 'value' => $driver->name . ($driver->online ? ' (online)' : ' (offline)')],
            ],
            'effects' => ['Notifies the driver of the assignment', 'Updates the Google Calendar event'],
            'date'    => $when?->toDateString(),
        ], $warnings);
    }

    public function prepareUpdateOrderStatus(array $in): array
    {
        $order = $this->findOrder((string) ($in['order_id'] ?? ''));
        if (!$order) {
            return ['ok' => false, 'errors' => ['Order not found for this company.']];
        }

        $code = self::STATUS_ALIASES[Str::snake(Str::lower(trim((string) ($in['status'] ?? ''))))] ?? null;
        if (!$code) {
            return ['ok' => false, 'errors' => ['Unknown status. Use one of: dispatched, en_route, on_location, pob, completed, canceled.']];
        }

        if ($denied = $this->denied($this->statusPermissionKey($code))) {
            return $denied;
        }

        if ($problem = $this->transitionProblem($order, $code)) {
            return ['ok' => false, 'errors' => [$problem]];
        }

        $warnings = [];
        if ($code === 'canceled') {
            $warnings[] = 'Canceling cannot be undone from the assistant.';
        }
        if ($code === 'completed') {
            $warnings[] = 'Marks the trip finished and frees the driver.';
        }

        $when  = $this->localTime($order->scheduled_at ?? $order->created_at);
        $label = $this->activityLabel($order, $code);

        return $this->storePending('update_order_status', [
            'order_uuid' => $order->uuid,
            'status'     => $code,
            'from'       => $order->status,
        ], [
            'title'           => 'Change ride status',
            'summary'         => "Move {$order->public_id} from {$order->status} to {$label}.",
            'order_public_id' => $order->public_id,
            'fields'          => [
                ['label' => 'Ride', 'value' => $order->public_id],
                ['label' => 'Pickup time', 'value' => $when?->format('D M j, g:i A') ?? '—'],
                ['label' => 'Driver', 'value' => data_get($order, 'driverAssigned.name') ?? 'Unassigned'],
                ['label' => 'Status', 'value' => "{$order->status} → {$label}"],
            ],
            'effects' => ['Records a tracking activity and fires order status events', 'Updates the Google Calendar event'],
            'date'    => $when?->toDateString(),
        ], $warnings);
    }

    /**
     * PREPARE turning an existing ride into a repeating Ride Series (one card for the whole batch).
     */
    public function prepareMakeSeries(array $in): array
    {
        if ($denied = $this->denied('create_order')) {
            return $denied;
        }
        $series = $this->seriesService();
        $source = $series->findOrder((string) ($in['order_id'] ?? ''));
        if (!$source) {
            return ['ok' => false, 'errors' => ['Ride not found for this company. Use search_orders_by_customer to find it.']];
        }

        $frequency = Str::lower(trim((string) ($in['frequency'] ?? 'weekly'))) ?: 'weekly';
        $frequency = ['every_2_weeks' => 'biweekly', 'every 2 weeks' => 'biweekly', 'fortnightly' => 'biweekly', 'bi-weekly' => 'biweekly'][$frequency] ?? $frequency;
        $duration  = Str::lower(trim((string) ($in['duration'] ?? '')));
        $until     = $in['until_date'] ?? null;
        if ($duration === '' && $until) {
            $duration = 'until_date';
        }

        $plan = $series->plan($source, $frequency, $duration, $until);
        if (!$plan['ok']) {
            return ['ok' => false, 'errors' => $plan['errors'], 'hint' => 'frequency: weekly|biweekly|daily|monthly; duration: 1m|2m|3m|6m|12m or until_date with until_date=YYYY-MM-DD.'];
        }

        $passenger = data_get($source->meta, 'passenger_name') ?: data_get($source, 'customer.name') ?: '—';
        $fields    = [
            ['label' => 'Ride', 'value' => $source->public_id],
            ['label' => 'Passenger', 'value' => $passenger],
            ['label' => 'Repeat', 'value' => RideSeriesService::FREQUENCIES[$frequency]],
            ['label' => 'New rides', 'value' => $plan['count']],
            ['label' => 'Dates', 'value' => $plan['dates'][0]->format('D M j, Y') . ' → ' . end($plan['dates'])->format('D M j, Y')],
            ['label' => 'Pickup time', 'value' => $plan['dates'][0]->format('g:i A T')],
        ];

        return $this->storePending('make_series', [
            'order_uuid' => $source->uuid,
            'frequency'  => $frequency,
            'duration'   => $duration,
            'until_date' => $until,
            'count'      => $plan['count'],
        ], [
            'title'   => 'Make Ride Series',
            'summary' => $plan['preview'] . " (copies of {$source->public_id}).",
            'fields'  => $fields,
            'effects' => [
                "Creates {$plan['count']} rides copied from {$source->public_id} (driver unassigned, flight numbers not copied)",
                'Sends ONE summary SMS to the dispatch team (no per-ride SMS)',
            ],
            'date'    => $plan['first'],
        ], []);
    }

    /**
     * PREPARE canceling the rest of a ride's series (future, still-open rides only).
     */
    public function prepareCancelSeries(array $in): array
    {
        if ($denied = $this->denied('status:canceled')) {
            return $denied;
        }
        $series = $this->seriesService();
        $order  = $series->findOrder((string) ($in['order_id'] ?? ''));
        if (!$order) {
            return ['ok' => false, 'errors' => ['Ride not found for this company. Use search_orders_by_customer to find it.']];
        }
        $info = $series->info($order);
        if (!$info['in_series']) {
            return ['ok' => false, 'errors' => ["{$order->public_id} is not part of a ride series."]];
        }
        if ($info['future_count'] === 0) {
            return ['ok' => false, 'errors' => ['This series has no future rides left to cancel.']];
        }

        $passenger = data_get($order->meta, 'passenger_name') ?: data_get($order, 'customer.name') ?: '—';
        $n         = $info['future_count'];

        return $this->storePending('cancel_series', ['order_uuid' => $order->uuid, 'count' => $n], [
            'title'   => 'Cancel Ride Series',
            'summary' => "Cancel {$n} future " . Str::plural('ride', $n) . " in {$passenger}'s " . Str::lower((string) $info['frequency_label']) . ' series. Past and completed rides are kept.',
            'fields'  => [
                ['label' => 'Passenger', 'value' => $passenger],
                ['label' => 'Series', 'value' => "{$info['frequency_label']}, {$info['total']} rides"],
                ['label' => 'Future rides to cancel', 'value' => $n],
                ['label' => 'Completed (kept)', 'value' => $info['completed_count']],
            ],
            'effects' => ['Cancels each future ride (status → canceled)', 'Sends ONE summary SMS to the dispatch team'],
            'date'    => null,
        ], []);
    }

    protected function seriesService(): RideSeriesService
    {
        return new RideSeriesService($this->companyUuid, $this->userUuid, $this->timezone);
    }

    // ================================================================ execute

    /**
     * Discard a pending action (Cancel button). Only its creator can discard it.
     */
    public function discard(string $id): bool
    {
        $pending = $this->loadOwned($id);
        if ($pending) {
            Cache::forget(self::CACHE_PREFIX . $id);
        }

        return (bool) $pending;
    }

    /**
     * Run an approved pending action. Single use: the action is consumed
     * before any write so a double-tap can't execute it twice.
     *
     * @return array{message:string, order_public_id:?string, date:?string}
     */
    public function execute(string $id): array
    {
        $lock = Cache::lock(self::CACHE_PREFIX . 'lock:' . $id, 30);
        if (!$lock->get()) {
            throw new AssistantException('This action is already being executed.', 409);
        }

        try {
            $pending = $this->loadOwned($id);
            if (!$pending) {
                throw new AssistantException('This confirmation has expired or was already used. Ask the assistant to prepare it again.', 410);
            }
            Cache::forget(self::CACHE_PREFIX . $id);

            $result = match ($pending['type']) {
                'create_order'        => $this->executeCreateOrder($pending['params']),
                'assign_driver'       => $this->executeAssignDriver($pending['params']),
                'update_order_status' => $this->executeUpdateStatus($pending['params']),
                'make_series'         => $this->executeMakeSeries($pending['params']),
                'cancel_series'       => $this->executeCancelSeries($pending['params']),
                default               => throw new AssistantException('Unknown action type.', 422),
            };

            Log::info('[ai-dispatch] action executed', [
                'action' => $pending['type'],
                'id'     => $id,
                'user'   => $this->userUuid,
                'order'  => $result['order_public_id'] ?? null,
            ]);

            return $result;
        } finally {
            $lock->release();
        }
    }

    protected function executeCreateOrder(array $p): array
    {
        if ($denied = $this->denied('create_order')) {
            throw new AssistantException($denied['errors'][0], 403);
        }

        $orderConfig = OrderConfig::resolveFromIdentifier(['transport']);
        if (!$orderConfig) {
            throw new AssistantException('No transport order type is configured for this company.', 422);
        }

        // Copies may also assign a driver: check that permission before writing anything.
        $driver = null;
        if (!empty($p['driver_uuid'])) {
            if ($denied = $this->denied('assign_driver')) {
                throw new AssistantException($denied['errors'][0], 403);
            }
            $driver = Driver::where(['uuid' => $p['driver_uuid'], 'company_uuid' => $this->companyUuid])->with('user')->first();
            if (!$driver) {
                throw new AssistantException('That driver is no longer available. Ask the assistant to prepare the copy again.', 409);
            }
        }

        $order = $this->createRide($p, $orderConfig);

        $message = "Created ride {$order->public_id}" . (!empty($p['source_order_public_id']) ? " (copy of {$p['source_order_public_id']})" : '') . '.';
        if ($driver) {
            try {
                if ($driver->vehicle_uuid && !$order->vehicle_assigned_uuid) {
                    $order->vehicle_assigned_uuid = $driver->vehicle_uuid;
                }
                $order->assignDriver($driver); // same as executeAssignDriver
                $message .= " Assigned {$driver->name}.";
            } catch (\Throwable $e) {
                Log::warning('[ai-dispatch] driver assignment after copy failed', ['order' => $order->public_id, 'error' => $e->getMessage()]);
                $message .= " The ride was created, but assigning {$driver->name} failed; assign the driver manually.";
            }
        }

        return [
            'message'         => $message,
            'order_public_id' => $order->public_id,
            'date'            => $this->localTime($order->scheduled_at)?->toDateString(),
        ];
    }

    /**
     * Create one ride from validated params: places (cloned from the source when given), payload,
     * stops, customer and meta, then Order::create (fires OrderObserver::created). Used by
     * executeCreateOrder() and RideSeriesService. Optional $p keys: extra_meta, created_via.
     */
    public function createRide(array $p, ?OrderConfig $orderConfig = null): Order
    {
        $orderConfig ??= OrderConfig::resolveFromIdentifier(['transport']);
        if (!$orderConfig) {
            throw new AssistantException('No transport order type is configured for this company.', 422);
        }

        // Octane reuses workers: without this, the last website booking handled by this worker would
        // overwrite this ride's passenger, phone and vehicle when the notes are formatted.
        WebBookingNoteFormatter::setRequestData(null);

        $order = DB::transaction(function () use ($p, $orderConfig) {
            $pickup  = !empty($p['pickup_place_uuid']) ? $this->clonePlace($p['pickup_place_uuid']) : $this->resolvePlace($p['pickup_address'], 'pickup', $p['passenger_name']);
            $dropoff = !empty($p['dropoff_place_uuid']) ? $this->clonePlace($p['dropoff_place_uuid']) : $this->resolvePlace($p['dropoff_address'], 'dropoff', $p['passenger_name']);

            // Same payload steps as FleetOps Api\v1\OrderController::create.
            $payload = new Payload();
            $payload->setPickup($pickup, [
                'callback' => function ($pickup, $payload) {
                    $payload->setCurrentWaypoint($pickup);
                },
            ]);
            $payload->setDropoff($dropoff);
            $payload->save();

            // Intermediate stops (copied trips): same call FleetOps' OrderController::create makes after saving the payload.
            if (!empty($p['waypoint_place_uuids'])) {
                $payload->setWaypoints(array_map(fn ($uuid) => ['place_uuid' => $this->clonePlace($uuid)->uuid], $p['waypoint_place_uuids']));
            }

            $customer = $p['customer_uuid'] ? Contact::where(['uuid' => $p['customer_uuid'], 'company_uuid' => $this->companyUuid])->first() : null;
            if (!$customer) {
                $customer = $this->createCustomer($p);
            }

            // Same alias keys the web-booking form writes, so the console (vehicleChoice/pax/seats)
            // and WebBookingNoteFormatter read them without fallbacks.
            $meta = array_filter(array_merge($p['extra_meta'] ?? [], [
                'passenger_name'    => $p['passenger_name'],
                'passenger_phone'   => $p['passenger_phone'] ?? $p['passenger_phone_label'] ?? null,
                'passenger_email'   => $p['passenger_email'],
                'passenger_count'   => $p['passenger_count'],
                'passengers'        => $p['passenger_count'],
                'pax'               => $p['passenger_count'],
                'luggage_count'     => $p['luggage_count'],
                'child_seats'       => $p['child_seats'] ?? null,
                'seats'             => $p['child_seats'] ?? null,
                'vehicle_selection' => $p['vehicle_type'],
                'vehicle_type'      => $p['vehicle_type'],
                'vehicle'           => $p['vehicle_type'],
                'flight_number'     => $p['flight_number'],
                'notes'             => $p['notes'],
                'copied_from'       => $p['source_order_public_id'] ?? null,
                'created_via'       => $p['created_via'] ?? 'ai_dispatch_assistant',
            ]), fn ($v) => $v !== null && $v !== '');

            $input = [
                'company_uuid'          => $this->companyUuid,
                'order_config_uuid'     => $orderConfig->uuid,
                'type'                  => $orderConfig->key,
                'payload_uuid'          => $payload->uuid,
                'scheduled_at'          => $p['pickup_at_utc'],
                'status'                => 'created',
                'notes'                 => $p['notes'],
                'meta'                  => $meta,
                'orchestrator_priority' => 50,
            ];
            if ($customer) {
                $input['customer_uuid'] = $customer->uuid;
                $input['customer_type'] = \Fleetbase\FleetOps\Support\Utils::getModelClassName($customer);
            }

            // Order::create fires OrderObserver::created (notes, calendar, SMS).
            return Order::create($input);
        });

        dispatch(function () use ($order): void {
            $order->setPreliminaryDistanceAndTime();
            event(new OrderReady($order));
        })->afterCommit();

        return $order;
    }

    protected function executeMakeSeries(array $p): array
    {
        if ($denied = $this->denied('create_order')) {
            throw new AssistantException($denied['errors'][0], 403);
        }
        $source = $this->orderByUuid($p['order_uuid']);
        $result = $this->seriesService()->makeSeries($source, $p['frequency'], $p['duration'], $p['until_date'] ?? null);
        if (empty($result['ok'])) {
            throw new AssistantException($result['errors'][0] ?? 'Could not create the series.', 422);
        }

        return ['message' => $result['message'], 'order_public_id' => $result['order_public_ids'][0] ?? null, 'date' => $result['date']];
    }

    protected function executeCancelSeries(array $p): array
    {
        if ($denied = $this->denied('status:canceled')) {
            throw new AssistantException($denied['errors'][0], 403);
        }
        $order  = $this->orderByUuid($p['order_uuid']);
        $result = $this->seriesService()->cancelSeries($order);
        if (($result['status'] ?? '') === 'invalid') {
            throw new AssistantException($result['errors'][0] ?? 'Could not cancel the series.', 422);
        }

        return ['message' => $result['message'], 'order_public_id' => null, 'date' => null];
    }

    protected function executeAssignDriver(array $p): array
    {
        if ($denied = $this->denied('assign_driver')) {
            throw new AssistantException($denied['errors'][0], 403);
        }

        $order  = $this->orderByUuid($p['order_uuid']);
        $driver = Driver::where(['uuid' => $p['driver_uuid'], 'company_uuid' => $this->companyUuid])->with('user')->first();
        if (!$driver) {
            throw new AssistantException('That driver is no longer available.', 409);
        }
        if ($this->isTerminal($order)) {
            throw new AssistantException("Order {$order->public_id} is now {$order->status}; assignment skipped.", 409);
        }

        // Same as the API: carry the driver's vehicle when the order has none.
        if ($driver->vehicle_uuid && !$order->vehicle_assigned_uuid) {
            $order->vehicle_assigned_uuid = $driver->vehicle_uuid;
        }
        $order->assignDriver($driver); // saves (observer) and fires OrderDriverAssigned

        return [
            'message'         => "Assigned {$driver->name} to {$order->public_id}.",
            'order_public_id' => $order->public_id,
            'date'            => $this->localTime($order->scheduled_at ?? $order->created_at)?->toDateString(),
        ];
    }

    protected function executeUpdateStatus(array $p): array
    {
        $code = $p['status'];
        if ($denied = $this->denied($this->statusPermissionKey($code))) {
            throw new AssistantException($denied['errors'][0], 403);
        }

        $order = $this->orderByUuid($p['order_uuid']);
        $order->ensureOrderConfig();
        if ($order->status !== $p['from']) {
            throw new AssistantException("{$order->public_id} changed to {$order->status} since this was prepared. Ask again.", 409);
        }
        if ($problem = $this->transitionProblem($order, $code)) {
            throw new AssistantException($problem, 409);
        }

        // Mirrors FleetOps Internal\v1\OrderController cancel / dispatchOrder / updateActivity.
        if ($code === 'canceled') {
            $order->cancel();
        } elseif ($code === 'dispatched') {
            $order->dispatchWithActivity();
        } else {
            $order->loadMissing(['driverAssigned', 'payload.entities']);
            $activity = $order->config()->getActivityByCode($code);
            $location = $order->getLastLocation();
            $order->setStatus($activity->code);
            $order->insertActivity($activity, $location);

            if ($order->payload && !$order->payload->isMultipleDropOrder) {
                foreach ($order->payload->entities as $entity) {
                    $entity->insertActivity($activity, $location);
                }
            }
            if ($activity->completesOrder() && $order->driverAssigned) {
                $order->driverAssigned->unassignCurrentOrder();
                $order->complete();
            }
            $activity->fireEvents($order);
        }

        $order->refresh();

        return [
            'message'         => "{$order->public_id} is now {$order->status}.",
            'order_public_id' => $order->public_id,
            'date'            => $this->localTime($order->scheduled_at ?? $order->created_at)?->toDateString(),
        ];
    }

    // ================================================================ helpers

    protected function storePending(string $type, array $params, array $card, array $warnings): array
    {
        $id      = (string) Str::uuid();
        $expires = now()->addMinutes(self::TTL_MINUTES);

        Cache::put(self::CACHE_PREFIX . $id, [
            'id'           => $id,
            'type'         => $type,
            'company_uuid' => $this->companyUuid,
            'user_uuid'    => $this->userUuid,
            'params'       => $params,
        ], $expires);

        $action = array_merge($card, [
            'id'         => $id,
            'type'       => $type,
            'warnings'   => $warnings,
            'expires_at' => $expires->toIso8601String(),
        ]);

        return [
            'ok'             => true,
            'pending_action' => $action,
            'next_step'      => 'Nothing has been saved. Summarize this for the dispatcher and tell them to tap "Approve & Execute" on the card (or Cancel). Do not say it is done.',
        ];
    }

    protected function loadOwned(string $id): ?array
    {
        if (!Str::isUuid($id)) {
            return null;
        }
        $pending = Cache::get(self::CACHE_PREFIX . $id);
        if (!is_array($pending) || $pending['company_uuid'] !== $this->companyUuid || $pending['user_uuid'] !== $this->userUuid) {
            return null;
        }

        return $pending;
    }

    protected function denied(string $key): ?array
    {
        $ability = self::PERMISSIONS[$key] ?? self::PERMISSIONS['status:*'];
        $user    = User::where('uuid', $this->userUuid)->first();
        if (!$user) {
            return ['ok' => false, 'errors' => ['User not found.']];
        }
        if ($user->isAdmin()) {
            return null;
        }
        $required = Permission::findByNames(["fleet-ops {$ability}", 'fleet-ops * order', 'fleet-ops *']);
        if ($required->isNotEmpty() && $user->doesntHavePermissions($required)) {
            return ['ok' => false, 'errors' => ["You don't have the \"{$ability}\" permission."]];
        }

        return null;
    }

    protected function statusPermissionKey(string $code): string
    {
        return in_array($code, ['dispatched', 'canceled'], true) ? "status:{$code}" : 'status:*';
    }

    /** Returns null when the transition is allowed by the order's flow, else a reason. */
    protected function transitionProblem(Order $order, string $code): ?string
    {
        if ($this->isTerminal($order)) {
            return "{$order->public_id} is already {$order->status}.";
        }
        if ($order->status === $code) {
            return "{$order->public_id} is already {$code}.";
        }

        $config = $order->config(); // read-only; execute() normalizes via ensureOrderConfig()
        if (!$config) {
            return 'This order has no order type configured, so its status cannot be changed here.';
        }
        if (!$config->getActivityByCode($code)) {
            return "Status \"{$code}\" is not part of this order type's workflow.";
        }

        if ($code === 'dispatched' && !$order->driver_assigned_uuid && !$order->adhoc) {
            return 'Assign a driver before dispatching.';
        }

        $current = $config->getActivityByCode((string) $order->status);
        $next    = $current ? (array) $current->get('activities', []) : null;
        if (is_array($next) && $next && !in_array($code, $next, true)) {
            return "Can't move from {$order->status} to {$code}. Allowed next: " . implode(', ', $next) . '.';
        }

        return null;
    }

    protected function activityLabel(Order $order, string $code): string
    {
        return (string) (optional($order->config()?->getActivityByCode($code))->get('name') ?? $code);
    }

    protected function isTerminal(Order $order): bool
    {
        return in_array($order->status, DispatchTools::TERMINAL_STATUSES, true);
    }

    protected function findOrder(string $id): ?Order
    {
        $id = trim($id);
        if ($id === '' || Str::length($id) > 191) {
            return null;
        }

        return Order::where('company_uuid', $this->companyUuid)
            ->where(function ($q) use ($id) {
                $q->where('public_id', $id)->orWhere('internal_id', $id);
                if (!Str::startsWith($id, 'order_')) {
                    $q->orWhere('public_id', 'order_' . $id);
                }
            })
            ->with(['payload.pickup', 'driverAssigned'])
            ->first();
    }

    protected function orderByUuid(string $uuid): Order
    {
        $order = Order::where(['uuid' => $uuid, 'company_uuid' => $this->companyUuid])->first();
        if (!$order) {
            throw new AssistantException('That order no longer exists.', 404);
        }

        return $order;
    }

    /**
     * Match a driver by public id or (partial, case-insensitive) name. Requires a single match.
     */
    protected function matchDriver(string $query): array
    {
        $query = trim($query);
        if ($query === '') {
            return ['error' => 'A driver name is required.'];
        }

        $drivers = Driver::where('company_uuid', $this->companyUuid)->with('user')->get()
            ->filter(fn (Driver $d) => $d->user && !in_array(Str::lower((string) $d->status), ['inactive', 'disabled', 'suspended'], true));

        if (Str::startsWith($query, 'driver_')) {
            $d = $drivers->firstWhere('public_id', $query);

            return $d ? ['driver' => $d] : ['error' => "No active driver {$query}."];
        }

        $needle = Str::lower($query);
        $exact  = $drivers->filter(fn (Driver $d) => Str::lower((string) $d->name) === $needle);
        $found  = $exact->isNotEmpty() ? $exact : $drivers->filter(fn (Driver $d) => Str::contains(Str::lower((string) $d->name), $needle));

        if ($found->count() === 1) {
            return ['driver' => $found->first()];
        }
        if ($found->isEmpty()) {
            return ['error' => "No active driver matches \"{$query}\".", 'candidates' => $drivers->map(fn ($d) => $d->name)->values()->all()];
        }

        return ['error' => "\"{$query}\" matches more than one driver. Ask which one.", 'candidates' => $found->map(fn ($d) => "{$d->name} ({$d->public_id})")->values()->all()];
    }

    protected function findCustomer(?string $phone, string $email): ?Contact
    {
        if (!$phone && $email === '') {
            return null;
        }

        return Contact::where('company_uuid', $this->companyUuid)
            ->where('type', 'customer')
            ->where(function ($q) use ($phone, $email) {
                if ($email !== '') {
                    $q->orWhere('email', $email);
                }
                if ($phone) {
                    $q->orWhere('phone', $phone);
                }
            })
            ->first();
    }

    protected function createCustomer(array $p): ?Contact
    {
        try {
            return Contact::create([
                'company_uuid' => $this->companyUuid,
                'type'         => 'customer',
                'name'         => $p['passenger_name'],
                'phone'        => $p['passenger_phone'],
                'email'        => $p['passenger_email'],
            ]);
        } catch (\Throwable $e) {
            // Never block the booking on customer creation; passenger details are also in meta.
            Log::warning('[ai-dispatch] customer create failed; continuing without customer', ['error' => $e->getMessage()]);

            return null;
        }
    }

    /**
     * Fresh copy of one of this company's places, so the new order never shares (and later edits) the source's rows.
     */
    protected function clonePlace(string $uuid): Place
    {
        $source = Place::where(['uuid' => $uuid, 'company_uuid' => $this->companyUuid])->first();
        if (!$source) {
            throw new AssistantException('A place on the source trip no longer exists. Ask the assistant to prepare the copy again.', 409);
        }
        $place = $source->replicate(['id', 'uuid', 'public_id', '_key', 'created_at', 'updated_at', 'deleted_at']);
        $place->save();

        return $place;
    }

    /**
     * Another live trip for the same passenger within an hour of $at (name + phone), if any.
     */
    protected function nearbyTripFor(string $name, ?string $phone, Carbon $at): ?Order
    {
        if ($name === '') {
            return null;
        }
        $digits = $phone ? substr(preg_replace('/\D+/', '', $phone), -10) : '';

        return Order::where('company_uuid', $this->companyUuid)
            ->whereNotIn('status', DispatchTools::TERMINAL_STATUSES)
            ->whereBetween('scheduled_at', [$at->copy()->subHour()->utc(), $at->copy()->addHour()->utc()])
            ->where(function ($q) use ($name, $digits) {
                $q->whereRaw("LOWER(JSON_UNQUOTE(JSON_EXTRACT(meta, '$.passenger_name'))) = ?", [Str::lower($name)]);
                if (strlen($digits) >= 7) {
                    $q->orWhereRaw("REGEXP_REPLACE(JSON_UNQUOTE(JSON_EXTRACT(meta, '$.passenger_phone')), '[^0-9]', '') LIKE ?", ['%' . $digits]);
                }
            })
            ->orderBy('scheduled_at')
            ->first();
    }

    protected function resolvePlace(string $address, string $type, string $passengerName): Place
    {
        $place = BookingPlaceResolver::resolve(['address' => $address], $type, $passengerName);
        if (!$place) {
            throw new AssistantException("Could not use the {$type} address \"{$address}\".", 422);
        }

        return $place;
    }

    /**
     * @return array{found:bool,status:string,label:?string}
     */
    protected function checkAddress(string $address): array
    {
        if ($code = BookingPlaceResolver::detectAirport($address)) {
            return ['found' => true, 'status' => 'AIRPORT', 'label' => BookingPlaceResolver::AIRPORTS[$code]['name'] ?? $address];
        }
        [$point, $status] = BookingPlaceResolver::geocode($address);

        return ['found' => (bool) $point, 'status' => $status, 'label' => $address];
    }

    protected function normalizePhone($phone): ?string
    {
        if (!is_string($phone) || trim($phone) === '') {
            return null;
        }

        return app(OrderObserver::class)->sanitizePhoneNumber($phone);
    }

    protected function placeLabel($place): ?string
    {
        if (!$place) {
            return null;
        }

        return trim((string) ($place->name && !preg_match('/location$/i', $place->name) ? $place->name . ', ' : '') . ($place->street1 ?? '') . ($place->city ? ', ' . $place->city : '')) ?: null;
    }

    protected function localTime($value): ?Carbon
    {
        return $value ? Carbon::parse($value)->setTimezone($this->timezone) : null;
    }

    protected function clean($value, int $max): string
    {
        return Str::limit(trim(preg_replace('/\s+/u', ' ', strip_tags((string) $value))), $max, '');
    }

    protected function intOrNull($value): ?int
    {
        return is_numeric($value) ? (int) $value : null;
    }
}
