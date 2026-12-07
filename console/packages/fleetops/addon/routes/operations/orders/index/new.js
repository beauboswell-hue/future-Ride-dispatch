import Route from '@ember/routing/route';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';

export default class OperationsOrdersIndexNewRoute extends Route {
    @service notifications;
    @service hostRouter;
    @service abilities;
    @service intl;
    @service sidebar;

    @action willTransition() {
        if (this.controller) {
            this.controller.reset();
        }
    }

    activate() {
        this.sidebar.hide();
        // The new-order screen switches the background to the map; remember the dispatcher's layout
        // (e.g. Dispatch Grid) so closing it returns there.
        this._layoutBeforeNew = this.controllerFor('operations.orders.index')?.layout;
    }

    deactivate() {
        this.sidebar.show();
        const previousLayout = this._layoutBeforeNew;
        this._layoutBeforeNew = undefined;
        if (previousLayout && previousLayout !== 'map') {
            this.controllerFor('operations.orders.index')?.changeLayout?.(previousLayout);
        }
    }

    beforeModel() {
        if (this.abilities.cannot('fleet-ops create order')) {
            this.notifications.warning(this.intl.t('common.unauthorized-access'));
            return this.hostRouter.transitionTo('console.fleet-ops.operations.orders.index');
        }
    }
}
