<?php

namespace App\Http\Controllers;

use Carbon\Carbon;
use Fleetbase\FleetOps\Http\Controllers\Internal\v1\OrderController;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;

/**
 * Internal (console) orders controller, bound over the Fleet-Ops one in AppServiceProvider.
 *
 * Adds an opt-in chronological sort for the Dispatch Grid:
 *
 *   GET int/v1/orders?sort=pickup_time[&pickup_after=<ISO datetime>]
 *
 * orders by COALESCE(scheduled_at, created_at) ASC, then id ASC (deterministic for equal times).
 * Fleet-Ops' applySorts() only knows plain columns (it would ORDER BY a missing `pickup_time`
 * column), so both params are taken off the request before the vendor query runs and applied in
 * onQueryRecord(), which FleetbaseController::queryRecord() calls after filters, limit and offset.
 * `pickup_after` keeps an ascending list from starting at the oldest ride ever booked. These
 * requests bypass the Fleetbase API query cache (see queryRecord()).
 * Every other sort is untouched (the Table layout still sends its own column sorts).
 */
class OverriddenInternalOrderController extends OrderController
{
    public const PICKUP_TIME_SORT = 'pickup_time';

    /** COALESCE keeps rides with no pickup time in line by when they were booked. */
    public const PICKUP_TIME_SQL = 'COALESCE(orders.scheduled_at, orders.created_at)';

    public function queryRecord(Request $request)
    {
        $sorts = array_map(fn ($s) => strtolower(trim((string) $s)), (array) $request->input('sort'));
        if (in_array(self::PICKUP_TIME_SORT, $sorts, true) || in_array(self::PICKUP_TIME_SORT . ':asc', $sorts, true)) {
            $after = null;
            if ($request->filled('pickup_after')) {
                try {
                    $after = Carbon::parse((string) $request->input('pickup_after'))->utc();
                } catch (\Throwable $e) {
                    $after = null;
                }
            }
            $request->attributes->set('dispatch_grid_pickup_sort', ['after' => $after]);
            $request->query->remove('sort');
            $request->query->remove('pickup_after');
            $request->request->remove('sort');
            $request->request->remove('pickup_after');

            // The orders query cache keys on request params only (not this callback), so with sort and
            // pickup_after removed this request would share a key with unsorted queries. Skip it.
            // Route controllers persist across Octane requests: always clear the flag again.
            $this->model->disableApiCache = true;
            try {
                return parent::queryRecord($request);
            } finally {
                unset($this->model->disableApiCache);
            }
        }

        return parent::queryRecord($request);
    }

    /** Called by FleetbaseController::queryRecord() with the fully filtered builder. */
    public function onQueryRecord(Builder $builder, Request $request): void
    {
        $sort = $request->attributes->get('dispatch_grid_pickup_sort');
        if (!$sort) {
            return;
        }

        if ($sort['after'] instanceof Carbon) {
            $builder->whereRaw(self::PICKUP_TIME_SQL . ' >= ?', [$sort['after']->toDateTimeString()]);
        }

        $builder->reorder()
            ->orderByRaw(self::PICKUP_TIME_SQL . ' ASC')
            ->orderBy('orders.id', 'asc');
    }
}
