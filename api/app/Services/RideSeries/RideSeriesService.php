<?php

namespace App\Services\RideSeries;

use App\Jobs\SendRideSeriesSummary;
use App\Jobs\SyncRideSeriesCalendar;
use App\Observers\OrderObserver;
use App\Services\AiDispatch\DispatchActions;
use App\Services\Booking\BookingRequirements;
use Carbon\Carbon;
use Fleetbase\FleetOps\Models\Contact;
use Fleetbase\FleetOps\Models\Order;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Ride Series: repeat one ride on a schedule (daily / weekly / every 2 weeks / monthly).
 *
 * A series is just rides (Fleetbase orders) sharing meta.series_id; no schema changes. Each new
 * ride is a full copy of the source ride (passenger, trip, vehicle choice, fare/quote meta, notes,
 * time of day) made with DispatchActions::copySource()/createRide(), the same code Ask AI uses to
 * duplicate a ride. The source ride becomes sequence 1.
 *
 * Bulk create/cancel runs inside OrderObserver::withoutPerRideNotifications(): no per-ride SMS
 * or calendar calls; one summary SMS to the dispatch team and one queued calendar sync instead.
 */
class RideSeriesService
{
    public const FREQUENCIES = [
        'weekly'   => 'Weekly',
        'biweekly' => 'Every 2 weeks',
        'daily'    => 'Daily',
        'monthly'  => 'Monthly',
    ];

    /** Duration code => months. 'until_date' takes an explicit end date instead. */
    public const DURATIONS = ['1m' => 1, '2m' => 2, '3m' => 3, '6m' => 6, '12m' => 12];

    /** Upper bound on rides created by one request (a year of weekly rides fits; a year of daily rides does not). */
    public const MAX_RIDES = 120;

    /** Required details the dispatcher may supply for the new rides when the source ride lacks them. */
    public const SUPPLIED_DETAILS = ['passenger_phone', 'vehicle_type', 'passenger_count', 'child_seats'];

    public const CLOSED_STATUSES = ['completed', 'canceled', 'cancelled'];

    public function __construct(
        protected string $companyUuid,
        protected string $userUuid,
        protected string $timezone = 'UTC'
    ) {
    }

    public function findOrder(string $id): ?Order
    {
        if ($id === '') {
            return null;
        }

        return Order::query()
            ->where('company_uuid', $this->companyUuid)
            ->where(fn ($q) => $q->where('public_id', $id)->orWhere('uuid', $id))
            ->first();
    }

    public static function seriesMeta(Order $order): array
    {
        $meta = $order->meta;
        $meta = is_array($meta) ? $meta : (json_decode(json_encode($meta), true) ?: []);

        return [
            'series_id'        => $meta['series_id'] ?? null,
            'series_frequency' => $meta['series_frequency'] ?? null,
            'series_sequence'  => isset($meta['series_sequence']) ? (int) $meta['series_sequence'] : null,
        ];
    }

    // ================================================================ make series

    /**
     * Work out the dates a series would create, without writing anything. The new rides need the same
     * details as any other booking (BookingRequirements): from the source ride, or from $details.
     *
     * @param array $details SUPPLIED_DETAILS values that replace the source ride's
     *
     * @return array{ok: bool, errors?: string[], missing_fields?: string[], invalid_fields?: array, values?: array, dates?: Carbon[], count?: int, preview?: string, first?: string, last?: string}
     */
    public function plan(Order $source, string $frequency, string $duration, ?string $untilDate = null, array $details = []): array
    {
        $errors = [];
        if (!isset(self::FREQUENCIES[$frequency])) {
            $errors[] = 'Repeat must be one of: ' . implode(', ', array_keys(self::FREQUENCIES)) . '.';
        }
        if (!isset(self::DURATIONS[$duration]) && $duration !== 'until_date') {
            $errors[] = 'Duration must be one of: ' . implode(', ', array_keys(self::DURATIONS)) . ', until_date.';
        }
        if ($existing = self::seriesMeta($source)['series_id']) {
            $errors[] = "{$source->public_id} is already part of a ride series. Cancel that series first to start a new one.";
        }
        [$seed, $seedSource] = $this->seedTime($source);
        if (!$seed) {
            $errors[] = "{$source->public_id} has no pickup time to repeat.";
        }
        if ($errors) {
            return ['ok' => false, 'errors' => $errors];
        }

        // A seed ride in the past keeps its local time of day and weekday (day of month for monthly),
        // but the series is anchored to the next such occurrence after now, not counted from the old date.
        $notBefore = Carbon::now($this->timezone)->addMinutes(15);
        $anchored  = $seed->lte($notBefore);
        $start     = $anchored ? $this->nextOccurrenceAfter($seed, $frequency, $notBefore) : $seed;
        $firstK    = $anchored ? 0 : 1; // an anchored start is itself the first new ride

        if ($duration === 'until_date') {
            try {
                $end = Carbon::createFromFormat('Y-m-d', (string) $untilDate, $this->timezone)->endOfDay();
            } catch (\Throwable $e) {
                return ['ok' => false, 'errors' => ['Pick an end date (YYYY-MM-DD) for "Until".']];
            }
            if ($end->lte($start)) {
                return ['ok' => false, 'errors' => [$anchored
                    ? 'The end date must be on or after ' . $start->format('M j, Y') . ', when the series would start.'
                    : 'The end date must be after this ride\'s pickup date.']];
            }
            if ($end->gt($start->copy()->addMonthsNoOverflow(12)->endOfDay())) {
                return ['ok' => false, 'errors' => [$anchored ? 'A series can run for at most 12 months from ' . $start->format('M j, Y') . '.' : 'A series can run for at most 12 months from this ride.']];
            }
        } else {
            $end = $start->copy()->addMonthsNoOverflow(self::DURATIONS[$duration])->endOfDay();
        }

        $dates = [];
        for ($k = $firstK; $k <= 400; $k++) {
            $at = $this->occurrence($start, $frequency, $k, $seed->day);
            if ($at->gt($end)) {
                break;
            }
            if ($at->gt($notBefore)) {
                $dates[] = $at;
            }
        }

        if (!$dates) {
            return ['ok' => false, 'errors' => ['That range has no future dates to book. Choose a longer duration.']];
        }
        // Never book two rides of one series at the same instant, or any in the past.
        $stamps = array_map(fn (Carbon $d) => $d->getTimestamp(), $dates);
        if (count(array_unique($stamps)) !== count($stamps) || min($stamps) <= $notBefore->getTimestamp()) {
            Log::error('[ride-series] plan produced duplicate or past times', ['source' => $source->public_id, 'seed' => (string) $seed, 'dates' => array_map('strval', $dates)]);

            return ['ok' => false, 'errors' => ["Could not work out distinct future pickup times from {$source->public_id}. Check its pickup time."]];
        }
        if (count($dates) > self::MAX_RIDES) {
            return ['ok' => false, 'errors' => ['That would create ' . count($dates) . ' rides; the limit is ' . self::MAX_RIDES . ' per series. Choose a shorter duration.']];
        }

        $check = $this->checkDetails($source, $details, $dates[0]);
        if ($problems = BookingRequirements::messages($check)) {
            return [
                'ok'             => false,
                // One sentence: the console dialog shows only the first error.
                'errors'         => ["{$source->public_id} can't be repeated yet. " . str_replace('_', ' ', implode(' ', $problems)) . ' Update the ride, or ask Ask AI to make the series and give it these details.'],
                'missing_fields' => $check['missing'],
                'invalid_fields' => $check['invalid'],
            ];
        }

        return [
            'ok'      => true,
            'values'  => $check['values'],
            'dates'   => $dates,
            'count'   => count($dates),
            'preview' => $this->previewText($start, $frequency, $dates),
            'first'   => $dates[0]->toDateString(),
            'last'    => end($dates)->toDateString(),
            'anchored'    => $anchored,
            'seed_date'   => $seed->toDateString(),
            'seed_source' => $seedSource,
            'anchor_note' => $anchored
                ? $this->seedLabel($seed, $seedSource) . ', so the series starts '
                    . ($frequency === 'daily' ? 'at the next ' . $start->format('g:i A') . ' pickup' : 'on the next ' . $this->cadenceDay($start, $frequency) . ' at ' . $start->format('g:i A'))
                    . ' (' . $start->format('D M j') . ').'
                : null,
        ];
    }

    /** The 9 required booking details for the first new ride; see BookingRequirements::check(). */
    protected function checkDetails(Order $source, array $details, Carbon $first): array
    {
        $fields  = (new DispatchActions($this->companyUuid, $this->userUuid, $this->timezone))->copySource($source)['fields'];
        $details = array_filter(array_intersect_key($details, array_flip(self::SUPPLIED_DETAILS)), fn ($v) => $v !== null && $v !== '');
        $in      = array_merge($fields, $details, ['pickup_date' => $first->format('Y-m-d'), 'pickup_time' => $first->format('H:i')]);

        // Required fields only: an unusable optional email on the source ride must not block a series.
        return BookingRequirements::check(array_intersect_key($in, array_flip(BookingRequirements::REQUIRED)), $this->timezone);
    }

    /**
     * The seed ride's pickup time in the company timezone, and where it came from: 'scheduled_at',
     * 'scheduled_at_repaired' (a two-digit-year typo such as 0026-12-10 read as 2026-12-10),
     * 'meta' (a booking-form pickup field) or 'created_at'. [null, null] when nothing usable exists.
     *
     * Years before 2000 are never used as-is: they resolve to pre-1883 local-mean-time offsets
     * (America/New_York is UTC-4:56:02), which gave order_edyyzwikly's series a bogus time of day.
     *
     * @return array{0: ?Carbon, 1: ?string}
     */
    public function seedTime(Order $source): array
    {
        $parse = function ($value): ?Carbon {
            if ($value === null || $value === '' || (is_string($value) && str_starts_with(trim($value), '0000-00-00'))) {
                return null;
            }
            try {
                // Stored values are UTC wall-clock; read the raw string so year 0026 is not shifted by LMT.
                $raw = $value instanceof \DateTimeInterface ? $value->format('Y-m-d H:i:s') : trim((string) $value);

                return Carbon::parse($raw, 'UTC');
            } catch (\Throwable $e) {
                return null;
            }
        };
        $plausible = fn (?Carbon $c) => $c && $c->year >= 2000 && $c->lte(Carbon::now()->addYears(3));
        $local     = fn (Carbon $c) => $c->copy()->setTimezone($this->timezone);

        $scheduled = $parse($source->getAttributes()['scheduled_at'] ?? null);
        if ($plausible($scheduled)) {
            return [$local($scheduled), 'scheduled_at'];
        }
        if ($scheduled && $scheduled->year < 100) {
            $repaired = $scheduled->copy()->setDate($scheduled->year + 2000, $scheduled->month, $scheduled->day);
            if ($plausible($repaired)) {
                return [$local($repaired), 'scheduled_at_repaired'];
            }
        }

        $meta = $source->meta;
        $meta = is_array($meta) ? $meta : (json_decode(json_encode($meta), true) ?: []);
        foreach (['pickup_datetime', 'pickup_at', 'pickup_date_time', 'scheduled_at'] as $key) {
            if (!empty($meta[$key]) && is_string($meta[$key])) {
                try {
                    $c = Carbon::parse($meta[$key], $this->timezone); // form values are local wall-clock
                    if ($plausible($c)) {
                        return [$c->setTimezone($this->timezone), 'meta'];
                    }
                } catch (\Throwable $e) {
                }
            }
        }

        $created = $parse($source->getAttributes()['created_at'] ?? null);
        if ($plausible($created)) {
            return [$local($created), 'created_at'];
        }

        return [null, null];
    }

    protected function seedLabel(Carbon $seed, ?string $seedSource): string
    {
        return match ($seedSource) {
            'scheduled_at_repaired' => 'This ride\'s pickup year looks mistyped; read as ' . $seed->format('D M j, Y g:i A') . ', which is in the past',
            'meta'                  => 'This ride has no pickup time; using its booked time (' . $seed->format('D M j, Y g:i A') . '), which is in the past',
            'created_at'            => 'This ride has no pickup time; using when it was created (' . $seed->format('D M j, Y g:i A') . ')',
            default                 => 'This ride (' . $seed->format('D M j, Y') . ') is in the past',
        };
    }

    /**
     * The k-th repeat of $start, counted from $start (not chained), in the company timezone, same wall-clock time.
     * Monthly repeats keep $dayOfMonth (clamped to short months), so an anchor clamped to Feb 28 still returns to the 31st.
     */
    protected function occurrence(Carbon $start, string $frequency, int $k, ?int $dayOfMonth = null): Carbon
    {
        $at = $start->copy();

        return match ($frequency) {
            'daily'    => $at->addDays($k),
            'biweekly' => $at->addWeeks(2 * $k),
            'monthly'  => $this->onDayOfMonth($at->startOfMonth()->addMonthsNoOverflow($k), $dayOfMonth ?? $start->day, $start),
            default    => $at->addWeeks($k),
        };
    }

    /**
     * First time after $after with the seed's local time of day and, for weekly/biweekly, its weekday
     * (monthly: its day of month; daily: any day).
     */
    protected function nextOccurrenceAfter(Carbon $seed, string $frequency, Carbon $after): Carbon
    {
        $after = $after->copy()->setTimezone($this->timezone);

        if ($frequency === 'monthly') {
            for ($i = 0; $i <= 2; $i++) {
                $at = $this->onDayOfMonth($after->copy()->startOfMonth()->addMonthsNoOverflow($i), $seed->day, $seed);
                if ($at->gt($after)) {
                    return $at;
                }
            }
        }

        $at = $after->copy()->setTime($seed->hour, $seed->minute, $seed->second);
        if ($frequency !== 'daily') {
            $at->addDays(($seed->dayOfWeek - $at->dayOfWeek + 7) % 7)->setTime($seed->hour, $seed->minute, $seed->second);
        }
        while ($at->lte($after)) {
            $at->addDays($frequency === 'daily' ? 1 : 7)->setTime($seed->hour, $seed->minute, $seed->second);
        }

        return $at;
    }

    /** $month's $day (clamped to the month's length) at $time's wall-clock time. */
    protected function onDayOfMonth(Carbon $month, int $day, Carbon $time): Carbon
    {
        return $month->copy()
            ->setDate($month->year, $month->month, min($day, $month->daysInMonth))
            ->setTime($time->hour, $time->minute, $time->second);
    }

    /** "Sunday", or "17th of the month" for monthly. */
    protected function cadenceDay(Carbon $at, string $frequency): string
    {
        return match ($frequency) {
            'monthly' => $at->format('jS') . ' of the month',
            default   => $at->format('l'),
        };
    }

    /** e.g. "Creates 52 rides, Sundays at 9:00 AM, Dec 13, 2026 to Dec 5, 2027" */
    public function previewText(Carbon $start, string $frequency, array $dates): string
    {
        $n       = count($dates);
        $time    = $start->format('g:i A');
        $cadence = match ($frequency) {
            'daily'    => "daily at {$time}",
            'biweekly' => 'every other ' . $start->format('l') . " at {$time}",
            'monthly'  => 'monthly on the ' . $start->format('jS') . " at {$time}",
            default    => $start->format('l') . "s at {$time}",
        };
        $first = $dates[0]->format('M j, Y');
        $last  = end($dates)->format('M j, Y');

        return "Creates {$n} " . Str::plural('ride', $n) . ", {$cadence}, " . ($n === 1 ? $first : "{$first} to {$last}");
    }

    /**
     * Create the series: tag the source as sequence 1 and create one copy per planned date, all in
     * one transaction (all or nothing), with per-ride SMS/calendar suppressed.
     */
    public function makeSeries(Order $source, string $frequency, string $duration, ?string $untilDate = null, array $details = []): array
    {
        $plan = $this->plan($source, $frequency, $duration, $untilDate, $details);
        if (!$plan['ok']) {
            return ['ok' => false, 'status' => 'invalid', 'errors' => $plan['errors']];
        }

        $actions = new DispatchActions($this->companyUuid, $this->userUuid, $this->timezone);
        $copy    = $actions->copySource($source);
        $fields  = $copy['fields'];
        $values  = $plan['values'];

        if (!$copy['pickup_place'] || !$copy['dropoff_place']) {
            return ['ok' => false, 'status' => 'invalid', 'errors' => ["{$source->public_id} has no pickup or drop-off place to copy."]];
        }

        $seriesId  = (string) Str::uuid();
        $customer  = $source->customer_uuid && Contact::where(['uuid' => $source->customer_uuid, 'company_uuid' => $this->companyUuid])->exists() ? $source->customer_uuid : null;
        $base      = [
            'passenger_name'         => $values['passenger_name'],
            'passenger_phone'        => $values['passenger_phone'],
            'passenger_email'        => $fields['passenger_email'] ?: null,
            'pickup_address'         => $fields['pickup_address'],
            'dropoff_address'        => $fields['dropoff_address'],
            'vehicle_type'           => $values['vehicle_type'],
            'passenger_count'        => $values['passenger_count'],
            'luggage_count'          => $this->intOrNull($fields['luggage_count']),
            'child_seats'            => $values['child_seats'],
            'flight_number'          => null, // flights differ per date
            'notes'                  => $fields['notes'] ?: null,
            'customer_uuid'          => $customer,
            'source_order_public_id' => $source->public_id,
            'pickup_place_uuid'      => $copy['pickup_place']->uuid,
            'dropoff_place_uuid'     => $copy['dropoff_place']->uuid,
            'waypoint_place_uuids'   => $copy['waypoints']->pluck('uuid')->filter()->values()->all(),
            'created_via'            => 'ride_series',
        ];

        @set_time_limit(180);

        $created = OrderObserver::withoutPerRideNotifications(function () use ($source, $plan, $base, $copy, $seriesId, $frequency, $actions) {
            return DB::transaction(function () use ($source, $plan, $base, $copy, $seriesId, $frequency, $actions) {
                $source->updateMetaProperties([
                    'series_id'        => $seriesId,
                    'series_frequency' => $frequency,
                    'series_sequence'  => 1,
                ]);

                $orders = [];
                foreach ($plan['dates'] as $i => $at) {
                    // A source without a customer gets one contact on the first copy; reuse it for the rest.
                    if (!$base['customer_uuid'] && $orders && $orders[0]->customer_uuid) {
                        $base['customer_uuid'] = $orders[0]->customer_uuid;
                    }
                    $orders[] = $actions->createRide($base + [
                        'pickup_at_utc' => $at->copy()->utc()->toDateTimeString(),
                        'extra_meta'    => array_merge($copy['extra_meta'], [
                            'series_id'        => $seriesId,
                            'series_frequency' => $frequency,
                            'series_sequence'  => $i + 2,
                        ]),
                    ]);
                }

                return $orders;
            });
        });

        $count   = count($created);
        $label   = Str::lower(self::FREQUENCIES[$frequency]);
        $summary = "Future Limo: ride series created for {$base['passenger_name']} — {$count} " . Str::plural('ride', $count)
            . " ({$label}), " . $plan['dates'][0]->format('M j') . ' to ' . end($plan['dates'])->format('M j, Y')
            . ", from {$source->public_id}. Check the dispatch grid.";

        $this->afterBulk($summary, array_map(fn ($o) => (string) $o->uuid, $created), 'create');

        Log::info('[ride-series] created', ['series_id' => $seriesId, 'source' => $source->public_id, 'count' => $count, 'frequency' => $frequency, 'user' => $this->userUuid]);

        return [
            'ok'               => true,
            'status'           => 'created',
            'series_id'        => $seriesId,
            'count'            => $count,
            'message'          => "Created {$count} " . Str::plural('ride', $count) . " in a {$label} series ({$plan['first']} to {$plan['last']}).",
            'preview'          => $plan['preview'],
            'order_public_ids' => array_map(fn ($o) => $o->public_id, $created),
            'date'             => $plan['first'],
        ];
    }

    // ================================================================ series info / cancel / skip

    /** Future rides in the series that can still be canceled (not completed or canceled). */
    public function cancellableQuery(string $seriesId): Builder
    {
        return Order::query()
            ->where('company_uuid', $this->companyUuid)
            ->where('meta->series_id', $seriesId)
            ->where('scheduled_at', '>', Carbon::now()->utc())
            ->whereNotIn('status', self::CLOSED_STATUSES);
    }

    public function info(Order $order): array
    {
        $meta = self::seriesMeta($order);
        if (!$meta['series_id']) {
            return ['in_series' => false];
        }

        $all = Order::query()->where('company_uuid', $this->companyUuid)->where('meta->series_id', $meta['series_id']);

        return [
            'in_series'        => true,
            'series_id'        => $meta['series_id'],
            'frequency'        => $meta['series_frequency'],
            'frequency_label'  => self::FREQUENCIES[$meta['series_frequency']] ?? $meta['series_frequency'],
            'sequence'         => $meta['series_sequence'],
            'total'            => (clone $all)->count(),
            'future_count'     => $this->cancellableQuery($meta['series_id'])->count(),
            'completed_count'  => (clone $all)->where('status', 'completed')->count(),
            'can_skip'         => $this->skipProblem($order) === null,
        ];
    }

    /**
     * Cancel every future, still-open ride in the order's series. Past and completed rides are kept
     * for billing. One summary SMS; per-ride SMS/calendar suppressed.
     */
    public function cancelSeries(Order $order): array
    {
        $seriesId = self::seriesMeta($order)['series_id'];
        if (!$seriesId) {
            return ['ok' => false, 'status' => 'invalid', 'errors' => ["{$order->public_id} is not part of a ride series."]];
        }

        $rides = $this->cancellableQuery($seriesId)->orderBy('scheduled_at')->get();
        if ($rides->isEmpty()) {
            return ['ok' => true, 'status' => 'nothing', 'count' => 0, 'message' => 'There are no future rides left to cancel in this series.'];
        }

        @set_time_limit(180);

        [$canceled, $failed] = OrderObserver::withoutPerRideNotifications(function () use ($rides) {
            $canceled = [];
            $failed   = [];
            foreach ($rides as $ride) {
                try {
                    $ride->cancelWithReason('Ride series canceled');
                    $canceled[] = $ride;
                } catch (\Throwable $e) {
                    $failed[] = $ride->public_id;
                    Log::error('[ride-series] cancel failed', ['order' => $ride->public_id, 'error' => $e->getMessage()]);
                }
            }

            return [$canceled, $failed];
        });

        $count   = count($canceled);
        $name    = data_get($order->meta, 'passenger_name') ?: data_get($order, 'customer.name') ?: 'passenger';
        $summary = "Future Limo: ride series canceled for {$name} — {$count} future " . Str::plural('ride', $count) . ' canceled'
            . ($count ? ' (' . $this->localDate($canceled[0]->scheduled_at) . ' to ' . $this->localDate(end($canceled)->scheduled_at) . ')' : '')
            . '. Past and completed rides were kept.';

        if ($count) {
            $this->afterBulk($summary, array_map(fn ($o) => (string) $o->uuid, $canceled), 'update');
        }

        Log::info('[ride-series] canceled', ['series_id' => $seriesId, 'count' => $count, 'failed' => $failed, 'user' => $this->userUuid]);

        return [
            'ok'      => !$failed,
            'status'  => $failed ? 'partial' : 'canceled',
            'count'   => $count,
            'failed'  => $failed,
            'message' => "Canceled {$count} future " . Str::plural('ride', $count) . ' in this series.' . ($failed ? ' Could not cancel: ' . implode(', ', $failed) . '.' : ' Past and completed rides were kept.'),
        ];
    }

    /** Why this single occurrence can't be skipped, or null if it can. */
    public function skipProblem(Order $order): ?string
    {
        if (!self::seriesMeta($order)['series_id']) {
            return "{$order->public_id} is not part of a ride series.";
        }
        if (in_array(Str::lower((string) $order->status), self::CLOSED_STATUSES, true)) {
            return "{$order->public_id} is already {$order->status}.";
        }
        if (!$order->scheduled_at || Carbon::parse($order->scheduled_at)->lte(Carbon::now())) {
            return "{$order->public_id} has already started; only future rides can be skipped.";
        }

        return null;
    }

    /** Cancel just this occurrence (normal single-ride cancel, so the usual per-ride hooks run). */
    public function skip(Order $order): array
    {
        if ($problem = $this->skipProblem($order)) {
            return ['ok' => false, 'status' => 'invalid', 'errors' => [$problem]];
        }

        $order->cancelWithReason('Skipped (ride series)');
        Log::info('[ride-series] skipped', ['order' => $order->public_id, 'series_id' => self::seriesMeta($order)['series_id'], 'user' => $this->userUuid]);

        return ['ok' => true, 'status' => 'skipped', 'count' => 1, 'message' => "Skipped {$order->public_id} (" . $this->localDate($order->scheduled_at) . '). The rest of the series is unchanged.'];
    }

    // ================================================================ helpers

    /** One summary SMS to the dispatch team and one queued calendar sync for the whole batch. */
    protected function afterBulk(string $summary, array $orderUuids, string $mode): void
    {
        try {
            SendRideSeriesSummary::dispatch($summary);
        } catch (\Throwable $e) {
            Log::error('[ride-series] summary SMS could not be queued: ' . $e->getMessage());
        }
        try {
            SyncRideSeriesCalendar::dispatch($orderUuids, $mode);
        } catch (\Throwable $e) {
            Log::error('[ride-series] calendar sync could not be queued: ' . $e->getMessage());
        }
    }

    protected function localDate($value): string
    {
        return $value ? Carbon::parse($value)->setTimezone($this->timezone)->format('M j, Y') : '';
    }

    protected function intOrNull($value): ?int
    {
        return is_numeric($value) ? (int) $value : null;
    }
}
