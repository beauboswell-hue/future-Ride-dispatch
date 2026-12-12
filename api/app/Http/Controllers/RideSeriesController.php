<?php

namespace App\Http\Controllers;

use App\Services\RideSeries\RideSeriesService;
use Fleetbase\Models\Company;
use Fleetbase\Models\Permission;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Ride Series endpoints for the console (Dispatch Grid menu and ride details Actions).
 *
 *   GET  int/v1/orders/{id}/series         series info + how many future rides a cancel would hit
 *   POST int/v1/orders/{id}/make-series    { frequency, duration, until_date?, dry_run? }
 *   POST int/v1/orders/{id}/cancel-series  cancel future open rides in the series
 *   POST int/v1/orders/{id}/skip           cancel only this occurrence
 *
 * Like DispatchGridActionsController, `fleetbase.protected` authenticates but does not check RBAC
 * for app controllers, so permissions are checked here and lookups are scoped to the session company.
 */
class RideSeriesController extends Controller
{
    public function show(Request $request, string $id): JsonResponse
    {
        if ($denied = $this->authorizeAny($request, ['fleet-ops view order', 'fleet-ops see order', 'fleet-ops list order'])) {
            return $denied;
        }
        [$service, $order] = $this->resolve($request, $id);
        if (!$order) {
            return $this->notFound();
        }

        return response()->json(['status' => 'ok', 'order_public_id' => $order->public_id] + $service->info($order));
    }

    public function makeSeries(Request $request, string $id): JsonResponse
    {
        $validated = $request->validate([
            'frequency'  => ['sometimes', 'string', 'in:' . implode(',', array_keys(RideSeriesService::FREQUENCIES))],
            'duration'   => ['required', 'string', 'in:' . implode(',', array_keys(RideSeriesService::DURATIONS)) . ',until_date'],
            'until_date' => ['required_if:duration,until_date', 'nullable', 'date_format:Y-m-d'],
            'dry_run'    => ['sometimes', 'boolean'],
        ]);

        $permission = !empty($validated['dry_run']) ? ['fleet-ops view order', 'fleet-ops create order'] : ['fleet-ops create order'];
        if ($denied = $this->authorizeAny($request, $permission)) {
            return $denied;
        }
        [$service, $order] = $this->resolve($request, $id);
        if (!$order) {
            return $this->notFound();
        }

        $frequency = $validated['frequency'] ?? 'weekly';
        if (!empty($validated['dry_run'])) {
            $plan = $service->plan($order, $frequency, $validated['duration'], $validated['until_date'] ?? null);

            return $plan['ok']
                ? response()->json([
                    'status'      => 'preview',
                    'count'       => $plan['count'],
                    'preview'     => $plan['preview'],
                    'first'       => $plan['first'],
                    'last'        => $plan['last'],
                    // A past seed ride is anchored to its next upcoming weekday/time; the modal says so.
                    'anchored'    => $plan['anchored'],
                    'seed_date'   => $plan['seed_date'],
                    'anchor_note' => $plan['anchor_note'],
                ])
                : $this->invalid($plan['errors']);
        }

        return $this->run(fn () => $service->makeSeries($order, $frequency, $validated['duration'], $validated['until_date'] ?? null), 'make-series', $order->public_id);
    }

    public function cancelSeries(Request $request, string $id): JsonResponse
    {
        if ($denied = $this->authorizeAny($request, ['fleet-ops cancel order'])) {
            return $denied;
        }
        [$service, $order] = $this->resolve($request, $id);
        if (!$order) {
            return $this->notFound();
        }

        return $this->run(fn () => $service->cancelSeries($order), 'cancel-series', $order->public_id);
    }

    public function skip(Request $request, string $id): JsonResponse
    {
        if ($denied = $this->authorizeAny($request, ['fleet-ops cancel order'])) {
            return $denied;
        }
        [$service, $order] = $this->resolve($request, $id);
        if (!$order) {
            return $this->notFound();
        }

        return $this->run(fn () => $service->skip($order), 'skip', $order->public_id);
    }

    /* ------------------------------------------------------------------ helpers */

    protected function run(callable $fn, string $action, string $orderId): JsonResponse
    {
        try {
            $result = $fn();
        } catch (\Throwable $e) {
            Log::error("[ride-series] {$action} failed", ['order' => $orderId, 'error' => $e->getMessage(), 'file' => $e->getFile() . ':' . $e->getLine()]);

            return response()->json(['status' => 'error', 'message' => 'The ride series action failed: ' . Str::limit($e->getMessage(), 200)], 500);
        }

        if (empty($result['ok']) && ($result['status'] ?? '') === 'invalid') {
            return $this->invalid($result['errors'] ?? []);
        }

        return response()->json($result);
    }

    /** @return array{0: RideSeriesService, 1: ?\Fleetbase\FleetOps\Models\Order} */
    protected function resolve(Request $request, string $id): array
    {
        $companyUuid = (string) session('company');
        $company     = $companyUuid ? Company::where('uuid', $companyUuid)->first(['uuid', 'timezone']) : null;
        $tz          = $company?->timezone && in_array($company->timezone, timezone_identifiers_list(), true) ? $company->timezone : 'UTC';
        $service     = new RideSeriesService($companyUuid, (string) $request->user()?->uuid, $tz);

        return [$service, $companyUuid ? $service->findOrder($id) : null];
    }

    /** 422 with `error`/`message` (not an `errors` array), which the console fetch service surfaces as the message. */
    protected function invalid(array $problems): JsonResponse
    {
        $message = $problems[0] ?? 'Invalid request.';

        return response()->json(['status' => 'invalid', 'error' => $message, 'message' => $message, 'problems' => $problems], 422);
    }

    protected function notFound(): JsonResponse
    {
        return response()->json(['status' => 'not_found', 'message' => 'Ride not found.'], 404);
    }

    /** Admins pass; other users need at least one of the given Fleet-Ops permissions (or the order wildcard). */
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
            return response()->json(['status' => 'forbidden', 'message' => 'You do not have permission for this ride series action.'], 403);
        }

        return null;
    }
}
