<?php

namespace App\Http\Controllers;

use App\Models\A2ATask;
use App\Services\A2A\A2ABookingService;
use Fleetbase\FleetOps\Models\Order;
use Fleetbase\Models\Permission;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Console side of A2A quotes (for a later Dispatch Grid action):
 *
 *   GET  int/v1/a2a/orders/{id}         the A2A task linked to an order (404 when it has none)
 *   POST int/v1/a2a/orders/{id}/quote   { amount_cents | amount, currency?, note? }
 *
 * The partner sees the quote on its next GetTask (task COMPLETED + trip_quote artifact).
 * `fleetbase.protected` authenticates only, so permissions and company scope are checked here.
 */
class A2AQuoteController extends Controller
{
    public function __construct(protected A2ABookingService $service)
    {
    }

    public function show(Request $request, string $id): JsonResponse
    {
        if ($denied = $this->authorizeAny($request, ['fleet-ops view order', 'fleet-ops see order', 'fleet-ops list order'])) {
            return $denied;
        }
        [$order, $task] = $this->resolve($id);
        if (!$task) {
            return response()->json(['status' => 'not_found', 'message' => 'This ride did not come from an A2A partner.'], 404);
        }
        $task = $this->service->refresh($task);

        return response()->json(['status' => 'ok', 'order_public_id' => $order->public_id, 'task' => $this->summary($task)]);
    }

    public function quote(Request $request, string $id): JsonResponse
    {
        $validated = $request->validate([
            'amount_cents' => ['required_without:amount', 'nullable', 'integer', 'min:1', 'max:10000000'],
            'amount'       => ['required_without:amount_cents', 'nullable', 'numeric', 'min:0.01', 'max:100000'],
            'currency'     => ['sometimes', 'string', 'size:3', 'alpha'],
            'note'         => ['sometimes', 'nullable', 'string', 'max:500'],
        ]);
        if ($denied = $this->authorizeAny($request, ['fleet-ops update order'])) {
            return $denied;
        }
        [$order, $task] = $this->resolve($id);
        if (!$task) {
            return response()->json(['status' => 'not_found', 'message' => 'This ride did not come from an A2A partner.'], 404);
        }
        $task = $this->service->refresh($task);
        if (in_array($task->status, [A2ATask::CANCELED, A2ATask::REJECTED, A2ATask::FAILED], true)) {
            return response()->json(['status' => 'conflict', 'message' => "The partner request is {$task->status}; it can no longer be quoted."], 409);
        }

        $cents = isset($validated['amount_cents']) ? (int) $validated['amount_cents'] : (int) round(((float) $validated['amount']) * 100);
        $user  = $request->user();
        $task  = $this->service->applyQuote($order, $task, $cents, $validated['currency'] ?? 'USD', $validated['note'] ?? null, $user?->name ?? $user?->email);

        return response()->json([
            'status'          => 'ok',
            'message'         => 'Quote saved: ' . A2ABookingService::money($cents, $validated['currency'] ?? 'USD') . '. The partner receives it on its next status check.',
            'order_public_id' => $order->public_id,
            'task'            => $this->summary($task),
        ]);
    }

    /** @return array{0: ?Order, 1: ?A2ATask} */
    protected function resolve(string $id): array
    {
        $companyUuid = (string) session('company');
        if ($companyUuid === '' || $companyUuid !== A2ABookingService::companyUuid()) {
            return [null, null];
        }
        $order = Order::where('company_uuid', $companyUuid)
            ->where(fn ($q) => $q->where('public_id', $id)->orWhere('uuid', $id))
            ->first();
        $task = $order ? A2ATask::where('fleetbase_order_uuid', $order->uuid)->first() : null;

        return [$order, $task];
    }

    protected function summary(A2ATask $task): array
    {
        return [
            'id'                  => $task->id,
            'partner'             => $task->caller_name,
            'status'              => $task->status,
            'status_message'      => $task->status_message,
            'quoted_amount_cents' => $task->quoted_amount_cents,
            'created_at'          => $task->created_at?->toIso8601String(),
            'updated_at'          => $task->updated_at?->toIso8601String(),
        ];
    }

    /** Same check as RideSeriesController::authorizeAny. */
    protected function authorizeAny(Request $request, array $permissions): ?JsonResponse
    {
        $user = $request->user();
        if (!$user || !session('company')) {
            return response()->json(['status' => 'unauthorized', 'message' => 'Sign in again to continue.'], 401);
        }
        if ($user->isAdmin()) {
            return null;
        }

        $required = Permission::whereIn('name', array_merge($permissions, ['fleet-ops * order', 'fleet-ops *']))->get();
        if ($required->isEmpty() || $user->doesntHavePermissions($required)) {
            return response()->json(['status' => 'forbidden', 'message' => 'You do not have permission to quote A2A requests.'], 403);
        }

        return null;
    }
}
