<?php

namespace App\Http\Controllers;

use App\Observers\OrderObserver;
use Fleetbase\FleetOps\Models\Order;
use Fleetbase\Models\Permission;
use Fleetbase\Services\SmsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

/**
 * Backend for the Dispatch Grid right-click menu, Phase 2 (Email, App Dispatch, Settle Payment, Fax).
 *
 * Every action answers 200 with a `status` the console can show, including "not configured"
 * states (no SMTP password, no fax gateway), so a missing credential never surfaces as a 500.
 *
 * `fleetbase.protected` only authenticates and checks RBAC for Fleetbase's own controllers; it does
 * not know this controller, so permissions are checked here and every order lookup is scoped to the
 * caller's company (failing closed when there is no company session).
 */
class DispatchGridActionsController extends Controller
{
    public const MAIL_PENDING_MESSAGE = 'SMTP App Password pending — copy text or configure MAIL_PASSWORD in .env';
    public const FAX_NOT_CONFIGURED_MESSAGE = 'Fax gateway not configured';

    public const PAYMENT_STATUSES = ['paid', 'authorized', 'pending', 'comp'];
    public const PAYMENT_METHODS = ['card', 'cash', 'corporate_account', 'zelle_venmo'];
    public const EMAIL_TEMPLATES = ['reservation_confirmation', 'passenger_receipt', 'chauffeur_trip_sheet', 'custom'];
    public const FAX_DOCUMENTS = ['trip_sheet', 'confirmation'];

    protected const LEDGER_LIMIT = 100;

    /* ------------------------------------------------------------------ capabilities */

    public function capabilities(Request $request): JsonResponse
    {
        if ($denied = $this->authorizeAny($request, ['fleet-ops view order', 'fleet-ops see order', 'fleet-ops list order'])) {
            return $denied;
        }

        return response()->json([
            'mail' => $this->mailStatus(),
            'sms'  => ['configured' => $this->smsConfigured()],
            'fax'  => $this->faxStatus(),
        ]);
    }

    /* ------------------------------------------------------------------ Email */

    public function email(Request $request, string $id): JsonResponse
    {
        if ($denied = $this->authorizeAny($request, ['fleet-ops view order', 'fleet-ops update order'])) {
            return $denied;
        }

        $order = $this->findOrder($id);
        if (!$order) {
            return $this->status('not_found', 'Order not found.', 404);
        }

        $recipients = collect(preg_split('/[,;\s]+/', (string) $request->input('to'), -1, PREG_SPLIT_NO_EMPTY))->unique()->values();
        $subject = trim((string) $request->input('subject'));
        $body = (string) $request->input('body');
        $template = (string) $request->input('template', 'custom');

        if ($recipients->isEmpty() || $recipients->contains(fn ($email) => !filter_var($email, FILTER_VALIDATE_EMAIL))) {
            return $this->status('invalid', 'Enter a valid "To" email address.', 422);
        }
        if ($recipients->count() > 10 || $subject === '' || mb_strlen($subject) > 200 || trim($body) === '' || mb_strlen($body) > 20000) {
            return $this->status('invalid', 'Subject and message are required (subject up to 200 characters).', 422);
        }
        if (!in_array($template, self::EMAIL_TEMPLATES, true)) {
            $template = 'custom';
        }

        $mail = $this->mailStatus();
        if (!$mail['configured']) {
            return response()->json(['status' => 'pending', 'message' => $mail['message'], 'configured' => false]);
        }

        try {
            Mail::raw($body, function ($message) use ($recipients, $subject) {
                $message->to($recipients->all())->subject($subject);
            });
        } catch (\Throwable $e) {
            Log::error('Dispatch Grid email failed: ' . $e->getMessage(), ['order_id' => $order->public_id, 'template' => $template]);

            return $this->status('failed', 'The mail server rejected the message: ' . Str::limit($e->getMessage(), 160));
        }

        Log::info('Dispatch Grid email sent', ['order_id' => $order->public_id, 'template' => $template, 'recipients' => $recipients->count()]);

        return $this->status('sent', 'Email sent to ' . $recipients->implode(', ') . '.');
    }

    /* ------------------------------------------------------------------ App Dispatch */

    public function appDispatch(Request $request, string $id): JsonResponse
    {
        if ($denied = $this->authorizeAny($request, ['fleet-ops dispatch order', 'fleet-ops update order'])) {
            return $denied;
        }

        $order = $this->findOrder($id, ['driverAssigned', 'customer', 'payload.pickup', 'payload.dropoff']);
        if (!$order) {
            return $this->status('not_found', 'Order not found.', 404);
        }

        $orderId = $order->public_id;
        if (in_array(strtolower((string) $order->status), ['canceled', 'cancelled', 'completed'], true)) {
            return $this->status('closed', "{$orderId} is " . strtolower((string) $order->status) . ' and cannot be dispatched.');
        }

        $driver = $order->driverAssigned;
        if (!$order->driver_assigned_uuid || !$driver) {
            return $this->status('no_driver', "No chauffeur is assigned to {$orderId} yet. Assign a chauffeur first.");
        }

        // 1. Fleetbase driver dispatch: first dispatch inserts the dispatch activity and pushes OrderDispatched to
        //    the driver app; an already-dispatched order re-sends the driver assignment notification instead.
        try {
            if (!$order->dispatched && $order->isAwaitingDispatch()) {
                if (!$order->ensureOrderConfig() || !$order->config()->allowsDispatch()) {
                    return $this->status('not_dispatchable', "Orders of this type are not dispatched ({$orderId}).");
                }
                $order->dispatchWithActivity();
                $dispatchAction = 'dispatched';
            } else {
                $order->notifyDriverAssigned();
                $dispatchAction = 'renotified';
            }
        } catch (\Throwable $e) {
            Log::error('Dispatch Grid app dispatch failed: ' . $e->getMessage(), ['order_id' => $orderId]);

            return $this->status('failed', 'Dispatch failed: ' . Str::limit($e->getMessage(), 160));
        }

        // 2. SMS alert to the chauffeur (only when Twilio is configured and the driver has a usable phone).
        $observer = app(OrderObserver::class);
        $driverPhone = $observer->sanitizePhoneNumber($driver->phone ?? null);
        $sms = 'skipped';
        $smsNote = null;
        if (!$this->smsConfigured()) {
            $smsNote = 'Twilio is not configured, so no SMS was sent.';
        } elseif (!$driverPhone) {
            $smsNote = 'The chauffeur has no valid mobile number, so no SMS was sent.';
        } else {
            try {
                app(SmsService::class)->send($driverPhone, $this->buildChauffeurSms($order, $observer), [
                    'from'         => OrderObserver::FROM_PHONE_NUMBER,
                    'purpose'      => 'dispatch',
                    'company_uuid' => $order->company_uuid,
                    'source'       => 'dispatch-grid',
                ]);
                $sms = 'sent';
            } catch (\Throwable $e) {
                Log::error('Dispatch Grid chauffeur SMS failed: ' . $e->getMessage(), ['order_id' => $orderId]);
                $sms = 'failed';
                $smsNote = 'The SMS to the chauffeur failed: ' . Str::limit($e->getMessage(), 120);
            }
        }

        Log::info('Dispatch Grid app dispatch', ['order_id' => $orderId, 'action' => $dispatchAction, 'sms' => $sms]);

        $driverName = $driver->name ?? 'the chauffeur';
        $message = ($dispatchAction === 'dispatched' ? "{$orderId} dispatched to {$driverName}'s app" : "{$driverName}'s app re-notified for {$orderId}")
            . ($sms === 'sent' ? ' and texted.' : '.')
            . ($smsNote ? ' ' . $smsNote : '');

        return response()->json([
            'status'          => $sms === 'failed' ? 'partial' : 'ok',
            'message'         => $message,
            'dispatch'        => $dispatchAction,
            'sms'             => $sms,
            'order_status'    => $order->status,
            'dispatched'      => (bool) $order->dispatched,
        ]);
    }

    /* ------------------------------------------------------------------ Settle Payment */

    public function settlePayment(Request $request, string $id): JsonResponse
    {
        if ($denied = $this->authorizeAny($request, ['fleet-ops update order'])) {
            return $denied;
        }

        $order = $this->findOrder($id);
        if (!$order) {
            return $this->status('not_found', 'Order not found.', 404);
        }

        $status = strtolower((string) $request->input('status'));
        $method = strtolower((string) $request->input('method'));
        $rawAmount = $request->input('amount');
        $reference = trim((string) $request->input('reference', ''));

        if (!in_array($status, self::PAYMENT_STATUSES, true) || !in_array($method, self::PAYMENT_METHODS, true)) {
            return $this->status('invalid', 'Choose a payment status and method.', 422);
        }
        $amount = null;
        if ($rawAmount !== null && $rawAmount !== '') {
            if (!is_numeric($rawAmount) || (float) $rawAmount < 0 || (float) $rawAmount > 1000000) {
                return $this->status('invalid', 'Amount must be a number between 0 and 1,000,000.', 422);
            }
            $amount = round((float) $rawAmount, 2);
        }
        if ($amount === null && $status !== 'comp') {
            return $this->status('invalid', 'Enter the amount (only Comp may be left blank).', 422);
        }
        if (mb_strlen($reference) > 500) {
            return $this->status('invalid', 'Reference note is limited to 500 characters.', 422);
        }

        $user = $request->user();
        $entry = [
            'status'     => $status,
            'method'     => $method,
            'amount'     => $amount,
            'currency'   => 'USD',
            'reference'  => $reference !== '' ? $reference : null,
            'settled_at' => now()->toIso8601String(),
            'settled_by' => $user?->name ?? $user?->email,
        ];

        try {
            $meta = $order->getAllMeta();
            $ledger = array_values(array_filter((array) ($meta['payment_ledger'] ?? []), 'is_array'));
            $ledger[] = $entry;
            $meta['payment'] = $entry;
            $meta['payment_ledger'] = array_slice($ledger, -self::LEDGER_LIMIT);

            // Quiet save: a payment note must not re-sync Google Calendar or re-run order observers.
            $order->forceFill(['meta' => $meta])->saveQuietly();
            if (method_exists($order, 'flushAttributesCache')) {
                $order->flushAttributesCache();
            }
            if (method_exists($order, 'invalidateApiCache')) {
                $order->invalidateApiCache();
            }
        } catch (\Throwable $e) {
            Log::error('Dispatch Grid settle payment failed: ' . $e->getMessage(), ['order_id' => $order->public_id]);

            return $this->status('failed', 'Could not save the payment: ' . Str::limit($e->getMessage(), 160));
        }

        Log::info('Dispatch Grid payment settled', ['order_id' => $order->public_id, 'status' => $status, 'method' => $method]);

        return response()->json([
            'status'  => 'saved',
            'message' => "Payment for {$order->public_id} saved as " . ucfirst($status) . '.',
            'payment' => $entry,
            'meta'    => $meta,
        ]);
    }

    /* ------------------------------------------------------------------ Fax */

    public function fax(Request $request, string $id): JsonResponse
    {
        if ($denied = $this->authorizeAny($request, ['fleet-ops view order', 'fleet-ops update order'])) {
            return $denied;
        }

        $order = $this->findOrder($id);
        if (!$order) {
            return $this->status('not_found', 'Order not found.', 404);
        }

        $fax = $this->faxStatus();
        if (!$fax['configured']) {
            return response()->json(['status' => 'not_configured', 'message' => $fax['message'], 'configured' => false]);
        }

        // A gateway key exists but no provider client is wired yet: say so instead of pretending to send.
        return $this->status('unsupported', 'A fax key is set, but no fax provider integration is installed yet. Print the trip sheet instead.');
    }

    /* ------------------------------------------------------------------ helpers */

    /**
     * Mail counts as configured only when a real transport has credentials and a From address;
     * the `log`/`array` mailers and a password-less SMTP (e.g. the mailhog default) do not.
     */
    protected function mailStatus(): array
    {
        $mailer = (string) config('mail.default');
        $from = (string) config('mail.from.address');
        $fromOk = filter_var($from, FILTER_VALIDATE_EMAIL) !== false;

        $configured = match ($mailer) {
            'smtp'     => filled(config('mail.mailers.smtp.host')) && filled(config('mail.mailers.smtp.username')) && filled(config('mail.mailers.smtp.password')),
            'ses'      => filled(config('services.ses.key')) && filled(config('services.ses.secret')),
            'mailgun'  => filled(config('services.mailgun.secret')) && filled(config('services.mailgun.domain')),
            'postmark' => filled(config('services.postmark.token')),
            'sendgrid' => filled(config('services.sendgrid.api_key')),
            default    => false,
        };

        if (!$configured) {
            return ['configured' => false, 'mailer' => $mailer, 'message' => self::MAIL_PENDING_MESSAGE];
        }
        if (!$fromOk) {
            return ['configured' => false, 'mailer' => $mailer, 'message' => 'Mail sender pending — configure MAIL_FROM_ADDRESS in .env'];
        }

        return ['configured' => true, 'mailer' => $mailer, 'message' => null];
    }

    protected function smsConfigured(): bool
    {
        return filled(config('twilio.twilio.connections.twilio.sid')) && filled(config('twilio.twilio.connections.twilio.token'));
    }

    protected function faxStatus(): array
    {
        $key = getenv('FAX_API_KEY') ?: ($_ENV['FAX_API_KEY'] ?? null);

        return filled($key)
            ? ['configured' => true, 'provider' => getenv('FAX_PROVIDER') ?: null, 'message' => null]
            : ['configured' => false, 'provider' => null, 'message' => self::FAX_NOT_CONFIGURED_MESSAGE];
    }

    protected function buildChauffeurSms(Order $order, OrderObserver $observer): string
    {
        try {
            $text = $observer->buildDispatchAlertMessage($order);
        } catch (\Throwable $e) {
            $text = 'NEW BOOKING ' . $order->public_id;
        }
        // Same compact format as the dispatch-team alert, re-headed for the chauffeur and without the client's email.
        $lines = array_values(array_filter(explode("\n", $text), fn ($line) => !str_starts_with($line, 'Email: ')));
        $lines[0] = preg_replace('/^NEW BOOKING/', 'Future Limo TRIP ASSIGNED', $lines[0] ?? '');

        return implode("\n", $lines);
    }

    /** Order by public_id or uuid, restricted to the session company; no company session matches nothing. */
    protected function findOrder(string $id, array $with = []): ?Order
    {
        $companyUuid = session('company');
        if (!$companyUuid) {
            return null;
        }

        return Order::query()
            ->with($with)
            ->where('company_uuid', $companyUuid)
            ->where(fn ($query) => $query->where('public_id', $id)->orWhere('uuid', $id))
            ->first();
    }

    /** Admins pass; other users need at least one of the given Fleet-Ops permissions (or the order wildcard). */
    protected function authorizeAny(Request $request, array $permissions): ?JsonResponse
    {
        $user = $request->user();
        if (!$user) {
            return $this->status('unauthorized', 'Sign in again to continue.', 401);
        }
        if ($user->isAdmin()) {
            return null;
        }

        $required = Permission::whereIn('name', array_merge($permissions, ['fleet-ops * order', 'fleet-ops *']))->get();
        if ($required->isEmpty() || $user->doesntHavePermissions($required)) {
            return $this->status('forbidden', 'You do not have permission for this order action.', 403);
        }

        return null;
    }

    protected function status(string $status, string $message, int $code = 200): JsonResponse
    {
        return response()->json(['status' => $status, 'message' => $message], $code);
    }
}
