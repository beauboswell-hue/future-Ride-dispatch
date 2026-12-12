import Route from '@ember/routing/route';
import { inject as service } from '@ember/service';
import dispatchGridQuery from '../../utils/dispatch-grid-query';

export default class OperationsDispatchGridRoute extends Route {
    @service store;
    @service notifications;
    @service hostRouter;
    @service abilities;
    @service intl;

    queryParams = {
        page: { refreshModel: true },
        limit: { refreshModel: true },
        sort: { refreshModel: true },
        query: { refreshModel: true },
        status: { refreshModel: true },
    };

    beforeModel() {
        if (this.abilities.cannot('fleet-ops list order')) {
            this.notifications.warning(this.intl.t('common.unauthorized-access'));
            return this.hostRouter.transitionTo('console.fleet-ops');
        }
    }

    model(params) {
        // Chronological by pickup time (sort=pickup_time); an explicit ?sort= still wins.
        return this.store.query('order', params.sort ? params : dispatchGridQuery(params));
    }
}
