<?php

namespace App\Jobs;

use App\Observers\OrderObserver;
use Fleetbase\FleetOps\Models\Order;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;

/**
 * Sends the internal dispatch-team SMS for a newly created order.
 *
 * Runs from the queue (delayed, after commit) so the console flow — which inserts the
 * payload/places only after Order::create — and the API flow have both finished
 * persisting meta, customer and payload before the message is built.
 */
class SendOrderDispatchAlert implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    /**
     * Never retry: a retry after a partial send would double-text the team.
     */
    public int $tries = 1;

    public function __construct(public string $orderUuid)
    {
    }

    public function handle(): void
    {
        try {
            $order = Order::query()
                ->with(['customer', 'payload.pickup', 'payload.dropoff'])
                ->where('uuid', $this->orderUuid)
                ->first();
        } catch (\Throwable $e) {
            Log::error('SendOrderDispatchAlert: failed to load order: ' . $e->getMessage(), ['order_uuid' => $this->orderUuid]);
            $order = null;
        }

        if (!$order) {
            Log::warning('SendOrderDispatchAlert: order not found; skipping dispatch SMS', ['order_uuid' => $this->orderUuid]);
            return;
        }

        app(OrderObserver::class)->sendDispatchAlerts($order);
    }
}
