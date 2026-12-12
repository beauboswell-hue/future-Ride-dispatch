<?php

namespace App\Jobs;

use App\Services\GoogleCalendarService;
use Fleetbase\FleetOps\Models\Order;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;

/**
 * Google Calendar sync for a ride series batch, run once from the queue instead of inline per ride.
 * 'create' adds an event per new ride; 'update' refreshes each ride's event (e.g. after cancel).
 * A no-op when the calendar client is not configured, exactly like the per-ride observer calls.
 */
class SyncRideSeriesCalendar implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout = 600;

    public function __construct(public array $orderUuids, public string $mode = 'create')
    {
    }

    public function handle(): void
    {
        if (!class_exists(GoogleCalendarService::class)) {
            return;
        }
        $calendar = app(GoogleCalendarService::class);
        if (!$calendar->getClient()) {
            return;
        }

        foreach (array_chunk($this->orderUuids, 50) as $chunk) {
            foreach (Order::query()->withoutGlobalScopes()->whereIn('uuid', $chunk)->get() as $order) {
                try {
                    $this->mode === 'update' ? $calendar->updateEvent($order) : $calendar->createEvent($order);
                } catch (\Throwable $e) {
                    Log::error('[ride-series] calendar sync failed: ' . $e->getMessage(), ['order' => $order->public_id, 'mode' => $this->mode]);
                }
            }
        }
    }
}
