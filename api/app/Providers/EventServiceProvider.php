<?php

namespace App\Providers;

use App\Listeners\FormatWebBookingNotesListener;
use App\Observers\OrderObserver;
use Fleetbase\FleetOps\Models\Order;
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
        // Google Calendar sync (and its "New Booking Alert" SMS) is triggered only by
        // OrderObserver::created/updated. Registering SyncOrderToGoogleCalendarListener
        // here as well ran createEvent() twice per order and double-texted dispatch.
        'eloquent.created: Fleetbase\FleetOps\Models\Order' => [
            FormatWebBookingNotesListener::class,
        ],
    ];

    /**
     * Register any events for your application.
     *
     * @return void
     */
    public function boot()
    {
        Order::observe(OrderObserver::class);
    }
}
