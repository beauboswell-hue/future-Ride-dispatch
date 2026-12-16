<?php

namespace App\Providers;

use App\Observers\OrderObserver;
use Fleetbase\FleetOps\Models\Order;
use Fleetbase\FleetOps\Models\Payload;
use Illuminate\Auth\Events\Registered;
use Illuminate\Auth\Listeners\SendEmailVerificationNotification;
use Illuminate\Foundation\Support\Providers\EventServiceProvider as ServiceProvider;

class EventServiceProvider extends ServiceProvider
{
    /**
     * The event listener mappings for the application.
     *
     * @var array<class-string, array<int, class-string>>
     */
    protected $listen = [
        Registered::class => [
            SendEmailVerificationNotification::class,
        ],
        // Order note formatting and Google Calendar sync are triggered only by
        // OrderObserver::created/updated. Do not also register FormatWebBookingNotesListener
        // or SyncOrderToGoogleCalendarListener here: each would run a second time per order.
    ];

    /**
     * Register any events for your application.
     *
     * @return void
     */
    public function boot()
    {
        Order::observe(OrderObserver::class);
        Payload::saved(fn (Payload $payload) => app(OrderObserver::class)->syncPickupTimezone($payload));
    }
}
