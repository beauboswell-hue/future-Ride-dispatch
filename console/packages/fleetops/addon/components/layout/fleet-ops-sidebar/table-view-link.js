import Component from '@glimmer/component';
import { tracked } from '@glimmer/tracking';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';

const ORDERS_INDEX_ROUTE = 'console.fleet-ops.operations.orders.index';

/**
 * Operations sidebar link to the Orders table (`?layout=table`).
 * The stock sidebar item only matches route names, so it would light up for every Orders layout;
 * this one is active only while the table layout is showing.
 */
export default class LayoutFleetOpsSidebarTableViewLinkComponent extends Component {
    @service hostRouter;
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

    checkIfActive() {
        const router = this.hostRouter;
        return router.currentRouteName === ORDERS_INDEX_ROUTE && router.currentRoute?.queryParams?.layout === 'table';
    }

    @action trackActive() {
        this.isActive = this.checkIfActive();
    }

    @action open() {
        return this.hostRouter.transitionTo(ORDERS_INDEX_ROUTE, { queryParams: { layout: 'table' } });
    }
}
