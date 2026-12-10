import Service, { inject as service } from '@ember/service';
import { tracked } from '@glimmer/tracking';
import { next } from '@ember/runloop';

export default class OrderCreationService extends Service {
    @service orderActions;
    @tracked context;
    @tracked order;
    @tracked cfManager;

    newOrder(attrs = {}) {
        const order = this.orderActions.createNewInstance(attrs);
        this.order = order;

        next(() => {
            this.addContext('order', order);
        });

        return order;
    }

    /**
     * A pre-filled draft (e.g. Dispatch Grid "Copy Trip" / "Copy as Return") for the next visit to
     * the New Order screen. Consumed once by the operations.orders.index.new route.
     */
    pendingDraft = null;

    setPendingDraft(attrs) {
        this.pendingDraft = attrs;
    }

    takePendingDraft() {
        const draft = this.pendingDraft;
        this.pendingDraft = null;
        return draft;
    }

    getContext(key) {
        return key ? this.context[key] : this.context;
    }

    addContext(key, value) {
        this.context = {
            ...this.context,
            [key]: value,
        };
        this[key] = value;
    }

    removeContext(key) {
        delete this.context[key];
    }
}
