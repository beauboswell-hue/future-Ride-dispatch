import Component from '@glimmer/component';
import { tracked } from '@glimmer/tracking';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';

export const ORDERS_INDEX_ROUTE = 'console.fleet-ops.operations.orders.index';

/** Same breakpoint as the Booking drawer's phone layout (fleetops-engine.css). */
const MOBILE_QUERY = '(max-width: 639px)';

/**
 * Operations sidebar link for an Orders layout (`@menuItem.layout`: table | map | kanban),
 * or an action (`@menuItem.onClick`, used by Booking).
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

    checkIfActive() {
        if (!this.layout) {
            return false;
        }
        const router = this.hostRouter;
        return router.currentRouteName === ORDERS_INDEX_ROUTE && router.currentRoute?.queryParams?.layout === this.layout;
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
