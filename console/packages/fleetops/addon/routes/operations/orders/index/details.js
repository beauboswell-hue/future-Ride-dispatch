import Route from '@ember/routing/route';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';

export default class OperationsOrdersIndexDetailsRoute extends Route {
    @service notifications;
    @service store;
    @service hostRouter;
    @service orderSocketEvents;
    @service mapManager;
    @service abilities;
    @service intl;
    @service sidebar;

    @action willTransition(transition) {
        const fromName = transition.from?.name;
        const toName = transition.to?.name;
        const orderDetailsRoute = 'console.fleet-ops.operations.orders.index.details';
        const isRefreshWithinSameDetailsRoute = fromName?.startsWith(orderDetailsRoute) && toName?.startsWith(orderDetailsRoute) && fromName === toName;

        if (isRefreshWithinSameDetailsRoute) {
            return true;
        }

        // only cleanup when leaving the order details route tree entirely
        const isLeavingOrderDetails = fromName?.startsWith(orderDetailsRoute) && !toName?.startsWith(orderDetailsRoute);
        if (isLeavingOrderDetails) {
            const controller = this.controllerFor('operations.orders.index.details');
            controller.teardownRealtime();
            controller.teardownRoutingControls();
        }

        return true;
    }

    @action error(error) {
        this.notifications.serverError(error);
        return this.hostRouter.transitionTo('console.fleet-ops.operations.orders.index');
    }

    activate() {
        // Remember the sidebar state so leaving this route restores it instead of forcing it open.
        this._sidebarWasVisible = this.sidebar.isVisible;
        this.sidebar.hide();
    }

    deactivate() {
        if (this._sidebarWasVisible) {
            this.sidebar.show();
        }
        const previousLayout = this._layoutBeforeDetails;
        this._layoutBeforeDetails = undefined;
        if (previousLayout && previousLayout !== 'map') {
            this.controller?.index?.changeLayout?.(previousLayout);
        }
    }

    beforeModel() {
        if (this.abilities.cannot('fleet-ops view order')) {
            this.notifications.warning(this.intl.t('common.unauthorized-access'));
            return this.hostRouter.transitionTo('console.fleet-ops.operations.orders.index');
        }
    }

    model({ public_id }) {
        return this.store.queryRecord('order', {
            public_id,
            single: true,
            with: [
                'payload',
                'driverAssigned',
                'orderConfig',
                'customer',
                'facilitator',
                'trackingStatuses',
                'trackingNumber',
                'purchaseRate',
                'purchaseRate.serviceQuote',
                'purchaseRate.serviceQuote.items',
                'comments',
                'files',
            ],
        });
    }

    async setupController(controller, model) {
        super.setupController(...arguments);

        // Remember the dispatcher's layout (e.g. Dispatch Grid) so closing the order returns to it.
        if (this._layoutBeforeDetails === undefined) {
            this._layoutBeforeDetails = controller.index?.layout;
        }

        // Change layout to map
        controller.index?.changeLayout?.('map');

        // load activity and reload order if lightweight payload
        await model.loadTrackingActivity();
        if (model.meta?._index_resource) {
            await model.reload();
        }

        await controller.setupDetailsSession();
    }
}
