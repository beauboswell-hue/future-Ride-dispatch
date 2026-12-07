import Route from '@ember/routing/route';
import { inject as service } from '@ember/service';

export default class ConsoleHomeRoute extends Route {
    @service sidebar;
    @service router;
    @service abilities;

    /**
     * Land dispatchers directly on the Dispatch Grid (root console URL and post-login).
     * Users without Fleet-Ops access keep the default dashboard; redirecting them would
     * bounce straight back here because the fleet-ops engine sends them to `console`.
     */
    beforeModel() {
        if (this.abilities.can('fleet-ops see extension')) {
            return this.router.transitionTo('console.fleet-ops.operations.orders.index', { queryParams: { layout: 'grid' } });
        }
    }

    activate() {
        this.sidebar.disable();
    }

    deactivate() {
        this.sidebar.enable();
    }
}
