<?php

namespace App\Services\AiDispatch;

use App\Services\Booking\BookingRequirements;
use Carbon\Carbon;
use App\Services\BookingPlaceResolver;
use App\Services\Drivers\DriverOnboarding;
use App\Services\RideSeries\RideSeriesService;
use Fleetbase\FleetOps\Models\Contact;
use Fleetbase\FleetOps\Models\Driver;
use Fleetbase\FleetOps\Models\Order;
use Fleetbase\FleetOps\Models\Place;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;


/**
 * Read-only dispatch tools exposed to the AI assistant.
 *
 * Every query is built with Eloquent and hard-scoped to the company resolved
 * from the authenticated session. Nothing here writes to the database and no
 * model-supplied text is ever interpolated into SQL.
 */
class DispatchTools
{
    /** Statuses that mean the trip is over and no longer needs dispatch attention. */
    public const TERMINAL_STATUSES = ['completed', 'canceled', 'cancelled', 'expired', 'failed'];

    /** Statuses that mean the vehicle is actively working the trip. */
    public const IN_PROGRESS_STATUSES = ['started', 'enroute_pickup', 'enroute', 'arrived', 'on_location', 'pob', 'passenger_on_board', 'in_progress', 'driver_enroute'];

    /** Statuses that mean the trip has not started yet. */
    public const UPCOMING_STATUSES = ['created', 'pending', 'dispatched', 'assigned', 'scheduled'];

    /** Hard cap on rows returned from a single tool call (keeps prompts small). */
    protected const MAX_ROWS = 50;

    protected string $companyUuid;
    protected string $timezone;

    /** @var array<string, array> referenced order cards keyed by public_id */
    protected array $referenced = [];

    /** @var array<int, array> pending (unconfirmed) write actions prepared this turn */
    protected array $pending = [];

    protected ?DispatchActions $actions = null;

    public function __construct(string $companyUuid, ?string $timezone = null, ?string $userUuid = null)
    {
        $this->companyUuid = $companyUuid;
        $this->timezone    = $timezone && in_array($timezone, timezone_identifiers_list(), true) ? $timezone : 'UTC';
        if ($userUuid) {
            $this->actions = new DispatchActions($companyUuid, $userUuid, $this->timezone);
        }
    }

    /**
     * Pending action cards prepared during this request (shown with Approve / Cancel).
     */
    public function pendingActions(): array
    {
        return $this->pending;
    }

    public function timezone(): string
    {
        return $this->timezone;
    }

    /**
     * Provider-neutral tool definitions (JSON Schema).
     */
    public function definitions(): array
    {
        $date = [
            'type'        => 'string',
            'description' => 'Calendar date in the company timezone as YYYY-MM-DD, or the words "today", "tomorrow" or "yesterday". Defaults to today.',
        ];

        // Shared by prepare_duplicate_ride and prepare_copy_trip.
        $copyParams = [
            'type'       => 'object',
            'properties' => [
                'source_order_id' => ['type' => 'string', 'description' => 'public_id of the ride (order) to copy (e.g. order_hfL5KWnBuA).'],
                'pickup_date'     => ['type' => 'string', 'description' => 'New pickup date, YYYY-MM-DD.'],
                'pickup_time'     => ['type' => 'string', 'description' => 'New pickup time in company local time, e.g. "13:30". For "same time", reuse the source pickup time of day.'],
                'driver'          => ['type' => 'string', 'description' => 'Only if the dispatcher asked for a driver: name or driver public_id.'],
                'passenger_name'  => ['type' => 'string'],
                'passenger_phone' => ['type' => 'string'],
                'passenger_email' => ['type' => 'string'],
                'pickup_address'  => ['type' => 'string', 'description' => 'Only to change the pickup.'],
                'dropoff_address' => ['type' => 'string', 'description' => 'Only to change the drop-off.'],
                'vehicle_type'    => ['type' => 'string', 'enum' => array_keys(BookingRequirements::VEHICLES), 'description' => 'Executive Sedan (up to 4 passengers) or Luxury SUV (up to 6). Pass it only when the dispatcher chose it; needed when the source ride has another or no vehicle.'],
                'passenger_count' => ['type' => 'integer'],
                'luggage_count'   => ['type' => 'integer'],
                'child_seats'     => ['type' => 'integer'],
                'flight_number'   => ['type' => 'string', 'description' => 'Flight numbers are not copied; pass one only if the dispatcher gives it.'],
                'notes'           => ['type' => 'string', 'description' => 'Replaces the copied dispatch notes.'],
            ],
            'required'   => ['source_order_id', 'pickup_date', 'pickup_time'],
        ];

        $definitions = [
            [
                'name'        => 'get_unassigned_orders',
                'description' => 'List orders scheduled on a date that have no driver assigned yet (excluding completed/canceled), ordered by scheduled pickup time. Returns public_id, pickup time, pickup/dropoff addresses, passenger and luggage counts, and status.',
                'parameters'  => [
                    'type'       => 'object',
                    'properties' => ['date' => $date],
                    'required'   => [],
                ],
            ],
            [
                'name'        => 'get_orders_by_status_or_date',
                'description' => 'List orders scheduled on a date, filtered by a status group. Use "active" for everything not finished, "in_progress" for trips currently underway, "upcoming" for trips not yet started, "completed", "canceled", "all", or an exact Fleetbase status code such as "pob" or "enroute_pickup".',
                'parameters'  => [
                    'type'       => 'object',
                    'properties' => [
                        'date'   => $date,
                        'status' => [
                            'type'        => 'string',
                            'description' => 'Status group (active, in_progress, upcoming, completed, canceled, all) or an exact status code. Defaults to active.',
                        ],
                    ],
                    'required'   => [],
                ],
            ],
            [
                'name'        => 'lookup_order',
                'description' => 'Get full details for one order by its confirmation number / public_id (e.g. order_hfL5KWnBuA) or internal id.',
                'parameters'  => [
                    'type'       => 'object',
                    'properties' => [
                        'public_id' => [
                            'type'        => 'string',
                            'description' => 'The order public_id, confirmation number, or internal id.',
                        ],
                    ],
                    'required'   => ['public_id'],
                ],
            ],
            [
                'name'        => 'search_orders_by_customer',
                'description' => 'Find a customer\'s rides (Fleetbase orders, past and upcoming) by passenger name, phone or email, newest first. Matches the passenger on the order and the linked customer record (case-insensitive, partial names allowed). Returns each trip\'s public_id, pickup time, status, passenger name/phone/email, pickup, drop-off and stops, vehicle choice, pax, child seats, luggage, driver and dispatch notes. Use it whenever the dispatcher asks to look up, find, check, duplicate or copy a customer\'s rides or trips.',
                'parameters'  => [
                    'type'       => 'object',
                    'properties' => [
                        'customer_query' => ['type' => 'string', 'description' => 'Passenger name (full or partial, e.g. "Jordan Lee"), phone number or email.'],
                        'date_from'      => ['type' => 'string', 'description' => 'Optional earliest pickup date, YYYY-MM-DD (or today/tomorrow/yesterday), company timezone.'],
                        'date_to'        => ['type' => 'string', 'description' => 'Optional latest pickup date, YYYY-MM-DD (or today/tomorrow/yesterday), company timezone.'],
                        'status'         => ['type' => 'string', 'description' => 'Optional status group (all, active, in_progress, upcoming, completed, canceled) or exact status code. Defaults to all.'],
                        'limit'          => ['type' => 'integer', 'description' => 'Max trips to return (1-25). Defaults to 10.'],
                    ],
                    'required'   => ['customer_query'],
                ],
            ],
            [
                'name'        => 'search_customers',
                'description' => 'Find existing customers (contacts) by name, phone or email. Use before creating an order to reuse a known customer\'s details.',
                'parameters'  => [
                    'type'       => 'object',
                    'properties' => ['query' => ['type' => 'string', 'description' => 'Name, phone or email fragment (min 2 characters).']],
                    'required'   => ['query'],
                ],
            ],
            [
                'name'        => 'find_places',
                'description' => 'Look up saved places and known airports by name or address fragment (e.g. "JFK", "Newark", "Hilton"). Returns full addresses to use in an order.',
                'parameters'  => [
                    'type'       => 'object',
                    'properties' => ['query' => ['type' => 'string', 'description' => 'Place name, airport code or address fragment.']],
                    'required'   => ['query'],
                ],
            ],
            [
                'name'        => 'prepare_create_order',
                'description' => 'PREPARE (does not save) a new ride (Fleetbase order). Shows a "Create Ride" card. Validates the details and returns a confirmation card the dispatcher must approve. All 9 are required: ' . implode(', ', BookingRequirements::REQUIRED) . '. If any is missing or invalid, ask the dispatcher first; never guess, assume a default or send a placeholder such as "TBD".',
                'parameters'  => [
                    'type'       => 'object',
                    'properties' => BookingRequirements::schemaProperties('Company local time.'),
                    'required'   => BookingRequirements::REQUIRED,
                ],
            ],
            [
                'name'        => 'prepare_duplicate_ride',
                'description' => 'PREPARE (does not save) a duplicate of an existing ride (Fleetbase order) for a new pickup date/time, e.g. "duplicate Casey Rivers\'s last ride for a week from today". Passenger, phone, email, the trip (pickup, stops, drop-off), vehicle choice, pax, child seats, luggage, notes and any stored fare carry over. The driver is left unassigned unless "driver" is given. Shows a "Create Ride" card the dispatcher must approve. Find the source ride with search_orders_by_customer first. Any other field passed here overrides the copied value.',
                'parameters'  => $copyParams,
            ],
            [
                'name'        => 'prepare_copy_trip',
                'description' => 'PREPARE (does not save) a new ride that reuses the trip legs (pickup, stops, drop-off) of an existing ride, typically for a different passenger or with changed details. Everything else carries over unless overridden, as with prepare_duplicate_ride. Shows a "Copy Trip" card the dispatcher must approve. Use this when the dispatcher asks to copy/reuse a trip or route; use prepare_duplicate_ride to duplicate or rebook a whole ride.',
                'parameters'  => $copyParams,
            ],
            [
                'name'        => 'prepare_make_series',
                'description' => 'PREPARE (does not save) a Ride Series: repeat an existing ride (copied passenger, trip, vehicle, fare, notes and time of day; driver unassigned) on a schedule. Shows ONE "Make Ride Series" card with the exact count and date range for the dispatcher to approve. Example: "Make Casey Rivers\'s Sunday ride a weekly series for 6 months" → find the ride with search_orders_by_customer, then frequency=weekly, duration=6m. Max 120 rides, 12 months. The new rides need the same 9 details as any booking; if the ride lacks a usable phone, vehicle, passenger count or child seats, ask the dispatcher and pass them here.',
                'parameters'  => [
                    'type'       => 'object',
                    'properties' => [
                        'order_id'   => ['type' => 'string', 'description' => 'public_id of the ride to repeat (it becomes ride 1 of the series).'],
                        'frequency'  => ['type' => 'string', 'enum' => ['weekly', 'biweekly', 'daily', 'monthly'], 'description' => 'weekly (default), biweekly = every 2 weeks, daily, monthly.'],
                        'duration'   => ['type' => 'string', 'enum' => ['1m', '2m', '3m', '6m', '12m', 'until_date'], 'description' => 'How long the series runs from this ride: 1m..12m months, or until_date.'],
                        'until_date' => ['type' => 'string', 'description' => 'Only with duration=until_date: last date to include, YYYY-MM-DD (company timezone).'],
                    ] + array_intersect_key(BookingRequirements::schemaProperties(''), array_flip(RideSeriesService::SUPPLIED_DETAILS)),
                    'required'   => ['order_id', 'duration'],
                ],
            ],
            [
                'name'        => 'prepare_cancel_series',
                'description' => 'PREPARE (does not save) canceling the rest of a Ride Series: every future ride in the same series that is not completed or canceled. Past and completed rides are kept for billing. Shows ONE "Cancel Ride Series" card with the exact count. Pass any ride in the series (e.g. the passenger\'s next upcoming ride from search_orders_by_customer). To cancel a single date only, use prepare_update_order_status with status=canceled instead.',
                'parameters'  => [
                    'type'       => 'object',
                    'properties' => [
                        'order_id' => ['type' => 'string', 'description' => 'public_id of any ride in the series.'],
                    ],
                    'required'   => ['order_id'],
                ],
            ],
            [
                'name'        => 'prepare_assign_driver',
                'description' => 'PREPARE (does not save) assigning an active driver/chauffeur to an order. Returns a confirmation card the dispatcher must approve.',
                'parameters'  => [
                    'type'       => 'object',
                    'properties' => [
                        'order_id' => ['type' => 'string', 'description' => 'Order public_id / confirmation number.'],
                        'driver'   => ['type' => 'string', 'description' => 'Driver name (full or partial), driver public_id, or the driver\'s phone number.'],
                    ],
                    'required'   => ['order_id', 'driver'],
                ],
            ],
            [
                'name'        => 'prepare_update_order_status',
                'description' => 'PREPARE (does not save) a status change for an order. Returns a confirmation card the dispatcher must approve. Allowed moves follow the order workflow (created → dispatched → en_route → on_location → pob → completed; canceled from most states).',
                'parameters'  => [
                    'type'       => 'object',
                    'properties' => [
                        'order_id' => ['type' => 'string', 'description' => 'Order public_id / confirmation number.'],
                        'status'   => ['type' => 'string', 'description' => 'dispatched, en_route, on_location, pob, completed or canceled.'],
                    ],
                    'required'   => ['order_id', 'status'],
                ],
            ],
            [
                'name'        => 'prepare_create_driver',
                'description' => 'PREPARE (does not save) adding a new driver/chauffeur who signs in to the Navigator driver app with their mobile number and a 6-digit SMS code. Shows a "Create Driver" card with the name and the phone converted to E.164 for the dispatcher to approve. If a driver with that phone already exists, it returns them instead (no card). Nothing is texted; use prepare_send_navigator_magic_link afterwards to text the app setup link.',
                'parameters'  => [
                    'type'       => 'object',
                    'properties' => [
                        'name'  => ['type' => 'string', 'description' => "Driver's full name."],
                        'phone' => ['type' => 'string', 'description' => "Driver's mobile number, preferably E.164 (+12015550123); US numbers in other formats are converted."],
                        'email' => ['type' => 'string', 'description' => 'Optional email address.'],
                        'notes' => ['type' => 'string', 'description' => 'Optional internal notes about the driver.'],
                    ],
                    'required'   => ['name', 'phone'],
                ],
            ],
            [
                'name'        => 'prepare_send_navigator_magic_link',
                'description' => 'PREPARE (does not send) a text to an existing driver with the Navigator app store links and a one-tap link that connects the app to this company. Shows a "Text Navigator Setup Link" card with the driver, phone and platform; approving it sends a REAL SMS from +1 888-866-9741. The link expires 30 minutes after approval, and their login code then arrives from the same number. At most ' . DriverOnboarding::LINKS_PER_PHONE_PER_HOUR . ' per number per hour.',
                'parameters'  => [
                    'type'       => 'object',
                    'properties' => [
                        'phone'    => ['type' => 'string', 'description' => "The driver's mobile number in E.164 (+12015550123)."],
                        'platform' => ['type' => 'string', 'enum' => DriverOnboarding::PLATFORMS, 'description' => 'Which store link to include: ios, android, or auto (both, the default).'],
                    ],
                    'required'   => ['phone'],
                ],
            ],
            [
                'name'        => 'get_drivers_status',
                'description' => 'List the company\'s drivers with their phone, email, online/availability status, current job, and the orders assigned to each of them on a date.',
                'parameters'  => [
                    'type'       => 'object',
                    'properties' => ['date' => $date],
                    'required'   => [],
                ],
            ],
        ];

        // Without a console user (MCP) there is nobody to approve a card: offer the read-only tools only.
        return $this->actions
            ? $definitions
            : array_values(array_filter($definitions, fn ($d) => !Str::startsWith($d['name'], 'prepare_')));
    }

    /**
     * Execute a tool by name. Always returns a JSON-serialisable array; errors
     * are returned as ['error' => ...] so the model can recover.
     */
    public function execute(string $name, array $input): array
    {
        try {
            return match ($name) {
                'get_unassigned_orders'        => $this->getUnassignedOrders($input['date'] ?? null),
                'get_orders_by_status_or_date' => $this->getOrdersByStatusOrDate($input['date'] ?? null, $input['status'] ?? null),
                'lookup_order'                 => $this->lookupOrder((string) ($input['public_id'] ?? '')),
                'get_drivers_status'           => $this->getDriversStatus($input['date'] ?? null),
                'search_customers'             => $this->searchCustomers((string) ($input['query'] ?? '')),
                'search_orders_by_customer'    => $this->searchOrdersByCustomer(
                    (string) ($input['customer_query'] ?? ''),
                    $input['date_from'] ?? null,
                    $input['date_to'] ?? null,
                    $input['status'] ?? null,
                    $input['limit'] ?? null
                ),
                'find_places'                  => $this->findPlaces((string) ($input['query'] ?? '')),
                'prepare_create_order',
                'prepare_duplicate_ride',
                'prepare_copy_trip',
                'prepare_make_series',
                'prepare_cancel_series',
                'prepare_assign_driver',
                'prepare_update_order_status',
                'prepare_create_driver',
                'prepare_send_navigator_magic_link' => $this->prepare($name, $input),
                default                        => ['error' => "Unknown tool: {$name}"],
            };
        } catch (\InvalidArgumentException $e) {
            return ['error' => $e->getMessage()];
        }
    }

    /**
     * Order cards collected from tool calls, for the frontend.
     */
    public function referencedOrders(): array
    {
        return array_values($this->referenced);
    }

    // ------------------------------------------------------------------ tools

    public function getUnassignedOrders(?string $date): array
    {
        [$start, $end, $label] = $this->resolveDay($date);

        $orders = $this->scheduledBetween($this->baseQuery(), $start, $end)
            ->whereNull('driver_assigned_uuid')
            ->whereNotIn('status', self::TERMINAL_STATUSES)
            ->orderByRaw('COALESCE(scheduled_at, created_at) asc')
            ->limit(self::MAX_ROWS)
            ->get();

        return [
            'date'     => $label,
            'timezone' => $this->timezone,
            'count'    => $orders->count(),
            'orders'   => $orders->map(fn (Order $o) => $this->summarize($o))->all(),
        ];
    }

    public function getOrdersByStatusOrDate(?string $date, ?string $status): array
    {
        [$start, $end, $label] = $this->resolveDay($date);
        $status                = Str::lower(trim((string) ($status ?: 'active')));

        $query = $this->applyStatusFilter($this->scheduledBetween($this->baseQuery(), $start, $end), $status);

        $orders = $query->orderByRaw('COALESCE(scheduled_at, created_at) asc')->limit(self::MAX_ROWS)->get();

        return [
            'date'     => $label,
            'timezone' => $this->timezone,
            'status'   => $status,
            'count'    => $orders->count(),
            'orders'   => $orders->map(fn (Order $o) => $this->summarize($o))->all(),
        ];
    }

    public function lookupOrder(string $publicId): array
    {
        $publicId = trim($publicId);
        if ($publicId === '' || Str::length($publicId) > 191) {
            throw new \InvalidArgumentException('A public_id is required.');
        }

        $order = $this->baseQuery()
            ->where(function (Builder $q) use ($publicId) {
                $q->where('public_id', $publicId)->orWhere('internal_id', $publicId);
                // Allow the bare suffix ("hfL5KWnBuA") for "order_hfL5KWnBuA".
                if (!Str::startsWith($publicId, 'order_')) {
                    $q->orWhere('public_id', 'order_' . $publicId);
                }
            })
            ->first();

        if (!$order) {
            return ['found' => false, 'public_id' => $publicId];
        }

        $summary = $this->summarize($order);
        $meta    = $this->metaSources($order);

        return [
            'found' => true,
            'order' => array_merge($summary, [
                'internal_id'      => $order->internal_id,
                'type'             => $order->type,
                'dispatched'       => (bool) $order->dispatched,
                'dispatched_at'    => $this->isoLocal($order->dispatched_at),
                'started'          => (bool) $order->started,
                'started_at'       => $this->isoLocal($order->started_at),
                'created_at'       => $this->isoLocal($order->created_at),
                'passenger_phone'  => $this->firstMeta($meta, ['passenger_phone', 'customer_phone', 'phone']),
                'vehicle_type'     => $this->firstMeta($meta, ['vehicle_selection', 'vehicle_type', 'vehicle']),
                'child_seats'      => $this->firstMeta($meta, ['child_seats', 'seats', 'child_seat_count']),
                'flight_number'    => $this->firstMeta($meta, ['flight_number', 'flight', 'flight_no']),
                'vehicle_assigned' => $order->vehicleAssigned ? trim(($order->vehicleAssigned->display_name ?? '') ?: ($order->vehicleAssigned->plate_number ?? '')) : null,
                'notes'            => $order->notes ? Str::limit($order->notes, 1500) : null,
            ]),
        ];
    }

    /**
     * A driver's phone: drivers has no phone column today (Fleet-Ops proxies it from the login account),
     * so this reads driver.phone if the row ever carries one, else user.phone, in E.164 when it can be.
     */
    public static function driverPhone(Driver $driver): ?string
    {
        $raw = ($driver->getAttributes()['phone'] ?? null) ?: data_get($driver, 'user.phone');
        if (!is_string($raw) || trim($raw) === '') {
            return null;
        }

        return DriverOnboarding::normalizePhone($raw) ?? trim($raw);
    }

    public function getDriversStatus(?string $date): array
    {
        [$start, $end, $label] = $this->resolveDay($date);

        $drivers = Driver::where('company_uuid', $this->companyUuid)
            ->with(['user', 'currentJob'])
            ->limit(self::MAX_ROWS)
            ->get();

        $assigned = $this->scheduledBetween($this->baseQuery(), $start, $end)
            ->whereIn('driver_assigned_uuid', $drivers->pluck('uuid')->filter()->all())
            ->whereNotIn('status', ['canceled', 'cancelled'])
            ->orderByRaw('COALESCE(scheduled_at, created_at) asc')
            ->get()
            ->groupBy('driver_assigned_uuid');

        $rows = $drivers->map(function (Driver $driver) use ($assigned) {
            /** @var Collection $orders */
            $orders = $assigned->get($driver->uuid, collect());

            return [
                'driver_id'      => $driver->public_id,
                'name'           => data_get($driver, 'user.name') ?? 'Unnamed driver',
                'phone'          => self::driverPhone($driver),
                'email'          => data_get($driver, 'user.email'),
                'online'         => (bool) $driver->online,
                'status'         => $driver->status,
                'current_status' => $driver->current_status,
                'current_job'    => data_get($driver, 'currentJob.public_id'),
                'orders_today'   => $orders->count(),
                'open_orders'    => $orders->whereNotIn('status', self::TERMINAL_STATUSES)->count(),
                'orders'         => $orders->map(fn (Order $o) => Arr::only($this->summarize($o), ['public_id', 'pickup_time', 'pickup_address', 'dropoff_address', 'status']))->values()->all(),
            ];
        })->sortByDesc('online')->values();

        return [
            'date'     => $label,
            'timezone' => $this->timezone,
            'count'    => $rows->count(),
            'drivers'  => $rows->all(),
        ];
    }

    public function searchCustomers(string $query): array
    {
        $query = trim($query);
        if (Str::length($query) < 2) {
            throw new \InvalidArgumentException('query must be at least 2 characters.');
        }
        $like   = '%' . addcslashes(Str::limit($query, 80, ''), '%_\\') . '%';
        $digits = preg_replace('/\D+/', '', $query);

        $rows = Contact::where('company_uuid', $this->companyUuid)
            ->where('type', 'customer')
            ->where(function (Builder $q) use ($like, $digits) {
                $q->where('name', 'like', $like)->orWhere('email', 'like', $like);
                if (strlen($digits) >= 4) {
                    $q->orWhere('phone', 'like', '%' . $digits . '%');
                }
            })
            ->limit(10)
            ->get(['public_id', 'name', 'phone', 'email']);

        return ['count' => $rows->count(), 'customers' => $rows->toArray()];
    }

    /**
     * A customer's trips, newest first, matched on the passenger stored on the order
     * (meta passenger_name / phone / email) or the linked customer contact.
     * Every value from the model is bound, never interpolated; JSON paths are constants.
     */
    public function searchOrdersByCustomer(string $customerQuery, ?string $dateFrom = null, ?string $dateTo = null, ?string $status = null, $limit = null): array
    {
        $customerQuery = trim($customerQuery);
        if (Str::length($customerQuery) < 2) {
            throw new \InvalidArgumentException('customer_query must be at least 2 characters.');
        }
        $limit  = max(1, min(25, is_numeric($limit) ? (int) $limit : 10));
        $status = Str::lower(trim((string) ($status ?: 'all')));

        $lower  = Str::lower(Str::limit($customerQuery, 80, ''));
        $like   = fn (string $v) => '%' . addcslashes($v, '%_\\') . '%';
        $tokens = array_slice(array_values(array_filter(preg_split('/[\s,]+/u', $lower), fn ($t) => Str::length($t) >= 2)), 0, 4);
        $digits = preg_replace('/\D+/', '', $customerQuery);
        if (strlen($digits) === 11 && $digits[0] === '1') {
            $digits = substr($digits, 1); // +1 country code
        }
        $byPhone = strlen($digits) >= 7;

        // Linked customer contacts that match the same way.
        $contactUuids = Contact::where('company_uuid', $this->companyUuid)
            ->where(function (Builder $q) use ($tokens, $lower, $like, $digits, $byPhone) {
                if ($tokens) {
                    $q->where(function (Builder $n) use ($tokens, $like) {
                        foreach ($tokens as $t) {
                            $n->whereRaw('LOWER(name) LIKE ?', [$like($t)]);
                        }
                    });
                }
                $q->orWhereRaw('LOWER(email) LIKE ?', [$like($lower)]);
                if ($byPhone) {
                    $q->orWhereRaw("REGEXP_REPLACE(phone, '[^0-9]', '') LIKE ?", ['%' . $digits . '%']);
                }
            })
            ->limit(200)
            ->pluck('uuid')
            ->all();

        $query = $this->baseQuery()
            ->with('payload.waypoints')
            ->where(function (Builder $w) use ($tokens, $lower, $like, $digits, $byPhone, $contactUuids) {
                foreach (['passenger_name', 'customer_name'] as $key) {
                    if ($tokens) {
                        $w->orWhere(function (Builder $n) use ($tokens, $like, $key) {
                            foreach ($tokens as $t) {
                                $n->whereRaw("LOWER(JSON_UNQUOTE(JSON_EXTRACT(meta, '$.{$key}'))) LIKE ?", [$like($t)]);
                            }
                        });
                    }
                }
                foreach (['passenger_email', 'customer_email'] as $key) {
                    $w->orWhereRaw("LOWER(JSON_UNQUOTE(JSON_EXTRACT(meta, '$.{$key}'))) LIKE ?", [$like($lower)]);
                }
                if ($byPhone) {
                    foreach (['passenger_phone', 'customer_phone'] as $key) {
                        $w->orWhereRaw("REGEXP_REPLACE(JSON_UNQUOTE(JSON_EXTRACT(meta, '$.{$key}')), '[^0-9]', '') LIKE ?", ['%' . $digits . '%']);
                    }
                }
                if ($contactUuids) {
                    $w->orWhereIn('customer_uuid', $contactUuids);
                }
            });

        if ($dateFrom !== null && trim((string) $dateFrom) !== '') {
            [$fromStart] = $this->resolveDay((string) $dateFrom);
            $query->whereRaw('COALESCE(scheduled_at, created_at) >= ?', [$fromStart]);
        }
        if ($dateTo !== null && trim((string) $dateTo) !== '') {
            [, $toEnd] = $this->resolveDay((string) $dateTo);
            $query->whereRaw('COALESCE(scheduled_at, created_at) <= ?', [$toEnd]);
        }

        $orders = $this->applyStatusFilter($query, $status)
            ->orderByRaw('COALESCE(scheduled_at, created_at) desc')
            ->limit($limit)
            ->get();

        return [
            'customer_query' => $customerQuery,
            'timezone'       => $this->timezone,
            'status'         => $status,
            'count'          => $orders->count(),
            'limit'          => $limit,
            'orders'         => $orders->map(fn (Order $o) => $this->tripDetails($o))->all(),
        ];
    }

    public function findPlaces(string $query): array
    {
        $query = trim($query);
        if (Str::length($query) < 2) {
            throw new \InvalidArgumentException('query must be at least 2 characters.');
        }

        $airports = [];
        foreach (BookingPlaceResolver::AIRPORTS as $code => $a) {
            if (Str::contains(Str::lower($a['name'] . ' ' . $code . ' ' . $a['city']), Str::lower($query)) || BookingPlaceResolver::detectAirport($query) === $code) {
                $airports[] = ['code' => $code, 'name' => $a['name'], 'address' => "{$a['street1']}, {$a['city']}, {$a['province']} {$a['postal_code']}"];
            }
        }

        $like  = '%' . addcslashes(Str::limit($query, 80, ''), '%_\\') . '%';
        $saved = Place::where('company_uuid', $this->companyUuid)
            ->where(function (Builder $q) use ($like) {
                $q->where('name', 'like', $like)->orWhere('street1', 'like', $like)->orWhere('city', 'like', $like);
            })
            ->limit(10)
            ->get()
            ->map(fn ($p) => ['public_id' => $p->public_id, 'address' => $this->placeLabel($p)])
            ->unique('address')
            ->values()
            ->all();

        return ['airports' => $airports, 'saved_places' => $saved];
    }

    protected function prepare(string $tool, array $input): array
    {
        if (!$this->actions) {
            return ['error' => 'Write actions are unavailable for this session.'];
        }
        if (count($this->pending) >= 3) {
            return ['error' => 'Too many actions prepared in one reply; let the dispatcher confirm these first.'];
        }

        $result = match ($tool) {
            'prepare_create_order'        => $this->actions->prepareCreateOrder($input),
            'prepare_duplicate_ride'      => $this->actions->prepareCopyTrip($input, 'ride'),
            'prepare_copy_trip'           => $this->actions->prepareCopyTrip($input, 'trip'),
            'prepare_make_series'         => $this->actions->prepareMakeSeries($input),
            'prepare_cancel_series'       => $this->actions->prepareCancelSeries($input),
            'prepare_assign_driver'       => $this->actions->prepareAssignDriver($input),
            'prepare_update_order_status' => $this->actions->prepareUpdateOrderStatus($input),
            'prepare_create_driver'       => $this->actions->prepareCreateDriver($input),
            'prepare_send_navigator_magic_link' => $this->actions->prepareSendNavigatorLink($input),
        };

        if (!empty($result['pending_action'])) {
            $this->pending[] = $result['pending_action'];
        }

        return $result;
    }

    // ---------------------------------------------------------------- helpers

    /**
     * Base order query, always scoped to the session company.
     */
    protected function baseQuery(): Builder
    {
        return Order::query()
            ->where('company_uuid', $this->companyUuid)
            ->with(['payload.pickup', 'payload.dropoff', 'payload.entities', 'driverAssigned', 'customer']);
    }

    /**
     * Apply a status group (active, in_progress, upcoming, completed, canceled, all) or an exact status code.
     */
    protected function applyStatusFilter(Builder $query, string $status): Builder
    {
        switch ($status) {
            case 'all':
                break;
            case 'active':
            case 'open':
                $query->whereNotIn('status', self::TERMINAL_STATUSES);
                break;
            case 'in_progress':
            case 'in-progress':
            case 'underway':
                $query->where(function (Builder $q) {
                    $q->whereIn('status', self::IN_PROGRESS_STATUSES)
                        ->orWhere(function (Builder $q) {
                            $q->where('started', 1)->whereNotIn('status', self::TERMINAL_STATUSES);
                        });
                });
                break;
            case 'upcoming':
                $query->whereIn('status', self::UPCOMING_STATUSES)->where(function (Builder $q) {
                    $q->whereNull('started')->orWhere('started', 0);
                });
                break;
            case 'canceled':
            case 'cancelled':
                $query->whereIn('status', ['canceled', 'cancelled']);
                break;
            default:
                // Exact status code; only allow a safe slug-shaped value.
                if (!preg_match('/^[a-z0-9_\-]{1,64}$/', $status)) {
                    throw new \InvalidArgumentException('Invalid status value.');
                }
                $query->where('status', $status);
        }

        return $query;
    }

    /**
     * Match the Dispatch Grid's date logic: scheduled_at if set, otherwise created_at.
     */
    protected function scheduledBetween(Builder $query, Carbon $start, Carbon $end): Builder
    {
        return $query->where(function (Builder $q) use ($start, $end) {
            $q->whereBetween('scheduled_at', [$start, $end])
                ->orWhere(function (Builder $q) use ($start, $end) {
                    $q->whereNull('scheduled_at')->whereBetween('created_at', [$start, $end]);
                });
        });
    }

    /**
     * Resolve a model-supplied date into a [startUtc, endUtc, label] window for that local day.
     */
    protected function resolveDay(?string $date): array
    {
        $date = Str::lower(trim((string) $date));
        $now  = Carbon::now($this->timezone);

        $day = match ($date) {
            '', 'today'  => $now->copy(),
            'tomorrow'   => $now->copy()->addDay(),
            'yesterday'  => $now->copy()->subDay(),
            default      => null,
        };

        if (!$day) {
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
                throw new \InvalidArgumentException('date must be YYYY-MM-DD, "today", "tomorrow" or "yesterday".');
            }
            try {
                $day = Carbon::createFromFormat('Y-m-d', $date, $this->timezone);
            } catch (\Throwable $e) {
                throw new \InvalidArgumentException('Invalid date.');
            }
        }

        $start = $day->copy()->startOfDay();
        $end   = $day->copy()->endOfDay();

        return [$start->copy()->utc(), $end->copy()->utc(), $start->toDateString()];
    }

    /**
     * Compact order representation shared by every tool; also registers the order card.
     */
    protected function summarize(Order $order): array
    {
        $meta    = $this->metaSources($order);
        $pickup  = data_get($order, 'payload.pickup');
        $dropoff = data_get($order, 'payload.dropoff');
        $when    = $order->scheduled_at ?? $order->created_at;

        $row = [
            'public_id'        => $order->public_id,
            'pickup_time'      => $this->isoLocal($when),
            'pickup_time_local'=> $when ? Carbon::parse($when)->setTimezone($this->timezone)->format('D M j, g:i A') : null,
            'is_scheduled'     => (bool) $order->scheduled_at,
            'status'           => $order->status,
            'pickup_address'   => $this->placeLabel($pickup),
            'dropoff_address'  => $this->placeLabel($dropoff),
            'passenger_name'   => $this->firstMeta($meta, ['passenger_name', 'customer_name']) ?? data_get($order, 'customer.name'),
            'passenger_count'  => $this->countFrom($meta, ['passenger_count', 'passengers', 'pax', 'pax_count', 'num_passengers'], $order->notes, ['/PASSENGERS?:\s*(\d+)/i', '/PAX:\s*(\d+)/i']),
            'luggage_count'    => $this->countFrom($meta, ['luggage_count', 'luggage', 'bags', 'num_bags', 'bag_count', 'suitcases'], $order->notes, ['/LUGGAGE:\s*(\d+)/i', '/BAGS?:\s*(\d+)/i']),
            'driver'           => data_get($order, 'driverAssigned.name'),
        ];
        if ($seriesId = data_get($order->meta, 'series_id')) {
            $row['series'] = [
                'series_id' => $seriesId,
                'frequency' => data_get($order->meta, 'series_frequency'),
                'sequence'  => data_get($order->meta, 'series_sequence'),
            ];
        }

        $this->referenced[$order->public_id] = Arr::only($row, ['public_id', 'pickup_time', 'pickup_time_local', 'pickup_address', 'dropoff_address', 'status', 'passenger_name', 'driver']);

        return $row;
    }

    /**
     * Everything a dispatcher needs to recognise (or copy) a trip.
     */
    protected function tripDetails(Order $order): array
    {
        $meta      = $this->metaSources($order);
        $waypoints = data_get($order, 'payload.waypoints');
        $notes     = $this->firstMeta($meta, ['notes', 'special_instructions', 'comments']);
        if ($notes === null && $order->notes && !Str::contains($order->notes, 'PASSENGER:')) {
            $notes = $order->notes; // generated web-booking blocks just repeat the fields below
        }

        return array_merge($this->summarize($order), [
            'scheduled_at'    => $this->isoLocal($order->scheduled_at),
            'passenger_phone' => $this->firstMeta($meta, ['passenger_phone', 'customer_phone']) ?? data_get($order, 'customer.phone'),
            'passenger_email' => $this->firstMeta($meta, ['passenger_email', 'customer_email']) ?? data_get($order, 'customer.email'),
            'waypoints'       => $waypoints ? collect($waypoints)->map(fn ($p) => $this->placeLabel($p))->filter()->values()->all() : [],
            'vehicle_choice'  => $this->firstMeta($meta, ['vehicle_selection', 'vehicle_type', 'vehicle']),
            'child_seats'     => $this->countFrom($meta, ['child_seats', 'seats', 'child_seats_count', 'child_seat_count'], null, []),
            'flight_number'   => $this->firstMeta($meta, ['flight_number', 'flight', 'flight_no']),
            'dispatch_notes'  => $notes !== null ? Str::limit((string) $notes, 500) : null,
        ]);
    }

    protected function metaSources(Order $order): array
    {
        $sources = [];
        foreach ([$order->meta, data_get($order, 'payload.meta'), data_get($order, 'payload.entities.0.meta')] as $m) {
            if ($m instanceof \JsonSerializable || $m instanceof Collection) {
                $m = json_decode(json_encode($m), true);
            }
            if (is_array($m)) {
                $sources[] = $m;
            }
        }

        return $sources;
    }

    protected function firstMeta(array $sources, array $keys): mixed
    {
        foreach ($keys as $key) {
            foreach ($sources as $meta) {
                $val = data_get($meta, $key);
                if ($val !== null && $val !== '' && !in_array(Str::lower((string) (is_scalar($val) ? $val : '')), ['n/a', 'none', 'null', '-'], true)) {
                    return is_scalar($val) ? $val : null;
                }
            }
        }

        return null;
    }

    protected function countFrom(array $sources, array $keys, ?string $notes, array $patterns): ?int
    {
        $val = $this->firstMeta($sources, $keys);
        if (is_numeric($val)) {
            return (int) $val;
        }
        if ($notes) {
            foreach ($patterns as $pattern) {
                if (preg_match($pattern, $notes, $m)) {
                    return (int) $m[1];
                }
            }
        }

        return null;
    }

    protected function placeLabel($place): ?string
    {
        if (!$place) {
            return null;
        }
        $address = $place->address ?? null;
        if (!$address && method_exists($place, 'toAddressString')) {
            $address = $place->toAddressString();
        }
        if (is_string($address)) {
            $address = preg_replace('/^(pick\s*-?up|drop\s*-?off|return)\s+location\s*[-,:]\s*/i', '', trim($address)) ?: null;
        }
        $name = $place->name ?? null;
        if ($name && preg_match('/^(pick\s*-?up|drop\s*-?off|return)\s+location$/i', trim($name))) {
            $name = null; // generic placeholder names from web bookings
        }
        if ($name && $address && !Str::contains($address, $name)) {
            return "{$name}, {$address}";
        }

        return $address ?: $name;
    }

    protected function isoLocal($value): ?string
    {
        return $value ? Carbon::parse($value)->setTimezone($this->timezone)->toIso8601String() : null;
    }
}
