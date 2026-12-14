<?php

namespace App\Jobs;

use App\Observers\OrderObserver;
use Fleetbase\Services\SmsService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;

/**
 * One dispatch-team SMS summarizing a ride series create/cancel, sent instead of one alert per ride.
 * Same recipients and sender as OrderObserver::sendDispatchAlerts().
 */
class SendRideSeriesSummary implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    /** Never retry: a retry after a partial send would double-text the team. */
    public int $tries = 1;

    public function __construct(public string $message)
    {
    }

    public function handle(): void
    {
        foreach (OrderObserver::dispatchRecipients() as $phone => $name) {
            try {
                app(SmsService::class)->send($phone, $this->message, ['from' => OrderObserver::FROM_PHONE_NUMBER]);
                Log::info("Ride series summary SMS sent to {$name} ({$phone})");
            } catch (\Throwable $e) {
                Log::error("Ride series summary SMS failed to {$name} ({$phone}): " . $e->getMessage());
            }
        }
    }
}
