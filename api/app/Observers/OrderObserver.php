<?php

namespace App\Observers;

use App\Services\Timezone\PickupTimezone;
use App\Services\WebBookingNoteFormatter;
use Fleetbase\FleetOps\Models\Order;
use Fleetbase\FleetOps\Models\Payload;
use Fleetbase\FleetOps\Models\Place;
use Fleetbase\Services\SmsService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class OrderObserver
{
    /**
     * Internal dispatch alert recipients, from DISPATCH_ALERT_PHONES: "+1XXXXXXXXXX:Name,+1YYYYYYYYYY:Name".
     * Kept out of the (public, AGPL) repo. The queue and scheduler containers have no .env, so the
     * variable must also be in their `environment:` in docker-compose.override.yml.
     *
     * @return array<string, string> E.164 phone => name
     */
    public static function dispatchRecipients(): array
    {
        $raw = (string) (config('services.dispatch.alert_phones') ?? env('DISPATCH_ALERT_PHONES', ''));
        $out = [];
        foreach (explode(',', $raw) as $entry) {
            [$phone, $name] = array_pad(array_map('trim', explode(':', $entry, 2)), 2, '');
            $digits = preg_replace('/\D+/', '', $phone);
            if (strlen($digits) === 10) {
                $digits = '1' . $digits;
            }
            if (strlen($digits) >= 11 && strlen($digits) <= 15) {
                $out['+' . $digits] = $name !== '' ? $name : 'Dispatch';
            }
        }
        if (!$out) {
            Log::error('DISPATCH_ALERT_PHONES is not set (or has no valid numbers): dispatch-team SMS will not be sent.');
        }

        return $out;
    }

    /**
     * Outbound SMS sender phone number.
     *
     * @var string
     */
    public const FROM_PHONE_NUMBER = '+18888669741';

    /**
     * True while RideSeriesService creates or cancels rides in bulk. Per-ride SMS (dispatch alert,
     * customer confirmation) and per-ride Google Calendar calls are skipped; the service sends one
     * summary SMS and queues one calendar sync for the whole batch instead.
     * Octane reuses workers, so only set it through withoutPerRideNotifications().
     */
    protected static bool $bulkSeries = false;

    /** Run $callback with per-ride notifications suppressed; always restores the previous state. */
    public static function withoutPerRideNotifications(callable $callback): mixed
    {
        $previous          = static::$bulkSeries;
        static::$bulkSeries = true;
        try {
            return $callback();
        } finally {
            static::$bulkSeries = $previous;
        }
    }

    public static function perRideNotificationsSuppressed(): bool
    {
        return static::$bulkSeries;
    }

    /**
     * Handle the Order "saving" event.
     * Prevents console updates or partial payloads from blowing away existing booking notes and metadata.
     * Normalizes passenger_count, vehicle_selection, and notes in order meta.
     *
     * @param Order $order
     * @return void
     */
    public function saving(Order $order): void
    {
        // 1. Prevent wiping out existing notes
        $origNotes = $order->getOriginal('notes');
        if (!empty($origNotes) && (empty($order->notes) || trim((string)$order->notes) === '')) {
            $reqNotes = request() ? request()->input('notes') : null;
            if ($reqNotes === null || $reqNotes === '') {
                $order->notes = $origNotes;
            }
        }

        // 2. Prevent wiping out metadata (e.g. when console sends meta: {"_index_resource": true})
        $origMeta = $order->getOriginal('meta');
        if (is_string($origMeta)) {
            $origMeta = json_decode($origMeta, true) ?? [];
        }
        $currentMeta = $order->meta ?? [];
        if (is_string($currentMeta)) {
            $currentMeta = json_decode($currentMeta, true) ?? [];
        }

        if (is_array($origMeta) && !empty($origMeta)) {
            $preserveKeys = [
                'vehicle_type', 'vehicle_selection', 'vehicle',
                'passengers', 'passenger_count', 'pax',
                'child_seats', 'seats',
                'passenger_name', 'passenger_phone', 'passenger_email',
                'source', 'source_form', 'notes', 'special_instructions', 'comments',
                'description', 'flight_number', 'sms_consent'
            ];
            foreach ($preserveKeys as $k) {
                if (isset($origMeta[$k]) && (!isset($currentMeta[$k]) || $currentMeta[$k] === null || $currentMeta[$k] === '' || $currentMeta[$k] === 'N/A')) {
                    $currentMeta[$k] = $origMeta[$k];
                }
            }
        }

        // 3. Normalize aliases in metadata
        $vehicle = $currentMeta['vehicle_selection'] ?? $currentMeta['vehicle_type'] ?? $currentMeta['vehicle'] ?? null;
        if (!empty($vehicle) && $vehicle !== 'N/A') {
            $currentMeta['vehicle_selection'] = $vehicle;
            $currentMeta['vehicle_type'] = $vehicle;
            $currentMeta['vehicle'] = $vehicle;
        }

        $pax = $currentMeta['passenger_count'] ?? $currentMeta['passengers'] ?? $currentMeta['pax'] ?? null;
        if ($pax !== null && $pax !== '' && $pax !== 'N/A') {
            $currentMeta['passenger_count'] = $pax;
            $currentMeta['passengers'] = $pax;
            $currentMeta['pax'] = $pax;
        }

        $seats = $currentMeta['child_seats'] ?? $currentMeta['seats'] ?? null;
        if ($seats !== null && $seats !== '' && $seats !== 'N/A') {
            $currentMeta['child_seats'] = $seats;
            $currentMeta['seats'] = $seats;
        }

        $notesVal = $currentMeta['notes'] ?? $currentMeta['special_instructions'] ?? $currentMeta['comments'] ?? null;
        if (empty($notesVal) && !empty($order->notes) && !str_contains($order->notes, 'PASSENGER:') && !str_contains($order->notes, 'Future Limo Dispatch')) {
            $notesVal = $order->notes;
        }
        if (!empty($notesVal)) {
            $currentMeta['notes'] = $notesVal;
            $currentMeta['special_instructions'] = $notesVal;
        }

        // 4. Pickup times are shown and edited in the pickup location's timezone.
        if ($tz = $this->resolvePickupTimezone($order, $currentMeta)) {
            $currentMeta['pickup_timezone'] = $tz;
        }

        $order->meta = $currentMeta;
    }

    /**
     * Timezone for meta.pickup_timezone, or null while the ride has no pickup yet: console orders insert
     * their payload after the order, and syncPickupTimezone() stamps those.
     */
    protected function resolvePickupTimezone(Order $order, array $meta): ?string
    {
        try {
            // Queried fresh: the loaded relation can be the pickup from before this edit.
            $payload = $order->payload_uuid ? Payload::where('uuid', $order->payload_uuid)->first() : null;
            $pickup  = $payload?->getPickupOrFirstWaypoint();
            if (!$pickup) {
                return null;
            }

            return PickupTimezone::forPlace($pickup)
                ?? PickupTimezone::valid($meta['pickup_timezone'] ?? null)
                ?? PickupTimezone::DEFAULT;
        } catch (\Throwable $e) {
            Log::warning('Failed to resolve pickup timezone: ' . $e->getMessage(), ['order_id' => $order->public_id ?? $order->uuid]);

            return null;
        }
    }

    /** Payload saved (created after its order, or its pickup changed): restamp the ride, without events. */
    public function syncPickupTimezone(Payload $payload): void
    {
        try {
            if (!$payload->wasRecentlyCreated && !$payload->wasChanged('pickup_uuid')) {
                return;
            }
            $order = Order::where('payload_uuid', $payload->uuid)->first();
            if (!$order) {
                return;
            }
            $meta = $order->meta ?? [];
            $meta = is_string($meta) ? (json_decode($meta, true) ?? []) : (array) $meta;
            $tz   = $this->resolvePickupTimezone($order, $meta);
            if ($tz && ($meta['pickup_timezone'] ?? null) !== $tz) {
                $order->updateQuietly(['meta' => array_merge($meta, ['pickup_timezone' => $tz])]);
                $order->invalidateApiCache();
                $this->invalidateLiveCache();
            }
        } catch (\Throwable $e) {
            Log::warning('Failed to sync pickup timezone: ' . $e->getMessage(), ['payload' => $payload->uuid]);
        }
    }

    /**
     * Handle the Order "created" event.
     *
     * @param Order $order
     * @return void
     */
    public function created(Order $order): void
    {
        $this->relabelCreatedActivity($order);

        try {
            WebBookingNoteFormatter::formatAndSave($order);
        } catch (\Throwable $e) {
            Log::error('Failed to format web booking note for order: ' . $e->getMessage(), [
                'order_id'  => $order->public_id ?? $order->uuid,
                'exception' => $e,
            ]);
        }

        $this->invalidateLiveCache();

        // Ride series: the batch gets one summary SMS and one queued calendar sync instead.
        if (static::$bulkSeries) {
            return;
        }

        try {
            if (class_exists(\App\Services\GoogleCalendarService::class)) {
                app(\App\Services\GoogleCalendarService::class)->createEvent($order);
            }
        } catch (\Throwable $e) {
            Log::error('Failed to sync order to Google Calendar on create: ' . $e->getMessage(), [
                'order_id'  => $order->public_id ?? $order->uuid,
                'exception' => $e,
            ]);
        }

        // 1. Dispatch Team Alert — deferred: console orders insert payload/places after Order::create
        $this->queueDispatchAlerts($order);

        // 2. Customer Booking Confirmation. Not for A2A partner requests: the phone number comes from
        //    a third-party agent, and the request is only a quote until dispatch confirms it.
        if (static::metaValue($order, 'created_via') !== 'a2a') {
            $this->sendCustomerConfirmation($order);
        }
    }

    protected static function metaValue(Order $order, string $key): mixed
    {
        $meta = $order->meta ?? [];
        if (is_string($meta)) {
            $meta = json_decode($meta, true) ?? [];
        }

        return is_array($meta) ? data_get($meta, $key) : null;
    }

    /**
     * Fleet-Ops' HasTrackingNumber listener (which runs before this observer) logs the first
     * activity as Str::title("{type} created") = "Order Created" / "New order created.".
     * Relabel that one row as "Ride Created" / "Ride booked."; the code stays "created" so the
     * flow is unchanged. Existing rows were backfilled the same way on 2026-12-12.
     */
    protected function relabelCreatedActivity(Order $order): void
    {
        try {
            DB::table('tracking_statuses')
                ->whereIn('tracking_number_uuid', DB::table('tracking_numbers')->select('uuid')->where('owner_uuid', $order->uuid))
                ->where('code', 'created')
                ->where('status', 'Order Created')
                ->update(['status' => 'Ride Created', 'details' => 'Ride booked.']);
        } catch (\Throwable $e) {
            Log::warning('Failed to relabel created activity: ' . $e->getMessage(), ['order_id' => $order->public_id ?? $order->uuid]);
        }
    }

    /**
     * Seconds to wait before building the dispatch SMS, so every create flow has
     * finished persisting payload, places, customer and meta.
     */
    public const DISPATCH_ALERT_DELAY_SECONDS = 15;

    /**
     * Queue the dispatch-team SMS after the surrounding transaction commits.
     * Falls back to an immediate send if the queue is unavailable.
     *
     * @param Order $order
     * @return void
     */
    public function queueDispatchAlerts(Order $order): void
    {
        try {
            \App\Jobs\SendOrderDispatchAlert::dispatch((string) $order->uuid)
                ->afterCommit()
                ->delay(now()->addSeconds(self::DISPATCH_ALERT_DELAY_SECONDS));
        } catch (\Throwable $e) {
            Log::error('Failed to queue order SMS dispatch alert; sending inline: ' . $e->getMessage(), [
                'order_id' => $order->public_id ?? $order->uuid,
            ]);
            $this->sendDispatchAlerts($order);
        }
    }

    /**
     * Build the compact dispatch-team SMS body. Missing fields are omitted, never fatal.
     *
     * @param Order $order
     * @return string
     */
    public function buildDispatchAlertMessage(Order $order): string
    {
        $clean = function ($v): ?string {
            if (is_array($v) || is_object($v) || $v === null) {
                return null;
            }
            $v = trim(preg_replace('/\s+/', ' ', (string) $v));
            return ($v === '' || in_array(strtolower($v), ['n/a', 'na', 'none', 'null', 'undefined', '0'], true)) ? null : $v;
        };
        $safe = function (callable $fn) {
            try {
                return $fn();
            } catch (\Throwable $e) {
                return null;
            }
        };

        $meta = $order->meta ?? [];
        if (is_string($meta)) {
            $meta = json_decode($meta, true) ?? [];
        }
        $meta = is_array($meta) ? $meta : [];
        $m = function (array $keys) use ($meta, $clean): ?string {
            foreach ($keys as $k) {
                if (($v = $clean(data_get($meta, $k))) !== null) {
                    return $v;
                }
            }
            return null;
        };

        $customer = $safe(fn () => $order->customer);

        // When — scheduled_at is stored in UTC (app timezone); show the pickup's local time, with its zone
        $when = $safe(function () use ($order, $meta) {
            $raw = $order->scheduled_at ?? $order->time_window_start;
            return $raw ? \Carbon\Carbon::parse($raw, 'UTC')->setTimezone(PickupTimezone::valid($meta['pickup_timezone'] ?? null) ?? PickupTimezone::DEFAULT)->format('D n/j g:iA T') : null;
        });

        $name  = $clean($customer?->name) ?? $m(['passenger_name', 'customer_name', 'customer.name', 'name']);
        $phone = $clean($customer?->phone) ?? $m(['passenger_phone', 'customer_phone', 'customer.phone', 'phone']);
        $email = $clean($customer?->email) ?? $m(['passenger_email', 'customer_email', 'customer.email', 'email']);
        $car   = $m(['vehicle_selection', 'vehicle_type', 'vehicle']);
        $pax   = $m(['passenger_count', 'passengers', 'pax']);
        $seats = $m(['child_seats', 'seats']);

        $place = function (string $rel) use ($order, $safe, $clean): ?string {
            return $safe(function () use ($order, $rel, $clean) {
                $p = $order->payload?->{$rel};
                if (!$p) {
                    return null;
                }
                $addr = $clean($p->address ?? null)
                    ?? $clean(implode(', ', array_filter([$p->street1 ?? null, $p->city ?? null, $p->province ?? null])));
                // Portal place names are "<passenger> (Pickup)"; only use a name that isn't that label
                $name = $clean($p->name ?? null);
                if (!$addr && $name && !preg_match('/\((pickup|dropoff)\)\s*$/i', $name)) {
                    $addr = $name;
                }
                if (!$addr) {
                    return null;
                }
                // Drop portal labels/country padding; keep GSM-7 ("...", not "…") so segments stay 160 chars
                $addr = preg_replace('/^(pickup|dropoff)(\s+(location|destination|address))?\s*[-:]\s*/i', '', $addr);
                $addr = preg_replace('/,\s*(united states|usa|us)\s*$/i', '', $addr);
                return mb_strimwidth(trim($addr), 0, 70, '...');
            });
        };
        $from = $place('pickup');
        $to   = $place('dropoff');

        $orderId = $order->public_id ?? $order->internal_id ?? $order->uuid;
        $partner = data_get($meta, 'a2a.partner') ?? 'partner';
        $team    = (bool) data_get($meta, 'a2a.internal'); // our own team through MCP: a booking, not a quote request
        $phone   = strcasecmp((string) $phone, 'TBD') === 0 ? null : $phone;
        $header  = match (true) {
            $team                                    => "NEW RIDE BOOKED {$orderId} via {$partner}",
            data_get($meta, 'created_via') === 'a2a' => "A2A QUOTE REQUEST {$orderId} via {$partner} - quote needed",
            default                                  => "NEW BOOKING {$orderId}",
        };
        $lines = array_filter([
            $header,
            $when ? "When: {$when}" : null,
            $name ? "Name: {$name}" : null,
            $phone ? "Tel: {$phone}" : null,
            $email ? "Email: {$email}" : null,
            implode(' | ', array_filter([
                $car ? ($team ? 'Veh' : 'Car') . ": {$car}" : null,
                $pax ? "Pax: {$pax}" : null,
                $seats ? "Seats: {$seats}" : null,
            ])) ?: null,
            $from ? "PU: {$from}" : null,
            $to ? "DO: {$to}" : null,
        ]);

        return implode("\n", $lines);
    }

    /**
     * Send internal dispatch alert SMS to dispatch team members.
     * Each transmission is isolated in its own try/catch block.
     *
     * @param Order $order
     * @return void
     */
    public function sendDispatchAlerts(Order $order): void
    {
        $orderId = $order->public_id ?? $order->internal_id ?? $order->uuid;
        try {
            $message = $this->buildDispatchAlertMessage($order);
        } catch (\Throwable $e) {
            Log::error('Failed to build order SMS dispatch alert; using generic text: ' . $e->getMessage(), ['order_id' => $orderId]);
            $message = "Future Limo Alert: new booking {$orderId}. Check the dispatch console.";
        }

        foreach (self::dispatchRecipients() as $phone => $name) {
            try {
                $sms = app(SmsService::class);
                $sms->send($phone, $message, [
                    'from' => self::FROM_PHONE_NUMBER,
                ]);
                Log::info("Order SMS dispatch alert sent to {$name} ({$phone})", [
                    'order_id' => $orderId,
                ]);
            } catch (\Throwable $e) {
                Log::error("Order SMS dispatch alert failed to {$name} ({$phone}): " . $e->getMessage(), [
                    'order_id'  => $orderId,
                    'exception' => $e,
                ]);
            }
        }
    }

    /**
     * Send customer booking confirmation acknowledgment SMS.
     * Wrapped in its own try/catch block so delivery errors do not block order creation.
     *
     * @param Order $order
     * @return void
     */
    public function sendCustomerConfirmation(Order $order): void
    {
        $orderId = $order->public_id ?? $order->internal_id ?? $order->uuid;

        try {
            $rawPhone = $this->resolveCustomerPhone($order);
            $customerPhone = $this->sanitizePhoneNumber($rawPhone);

            if (!$customerPhone) {
                Log::info('No valid customer phone number resolved; skipping customer booking confirmation SMS', [
                    'order_id'  => $orderId,
                    'raw_phone' => $rawPhone,
                ]);
                return;
            }

            $firstName = $this->resolveCustomerFirstName($order);
            $message = "Hello {$firstName}, thank you for choosing Future Limo! We have received your booking request (Order #{$orderId}). Our dispatch team will call you shortly to confirm your details. Reply HELP for help or STOP to unsubscribe.";

            $sms = app(SmsService::class);
            $sms->send($customerPhone, $message, [
                'from' => self::FROM_PHONE_NUMBER,
            ]);

            Log::info("Customer booking confirmation SMS sent to {$customerPhone}", [
                'order_id'   => $orderId,
                'first_name' => $firstName,
            ]);
        } catch (\Throwable $e) {
            Log::error('Customer booking confirmation SMS failed: ' . $e->getMessage(), [
                'order_id'  => $orderId,
                'exception' => $e,
            ]);
        }
    }

    /**
     * Resolve the client/customer phone number from the order.
     * Checks $order->customer->phone, pickup place phone, and order metadata.
     *
     * @param Order $order
     * @return string|null
     */
    public function resolveCustomerPhone(Order $order): ?string
    {
        // 1. Check $order->customer->phone
        if ($order->customer_uuid && (!$order->relationLoaded('customer') || $order->customer === null)) {
            try {
                $order->load('customer');
            } catch (\Throwable $e) {
                // Ignore relation load failure
            }
        }

        $phone = $order->customer?->phone ?? $order->customer_phone;
        if (!empty($phone) && !in_array(strtolower(trim($phone)), ['n/a', 'none', 'null', 'undefined'], true)) {
            return trim($phone);
        }

        // 2. Check pickup place phone
        if (!$order->relationLoaded('payload')) {
            try {
                $order->loadMissing('payload.pickup');
            } catch (\Throwable $e) {
                // Ignore relation load failure
            }
        }

        $pickupPhone = $order->payload?->pickup?->phone;
        if (!empty($pickupPhone) && !in_array(strtolower(trim($pickupPhone)), ['n/a', 'none', 'null', 'undefined'], true)) {
            return trim($pickupPhone);
        }

        if (!empty($order->pickup_uuid)) {
            try {
                $pickupPlace = Place::where('uuid', $order->pickup_uuid)->first();
                if ($pickupPlace && !empty($pickupPlace->phone) && !in_array(strtolower(trim($pickupPlace->phone)), ['n/a', 'none', 'null', 'undefined'], true)) {
                    return trim($pickupPlace->phone);
                }
            } catch (\Throwable $e) {
                // Ignore place query failure
            }
        }

        // 3. Fallback to order metadata
        $meta = $order->meta ?? [];
        if (is_string($meta)) {
            $meta = json_decode($meta, true) ?? [];
        }

        $metaPhone = data_get($meta, 'passenger_phone') 
            ?? data_get($meta, 'customer_phone') 
            ?? data_get($meta, 'customer.phone') 
            ?? data_get($meta, 'phone');

        if (!empty($metaPhone) && !in_array(strtolower(trim($metaPhone)), ['n/a', 'none', 'null', 'undefined'], true)) {
            return trim($metaPhone);
        }

        return null;
    }

    /**
     * Resolve customer first name for greeting personalization.
     *
     * @param Order $order
     * @return string
     */
    public function resolveCustomerFirstName(Order $order): string
    {
        $fullName = null;

        // 1. From customer relation or accessor
        if ($order->customer_uuid && (!$order->relationLoaded('customer') || $order->customer === null)) {
            try {
                $order->load('customer');
            } catch (\Throwable $e) {
                // Ignore relation load failure
            }
        }

        if ($order->customer && !empty($order->customer->name)) {
            $fullName = $order->customer->name;
        } elseif (!empty($order->customer_name)) {
            $fullName = $order->customer_name;
        }

        // 2. From metadata
        if (empty($fullName) || in_array(strtolower(trim($fullName)), ['n/a', 'none', 'null', 'undefined'], true)) {
            $meta = $order->meta ?? [];
            if (is_string($meta)) {
                $meta = json_decode($meta, true) ?? [];
            }
            $fullName = data_get($meta, 'passenger_name') 
                ?? data_get($meta, 'customer_name') 
                ?? data_get($meta, 'customer.name') 
                ?? data_get($meta, 'name');
        }

        // 3. From pickup place name (if not a generic label)
        if (empty($fullName) || in_array(strtolower(trim($fullName)), ['n/a', 'none', 'null', 'undefined'], true)) {
            $pickup = $order->payload?->pickup;
            if ($pickup && !empty($pickup->name)) {
                $extracted = trim(explode(' (', $pickup->name)[0]);
                if (!preg_match('/^(pickup|dropoff)/i', $extracted)) {
                    $fullName = $extracted;
                }
            }
        }

        if (!empty($fullName) && !in_array(strtolower(trim($fullName)), ['n/a', 'none', 'null', 'undefined'], true)) {
            $parts = preg_split('/\s+/', trim($fullName));
            if (!empty($parts[0])) {
                $honorifics = ['mr', 'mr.', 'mrs', 'mrs.', 'ms', 'ms.', 'miss', 'dr', 'dr.', 'prof', 'prof.'];
                if (in_array(strtolower($parts[0]), $honorifics, true) && !empty($parts[1])) {
                    return $parts[1];
                }
                return $parts[0];
            }
        }

        return 'there';
    }

    /**
     * Sanitize phone numbers to standard E.164 format (+1XXXXXXXXXX).
     *
     * @param string|null $phone
     * @return string|null
     */
    public function sanitizePhoneNumber(?string $phone): ?string
    {
        if (empty($phone) || in_array(strtolower(trim($phone)), ['n/a', 'none', 'null', 'undefined'], true)) {
            return null;
        }

        $digits = preg_replace('/\D+/', '', $phone);

        // 10-digit US number (e.g. 2125550100)
        if (strlen($digits) === 10) {
            return '+1' . $digits;
        }

        // 11-digit US number starting with 1 (e.g. 12125550100)
        if (strlen($digits) === 11 && str_starts_with($digits, '1')) {
            return '+' . $digits;
        }

        // If explicitly formatted as international E.164 (+ followed by 10-15 digits)
        if (str_starts_with(trim($phone), '+') && strlen($digits) >= 10 && strlen($digits) <= 15) {
            return '+' . $digits;
        }

        return null;
    }

    /**
     * Handle the Order "updated" event.
     *
     * @param Order $order
     * @return void
     */
    public function updated(Order $order): void
    {
        if (static::$bulkSeries) {
            $this->invalidateLiveCache(); // calendar is synced once for the batch
            return;
        }

        try {
            if (class_exists(\App\Services\GoogleCalendarService::class)) {
                app(\App\Services\GoogleCalendarService::class)->updateEvent($order);
            }
        } catch (\Throwable $e) {
            Log::error('Failed to sync order to Google Calendar on update: ' . $e->getMessage(), [
                'order_id'  => $order->public_id ?? $order->uuid,
                'exception' => $e,
            ]);
        }

        $this->invalidateLiveCache();
    }

    /**
     * Handle the Order "deleted" event.
     *
     * @param Order $order
     * @return void
     */
    public function deleted(Order $order): void
    {
        try {
            $this->cleanupOrderPlaces($order);
        } catch (\Throwable $e) {
            Log::error('Failed to clean up places on order delete: ' . $e->getMessage(), [
                'order_id'  => $order->public_id ?? $order->uuid,
                'exception' => $e,
            ]);
        }

        $this->invalidateLiveCache();
    }

    /**
     * Invalidate all live map caches when orders are created, updated, or deleted.
     */
    protected function invalidateLiveCache(): void
    {
        try {
            if (class_exists(\Fleetbase\FleetOps\Support\LiveCacheService::class)) {
                \Fleetbase\FleetOps\Support\LiveCacheService::invalidateMultiple(['orders', 'routes', 'coordinates', 'places']);
            }
        } catch (\Throwable $e) {
            Log::warning('Failed to invalidate live cache: ' . $e->getMessage());
        }
    }

    /**
     * Soft-delete ad-hoc places tied to a deleted order if they are not reusable landmarks
     * or referenced by any other active (non-deleted) order.
     *
     * @param Order $order
     * @return void
     */
    protected function cleanupOrderPlaces(Order $order): void
    {
        $payload = $order->payload;
        if (!$payload) {
            return;
        }

        $placeUuids = array_filter([
            $payload->pickup_uuid,
            $payload->dropoff_uuid,
            $payload->return_uuid,
        ]);

        if (empty($placeUuids)) {
            return;
        }

        foreach ($placeUuids as $placeUuid) {
            // Check if place is a reusable landmark / contact / vendor / company / asset
            $isReusable = \Illuminate\Support\Facades\DB::table('places')
                ->where('uuid', $placeUuid)
                ->where(function ($q) use ($placeUuid) {
                    $q->whereNotNull('owner_uuid')
                        ->orWhereExists(function ($sub) use ($placeUuid) {
                            $sub->selectRaw(1)->from('companies')->where('place_uuid', $placeUuid);
                        })
                        ->orWhereExists(function ($sub) use ($placeUuid) {
                            $sub->selectRaw(1)->from('contacts')->where('place_uuid', $placeUuid);
                        })
                        ->orWhereExists(function ($sub) use ($placeUuid) {
                            $sub->selectRaw(1)->from('vendors')->where('place_uuid', $placeUuid);
                        })
                        ->orWhereExists(function ($sub) use ($placeUuid) {
                            $sub->selectRaw(1)->from('assets')->where('current_place_uuid', $placeUuid);
                        });
                })
                ->exists();

            if ($isReusable) {
                continue;
            }

            // Check if place is referenced by any other active (non-deleted) order
            $isUsedByOtherActiveOrder = \Illuminate\Support\Facades\DB::table('orders')
                ->join('payloads', 'orders.payload_uuid', '=', 'payloads.uuid')
                ->where('orders.uuid', '!=', $order->uuid)
                ->whereNull('orders.deleted_at')
                ->whereRaw('(payloads.pickup_uuid = ? OR payloads.dropoff_uuid = ? OR payloads.return_uuid = ?)', [$placeUuid, $placeUuid, $placeUuid])
                ->exists();

            if ($isUsedByOtherActiveOrder) {
                continue;
            }

            // Soft-delete the place
            \Fleetbase\FleetOps\Models\Place::where('uuid', $placeUuid)->delete();
        }
    }
}
