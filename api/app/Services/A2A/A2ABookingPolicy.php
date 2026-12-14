<?php

namespace App\Services\A2A;

/**
 * Extension point for A2A trip requests. Implementations plug in business rules without
 * changing the JSON-RPC contract: A2AController only maps the outcomes below onto task states.
 *
 * Bound in AppServiceProvider (default: DefaultA2ABookingPolicy, which accepts everything and
 * never auto-quotes, so every request goes to dispatch for a manual quote).
 */
interface A2ABookingPolicy
{
    /**
     * Is the trip inside the area we serve? Return null to accept, or a reason shown to the
     * partner agent; the task is then REJECTED and no order is created.
     */
    public function validateServiceArea(TripRequest $trip): ?string;

    /**
     * Minimum notice, minimum hours for hourly service, passenger limits per vehicle, etc.
     * Return null to accept, or a reason; the task is then REJECTED and no order is created.
     */
    public function checkMinimums(TripRequest $trip): ?string;

    /**
     * Automated rate calculation. Return null to leave the quote to dispatch (Phase 1), or
     * ['amount_cents' => int, 'currency' => 'USD', 'note' => ?string] to quote immediately:
     * the task then completes with the quote right away (the order is still created for dispatch).
     */
    public function quote(TripRequest $trip): ?array;
}
