/**
 * Orders query for the Dispatch Grid: chronological by pickup time on the API
 * (api/app/Http/Controllers/OverriddenInternalOrderController.php: COALESCE(scheduled_at, created_at) ASC, id ASC),
 * every ride from DISPATCH_GRID_LOOKBACK_DAYS before today onward (limit -1 = no page cap).
 *
 * An ascending list with the API's default 30-row page would load the oldest rides ever booked and
 * drop current ones, so the window replaces the page cap. The grid re-sorts client-side the same way.
 */
export const DISPATCH_GRID_SORT = 'pickup_time';
export const DISPATCH_GRID_LOOKBACK_DAYS = 31;

export default function dispatchGridQuery(params = {}) {
    const from = new Date();
    from.setHours(0, 0, 0, 0);
    from.setDate(from.getDate() - DISPATCH_GRID_LOOKBACK_DAYS);

    return {
        ...params,
        sort: DISPATCH_GRID_SORT,
        limit: -1,
        pickup_after: from.toISOString(),
    };
}

/** True when an orders route should load the grid's chronological list instead of a Table/Board page. */
export function wantsDispatchGridQuery(params = {}) {
    const layout = params.layout || 'grid';
    const sort = params.sort || '-created_at';
    const paged = Number(params.page) > 1 || params.limit;
    return layout === 'grid' && sort === '-created_at' && !paged;
}
