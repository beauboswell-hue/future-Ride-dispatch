import Component from '@glimmer/component';
import { tracked } from '@glimmer/tracking';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';

export const ORDERS_INDEX_ROUTE = 'console.fleet-ops.operations.orders.index';
const DEFAULT_LAYOUT = 'grid'; // operations/orders/index controller default

/** Same breakpoint as the Booking drawer's phone layout (fleetops-engine.css). */
const MOBILE_QUERY = '(max-width: 639px)';

/**
 * Operations sidebar link for an Orders layout (`@menuItem.layout`: grid | table | map | kanban),
 * or an action (`@menuItem.onClick`, used by Booking and Ask AI).
 * The stock sidebar item only matches route names, so it would light up for every Orders layout;
 * this one is active only while its own layout is showing.
 * On phones the sidebar overlays the page, so it is closed after a pick.
 */
export default class LayoutFleetOpsSidebarLayoutViewLinkComponent extends Component {
    @service hostRouter;
    @service sidebar;
    @tracked isActive = false;

    constructor() {
        super(...arguments);
        this.isActive = this.checkIfActive();
        this.hostRouter.on('routeDidChange', this.trackActive);
    }

    willDestroy() {
        super.willDestroy(...arguments);
        this.hostRouter.off('routeDidChange', this.trackActive);
    }

    get layout() {
        return this.args.menuItem?.layout;
    }

    get sidebarKey() {
        return this.layout ? `orders-${this.layout}` : this.args.menuItem?.sidebarKey;
    }

    /** Action items (Ask AI) may pass `@menuItem.isActive()`; it reads tracked state, so this stays live. */
    get active() {
        const isActive = this.args.menuItem?.isActive;
        return typeof isActive === 'function' ? isActive() : this.isActive;
    }

    checkIfActive() {
        if (!this.layout) {
            return false;
        }
        const router = this.hostRouter;
        // 'grid' is the controller's default, so the URL may carry no ?layout at all.
        const current = router.currentRoute?.queryParams?.layout || DEFAULT_LAYOUT;
        return router.currentRouteName === ORDERS_INDEX_ROUTE && current === this.layout;
    }

    @action trackActive() {
        this.isActive = this.checkIfActive();
    }

    @action open() {
        const onClick = this.args.menuItem?.onClick;
        const result = typeof onClick === 'function' ? onClick() : this.hostRouter.transitionTo(ORDERS_INDEX_ROUTE, { queryParams: { layout: this.layout } });
        this.closeSidebarOnMobile();
        return result;
    }

    closeSidebarOnMobile() {
        if (typeof window !== 'undefined' && typeof window.matchMedia === 'function' && window.matchMedia(MOBILE_QUERY).matches) {
            this.sidebar.hide();
        }
    }
}
