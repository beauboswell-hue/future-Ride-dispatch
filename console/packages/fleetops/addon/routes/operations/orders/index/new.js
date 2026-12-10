import Route from '@ember/routing/route';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';

export default class OperationsOrdersIndexNewRoute extends Route {
    @service notifications;
    @service hostRouter;
    @service abilities;
    @service intl;
    @service sidebar;
    @service orderCreation;

    @action willTransition() {
        if (this.controller) {
            this.controller.reset();
        }
    }

    activate() {
        // Remember the sidebar state so leaving this route restores it instead of forcing it open.
        this._sidebarWasVisible = this.sidebar.isVisible;
        this.sidebar.hide();
        // The new-order screen switches the background to the map; remember the dispatcher's layout
        // (e.g. Dispatch Grid) so closing it returns there.
        this._layoutBeforeNew = this.controllerFor('operations.orders.index')?.layout;
    }

    deactivate() {
        if (this._sidebarWasVisible) {
            this.sidebar.show();
        }
        const previousLayout = this._layoutBeforeNew;
        this._layoutBeforeNew = undefined;
        if (previousLayout && previousLayout !== 'map') {
            this.controllerFor('operations.orders.index')?.changeLayout?.(previousLayout);
        }
    }

    setupController(controller) {
        super.setupController(...arguments);

        // Copy Trip / Copy as Return from the Dispatch Grid hand over a pre-filled draft.
        const draft = this.orderCreation.takePendingDraft();
        if (draft) {
            controller.order = this.orderCreation.newOrder(draft);
        }
    }

    beforeModel() {
        if (this.abilities.cannot('fleet-ops create order')) {
            this.notifications.warning(this.intl.t('common.unauthorized-access'));
            return this.hostRouter.transitionTo('console.fleet-ops.operations.orders.index');
        }
    }
}
