<?php

namespace App\Services\A2A;

use App\Models\A2ATask;
use App\Observers\OrderObserver;
use App\Services\AiDispatch\DispatchActions;
use App\Services\Timezone\PickupTimezone;
use Carbon\Carbon;
use Fleetbase\FleetOps\Models\Contact;
use Fleetbase\FleetOps\Models\Order;
use Fleetbase\FleetOps\Models\OrderConfig;
use Fleetbase\Models\Company;
use Fleetbase\Services\SmsService;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * A2A trip-quote requests ↔ Fleetbase orders.
 *
 * Orders go through DispatchActions::createRide() (the AI-assistant / Ride Series path), so
 * OrderObserver::created runs as usual: notes block, Google Calendar event, queued dispatch-team SMS.
 * The customer confirmation SMS is skipped for created_via=a2a (see OrderObserver::created):
 * a partner agent must not be able to make us text arbitrary numbers.
 *
 * Order meta.a2a = {task_id, partner, quote_status, sandbox?, quote?, canceled_by_partner?, canceled_at?}.
 */
class A2ABookingService
{
    /** Partner name whose requests are created with every notification suppressed (scripts/test_a2a.sh). */
    public const SANDBOX_PARTNER = 'sandbox';

    /** Shown as the phone on a team ride entered without one. */
    public const TBD = 'TBD';

    public const DEFAULT_COMPANY_UUID = '8bc611a7-0601-49a6-8f11-062b7946c3d8'; // Future Limo

    public function __construct(protected A2ABookingPolicy $policy)
    {
    }

    // ------------------------------------------------------------------ config

    /**
     * Partner keys from A2A_API_KEYS ("partner:key,partner2:key2"). The repo's config/services.php
     * has `a2a.api_keys`, but production runs the image's config files (only api/app is mounted),
     * so env() is the fallback; config is not cached in production.
     *
     * @return array<string, string> partner => key
     */
    public static function partnerKeys(): array
    {
        return self::parseKeys((string) (config('services.a2a.api_keys') ?? env('A2A_API_KEYS', '')));
    }

    /** Internal team keys for POST /mcp, from MCP_DISPATCH_KEYS ("tom:key,mike:key"). Same format and rules. */
    public static function dispatchKeys(): array
    {
        return self::parseKeys((string) (config('services.mcp.dispatch_keys') ?? env('MCP_DISPATCH_KEYS', '')));
    }

    protected static function parseKeys(string $raw): array
    {
        $out = [];
        foreach (explode(',', $raw) as $pair) {
            $pair = trim($pair);
            $pos  = strpos($pair, ':');
            if ($pos === false) {
                continue;
            }
            $name = trim(substr($pair, 0, $pos));
            $key  = trim(substr($pair, $pos + 1));
            if ($name !== '' && strlen($key) >= 24) { // refuse short keys outright
                $out[$name] = $key;
            }
        }

        return $out;
    }

    public static function companyUuid(): string
    {
        return (string) (config('services.a2a.company_uuid') ?? env('A2A_COMPANY_UUID') ?: self::DEFAULT_COMPANY_UUID);
    }

    public static function publicUrl(): string
    {
        return rtrim((string) (config('services.a2a.public_url') ?? env('A2A_PUBLIC_URL') ?: 'https://console.futurelimo.website'), '/');
    }

    public function timezone(): string
    {
        $tz = Company::where('uuid', self::companyUuid())->value('timezone');

        return $tz && in_array($tz, timezone_identifiers_list(), true) ? $tz : 'America/New_York';
    }

    public static function isSandbox(string $partner): bool
    {
        return $partner === self::SANDBOX_PARTNER;
    }

    /** A pickup time without an offset means the local time where the pickup is, not the company's or the caller's. */
    public function pickupTimezone(TripRequest $trip): string
    {
        return PickupTimezone::forAddress($trip->str('pickup_location'));
    }

    // ------------------------------------------------------------------ SendMessage

    /**
     * Handle one A2A message. $task is set when the message continues an input-required task.
     * $internal: one of our own team (MCP_DISPATCH_KEYS). Optional details may be missing:
     * passengers default to 1, child seats to 0, and the rest stays blank.
     */
    public function submit(string $partner, array $message, ?A2ATask $task = null, bool $internal = false): A2ATask
    {
        $incoming = TripRequest::fromParts((array) ($message['parts'] ?? []));

        if ($task) {
            $stored = (array) $task->request_payload;
            $trip   = TripRequest::fromStored((array) ($stored['trip'] ?? []))->mergedWith($incoming);
        } else {
            $stored = [];
            $trip   = $incoming;
            $task   = new A2ATask([
                'id'          => (string) Str::uuid(),
                'context_id'  => $message['contextId'] ?? (string) Str::uuid(),
                'caller_name' => $partner,
                'status'      => A2ATask::SUBMITTED,
            ]);
        }

        $tz = $this->pickupTimezone($trip);

        $stored['trip']          = $trip->toStored();
        $stored['message_ids']   = array_values(array_unique(array_filter([...(array) ($stored['message_ids'] ?? []), $message['messageId'] ?? null])));
        $stored['messages']      = array_slice([...(array) ($stored['messages'] ?? []), $message], -10);
        $task->request_payload   = $stored;

        // 1. Enough to quote?
        if ($problems = $trip->problems($tz, !$internal)) {
            $task->status         = A2ATask::INPUT_REQUIRED;
            $task->status_message = 'To prepare a quote, Future Limo needs: ' . implode(' ', $problems)
                . ' Reply with a message on this taskId (a DataPart is best).';
            $task->save();

            return $task;
        }

        // 2. Business rules (Phase 2 hooks; the default policy accepts everything).
        foreach ([$this->policy->validateServiceArea($trip), $this->policy->checkMinimums($trip)] as $reason) {
            if ($reason !== null) {
                $task->status         = A2ATask::REJECTED;
                $task->status_message = "Future Limo can't take this request: {$reason}";
                $task->save();

                return $task;
            }
        }

        // 3. Record the task, then the order (so a failed order still leaves a traceable task).
        $task->status         = A2ATask::SUBMITTED;
        $task->status_message = 'Creating the request for dispatch.';
        $task->save();

        try {
            $order = $this->createOrder($partner, $task, $trip, $tz, $internal);
        } catch (\Throwable $e) {
            Log::error('[a2a] order creation failed', ['task' => $task->id, 'partner' => $partner, 'error' => $e->getMessage()]);
            $task->status         = A2ATask::FAILED;
            $task->status_message = 'Future Limo could not record this request due to an internal error. Please call dispatch or try again later.';
            $task->save();

            return $task;
        }

        $task->fleetbase_order_uuid = $order->uuid;
        $task->status_message       = "Thank you. Future Limo dispatch is reviewing availability for {$trip->summary($tz)} and preparing a custom quote. "
            . "Quotes are reviewed by a dispatcher and returned asynchronously: call GetTask with this task id to check for the quote. Reference {$order->public_id}.";
        $task->save();

        // 4. Automated rate (Phase 2 hook): completes the task immediately when the policy quotes.
        if ($auto = $this->policy->quote($trip)) {
            $this->applyQuote($order, $task, (int) $auto['amount_cents'], (string) ($auto['currency'] ?? 'USD'), $auto['note'] ?? null, 'auto');
        }

        return $task;
    }

    /** Earlier task this partner already created from the same messageId (client retry), if any. */
    public function findByMessageId(string $partner, ?string $messageId): ?A2ATask
    {
        if (!$messageId) {
            return null;
        }

        return A2ATask::where('caller_name', $partner)
            ->whereJsonContains('request_payload->message_ids', $messageId)
            ->first();
    }

    protected function createOrder(string $partner, A2ATask $task, TripRequest $trip, string $tz, bool $internal = false): Order
    {
        $companyUuid = self::companyUuid();
        $company     = Company::where('uuid', $companyUuid)->firstOrFail();
        // Pass the company explicitly: there is no console session here, and resolveFromIdentifier()
        // without one would match any company's "transport" config.
        $orderConfig = OrderConfig::resolveFromIdentifier(['transport'], $company);
        if (!$orderConfig || $orderConfig->company_uuid !== $companyUuid) {
            throw new \RuntimeException('No transport order config for the A2A company.');
        }

        $sandbox = self::isSandbox($partner);
        $phone   = $trip->phone();
        $email   = $trip->email();
        $hourly  = $trip->isHourly();
        $hours   = $trip->hours();
        $name    = $trip->str('passenger_name', 120) ?: 'Guest via ' . Str::limit($partner, 60, '');

        // Same text the website form puts in flight_number ("Delta 561"); a bare code is tidied ("ua 12" → "UA12").
        $flight = $trip->str('flight_number', 120);
        if (preg_match('/^([A-Z]{2,3}|[A-Z]\d|\d[A-Z])\s*\d{1,4}$/i', $flight)) {
            $flight = Str::upper(preg_replace('/\s+/', '', $flight));
        }

        $vehicle    = $trip->str('vehicle_preference', 80) ?: null;
        $passengers = $trip->int('passenger_count');
        $childSeats = $trip->int('child_seats');
        if ($internal) {
            // Our own team entering a ride: plain defaults, nothing flagged. A vehicle left out stays blank.
            $passengers ??= 1;
            $childSeats ??= 0;
        }
        // Contact details we could not use as a phone/email are kept as typed instead of being lost.
        $typedPhone = $internal && !$phone ? $trip->str('contact_phone', 40) : '';
        $typedEmail = $internal && !$email ? $trip->str('contact_email', 120) : '';

        $notes = implode("\n", array_filter([
            // Team rides read like a website booking; the task id and quote status are in meta.a2a.
            $internal ? null : ($sandbox ? '[A2A SANDBOX TEST - ignore] ' : '') . "A2A QUOTE REQUEST via {$partner}. Quote pending: set it with the A2A quote action. Task {$task->id}.",
            $hourly ? 'HOURLY SERVICE: ' . rtrim(rtrim(number_format($hours, 1), '0'), '.') . ' hours (drop-off as directed).' : null,
            $flight !== '' ? "Flight: {$flight}" : null,
            $trip->str('notes', 500) ?: null,
            $trip->text !== '' ? 'Partner message: ' . Str::limit(preg_replace('/\s+/u', ' ', strip_tags($trip->text)), 400) : null,
            $typedPhone !== '' ? "Phone given: {$typedPhone}" : null,
            $typedEmail !== '' ? "Email given: {$typedEmail}" : null,
        ]));

        $params = [
            'passenger_name'  => $name,
            'passenger_phone' => $phone,
            // Shown on the ride only. The customer record keeps no phone: ride formatting matches
            // customers by phone, so a stored "TBD" would merge unrelated passengers.
            'passenger_phone_label' => $internal && !$phone ? self::TBD : null,
            'passenger_email' => $email,
            'pickup_at_utc'   => $trip->pickupAt($tz)->copy()->utc()->toDateTimeString(),
            'pickup_address'  => $trip->str('pickup_location'),
            // Hourly: no fixed drop-off; FleetOps needs one, so the pickup doubles as the drop-off.
            'dropoff_address' => $hourly ? $trip->str('pickup_location') : $trip->str('dropoff_location'),
            'vehicle_type'    => $vehicle,
            'passenger_count' => $passengers,
            'luggage_count'   => $trip->int('luggage_count'),
            'flight_number'   => $flight ?: null,
            'notes'           => Str::limit($notes, 1200, ''),
            'child_seats'     => $childSeats,
            'customer_uuid'   => $this->findCustomer($companyUuid, $phone, $email)?->uuid,
            'created_via'     => 'a2a',
            'extra_meta'      => array_filter([
                'source'        => "A2A: {$partner}",
                'pickup_timezone' => $tz,
                'service_type'  => $hourly ? 'hourly' : 'transfer',
                'hourly_hours'  => $hourly ? $hours : null,
                'a2a'           => array_filter([
                    'task_id'      => $task->id,
                    'partner'      => $partner,
                    'internal'     => $internal ?: null, // booked by our own team (MCP_DISPATCH_KEYS)
                    'quote_status' => 'pending',
                    'sandbox'      => $sandbox ?: null,
                ]),
            ], fn ($v) => $v !== null),
        ];

        $actions = new DispatchActions($companyUuid, '', $tz);
        $create  = fn () => $actions->createRide($params, $orderConfig);

        // Sandbox: same code path, but no SMS and no Google Calendar event.
        return $sandbox ? OrderObserver::withoutPerRideNotifications($create) : $create();
    }

    protected function findCustomer(string $companyUuid, ?string $phone, ?string $email): ?Contact
    {
        if (!$phone && !$email) {
            return null;
        }

        return Contact::where('company_uuid', $companyUuid)
            ->where('type', 'customer')
            ->where(function ($q) use ($phone, $email) {
                if ($email) {
                    $q->orWhere('email', $email);
                }
                if ($phone) {
                    $q->orWhere('phone', $phone);
                }
            })
            ->first();
    }

    // ------------------------------------------------------------------ GetTask

    /** Pull the latest dispatch outcome from the linked order into the task. */
    public function refresh(A2ATask $task): A2ATask
    {
        if ($task->isTerminal() || !$task->fleetbase_order_uuid) {
            return $task;
        }

        $order = $this->order($task);
        if (!$order) {
            $task->status         = A2ATask::REJECTED;
            $task->status_message = 'This request was withdrawn by Future Limo dispatch.';
        } else {
            $meta  = $this->meta($order);
            $quote = data_get($meta, 'a2a.quote');
            if (is_array($quote) && isset($quote['amount_cents'])) {
                $this->fillQuote($task, $order, $quote);
            } elseif ($order->status === 'canceled') {
                $task->status         = A2ATask::REJECTED;
                $task->status_message = "Future Limo dispatch could not accommodate this request (reference {$order->public_id}).";
            } elseif ($order->status !== 'created' && $task->status === A2ATask::SUBMITTED) {
                $task->status         = A2ATask::WORKING;
                $task->status_message = "Future Limo dispatch is working on this request (reference {$order->public_id}); the quote will follow.";
            }
        }

        if ($task->isDirty()) {
            $task->save();
        }

        return $task;
    }

    // ------------------------------------------------------------------ CancelTask

    /**
     * Mark the task canceled and flag the order. The order's status is NOT changed (it may already
     * have a driver); dispatch is texted instead. Sandbox orders are canceled outright.
     */
    public function cancel(A2ATask $task): A2ATask
    {
        $task->status         = A2ATask::CANCELED;
        $task->status_message = 'Canceled at the partner\'s request. Future Limo dispatch has been notified.';
        $task->save();

        $order = $this->order($task);
        if (!$order) {
            return $task;
        }

        $sandbox = self::isSandbox($task->caller_name);
        $now     = Carbon::now($this->timezone());
        $meta    = $this->meta($order);
        data_set($meta, 'a2a.canceled_by_partner', true);
        data_set($meta, 'a2a.canceled_at', $now->toIso8601String());
        data_set($meta, 'a2a.quote_status', 'canceled');

        $line  = "[A2A] {$task->caller_name} CANCELED this quote request on " . $now->format('M j g:i A T') . '. Confirm with the client before dispatching.';
        $attrs = ['meta' => $meta, 'notes' => trim(($order->notes ?? '') . "\n\n" . $line)];
        if ($sandbox) {
            $attrs['status'] = 'canceled';
        }
        $this->saveOrderQuietly($order, $attrs);

        if (!$sandbox) {
            $this->textDispatch("Future Limo A2A: {$task->caller_name} CANCELED quote request {$order->public_id}. Check it before dispatching.");
        }

        return $task;
    }

    // ------------------------------------------------------------------ quote (dispatch)

    /** Dispatcher sets (or corrects) the quote; GetTask then returns it as a COMPLETED task. */
    public function applyQuote(Order $order, A2ATask $task, int $amountCents, string $currency, ?string $note, ?string $by): A2ATask
    {
        $quote = array_filter([
            'amount_cents' => $amountCents,
            'currency'     => Str::upper($currency),
            'note'         => $note !== null && trim($note) !== '' ? Str::limit(trim($note), 500, '') : null,
            'quoted_at'    => Carbon::now()->toIso8601String(),
            'quoted_by'    => $by,
        ], fn ($v) => $v !== null);

        $meta = $this->meta($order);
        data_set($meta, 'a2a.quote', $quote);
        data_set($meta, 'a2a.quote_status', 'quoted');
        $this->saveOrderQuietly($order, ['meta' => $meta]);

        $this->fillQuote($task, $order, $quote);
        $task->save();

        return $task;
    }

    protected function fillQuote(A2ATask $task, Order $order, array $quote): void
    {
        $task->status              = A2ATask::COMPLETED;
        $task->quoted_amount_cents = (int) $quote['amount_cents'];
        $task->status_message      = 'Quote: ' . self::money((int) $quote['amount_cents'], $quote['currency'] ?? 'USD')
            . " for reference {$order->public_id}."
            . (!empty($quote['note']) ? " {$quote['note']}" : '')
            . ' Future Limo dispatch will contact the passenger to confirm and take payment.';
    }

    public static function money(int $cents, string $currency = 'USD'): string
    {
        $amount = number_format($cents / 100, 2);

        return Str::upper($currency) === 'USD' ? "\${$amount} USD" : "{$amount} " . Str::upper($currency);
    }

    // ------------------------------------------------------------------ A2A JSON

    /**
     * A2A Task JSON. v1.0 by default; $legacy renders the v0.3 shape (kind fields, lowercase states)
     * for clients that call message/send, tasks/get, tasks/cancel.
     */
    public function toA2A(A2ATask $task, bool $legacy = false): array
    {
        $order     = $task->fleetbase_order_uuid ? $this->order($task) : null;
        $timestamp = ($task->updated_at ?? Carbon::now())->copy()->utc()->format('Y-m-d\TH:i:s\Z');
        $textPart  = fn (string $t) => $legacy ? ['kind' => 'text', 'text' => $t] : ['text' => $t];
        $dataPart  = fn (array $d) => $legacy ? ['kind' => 'data', 'data' => $d] : ['data' => $d];

        $statusMessage = array_filter([
            'kind'      => $legacy ? 'message' : null,
            'messageId' => self::stableUuid("{$task->id}:status:{$task->status}:{$timestamp}"),
            'role'      => $legacy ? 'agent' : 'ROLE_AGENT',
            'parts'     => [$textPart((string) $task->status_message)],
            'taskId'    => $task->id,
            'contextId' => $task->context_id,
        ]);

        $out = array_filter([
            'kind'      => $legacy ? 'task' : null,
            'id'        => $task->id,
            'contextId' => $task->context_id,
            'status'    => [
                'state'     => $legacy ? $task->status : A2ATask::A2A_STATES[$task->status],
                'message'   => $statusMessage,
                'timestamp' => $timestamp,
            ],
        ]);

        if ($task->status === A2ATask::COMPLETED && $task->quoted_amount_cents !== null) {
            $quote = $order ? (array) data_get($this->meta($order), 'a2a.quote', []) : [];
            $data  = [
                'quote' => array_filter([
                    'amount_cents' => $task->quoted_amount_cents,
                    'currency'     => $quote['currency'] ?? 'USD',
                    'display'      => self::money($task->quoted_amount_cents, $quote['currency'] ?? 'USD'),
                    'note'         => $quote['note'] ?? null,
                    'quoted_at'    => $quote['quoted_at'] ?? null,
                ], fn ($v) => $v !== null),
                'reference' => $order?->public_id,
                'trip'      => array_filter(TripRequest::fromStored((array) data_get($task->request_payload, 'trip', []))->fields, fn ($v) => $v !== null),
                'next_step' => 'Future Limo dispatch will contact the passenger to confirm the booking and take payment.',
            ];
            $out['artifacts'] = [[
                'artifactId' => self::stableUuid("{$task->id}:quote"),
                'name'       => 'trip_quote',
                'parts'      => [$dataPart($data), $textPart($task->status_message)],
            ]];
        }

        $out['metadata'] = ['futureLimo' => array_filter([
            'reference'   => $order?->public_id,
            'quoteStatus' => $order ? data_get($this->meta($order), 'a2a.quote_status') : null,
            'sandbox'     => self::isSandbox($task->caller_name) ?: null,
        ], fn ($v) => $v !== null)];

        return $out;
    }

    public static function stableUuid(string $name): string
    {
        $h = md5($name);

        return sprintf('%s-%s-3%s-%x%s-%s', substr($h, 0, 8), substr($h, 8, 4), substr($h, 13, 3), (hexdec($h[16]) & 0x3) | 0x8, substr($h, 17, 3), substr($h, 20, 12));
    }

    // ------------------------------------------------------------------ helpers

    public function order(A2ATask $task): ?Order
    {
        return Order::where('uuid', $task->fleetbase_order_uuid)->where('company_uuid', self::companyUuid())->first();
    }

    protected function meta(Order $order): array
    {
        $meta = method_exists($order, 'getAllMeta') ? $order->getAllMeta() : ($order->meta ?? []);
        if (is_string($meta)) {
            $meta = json_decode($meta, true) ?? [];
        }

        return is_array($meta) ? $meta : [];
    }

    /** Same quiet save as DispatchGridActionsController::settlePayment: no observers, no calendar re-sync. */
    protected function saveOrderQuietly(Order $order, array $attrs): void
    {
        $order->forceFill($attrs)->saveQuietly();
        if (method_exists($order, 'flushAttributesCache')) {
            $order->flushAttributesCache();
        }
        if (method_exists($order, 'invalidateApiCache')) {
            $order->invalidateApiCache();
        }
    }

    protected function textDispatch(string $message): void
    {
        foreach (OrderObserver::dispatchRecipients() as $phone => $name) {
            try {
                app(SmsService::class)->send($phone, $message, ['from' => OrderObserver::FROM_PHONE_NUMBER]);
            } catch (\Throwable $e) {
                Log::error("[a2a] dispatch SMS failed to {$name}: " . $e->getMessage());
            }
        }
    }
}
