<?php

namespace App\Services\A2A;

/**
 * Phase 1 policy: accept every well-formed request and leave quoting to dispatch.
 *
 * Phase 2 hooks:
 * - validateServiceArea(): geocode $trip->pickup / $trip->dropoff (BookingPlaceResolver) and
 *   check against the NY/NJ service polygon or a max distance from base.
 * - checkMinimums(): e.g. at least 2 hours notice, hourly minimum of 3 hours, pax per vehicle class.
 * - quote(): zone or distance pricing table + airport fees, returning amount_cents.
 */
class DefaultA2ABookingPolicy implements A2ABookingPolicy
{
    public function validateServiceArea(TripRequest $trip): ?string
    {
        return null;
    }

    public function checkMinimums(TripRequest $trip): ?string
    {
        return null;
    }

    public function quote(TripRequest $trip): ?array
    {
        return null;
    }
}
