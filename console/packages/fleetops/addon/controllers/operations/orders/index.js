import Controller from '@ember/controller';
import { inject as service } from '@ember/service';
import { tracked } from '@glimmer/tracking';
import { action } from '@ember/object';

export default class OperationsOrdersIndexController extends Controller {
    @service orderActions;
    @service orderSocketEvents;
    @service leafletMapManager;
    @service mapDrawer;
    @service orderListOverlay;
    @service fetch;
    @service intl;
    @service currentUser;
    @service hostRouter;

    /**
     * Get booking URL. Points exclusively to https://future.limo.
     */
    get bookingUrl() {
        return 'https://future.limo';
    }

    /**
     * Get booking title dynamically based on tenant company name.
     */
    get bookingTitle() {
        const companyName = this.currentUser?.company?.name || this.currentUser?.companyName || '';
        if (companyName.includes('Future Ride')) {
            return 'Future Ride Booking';
        }
        return 'Future Limo Booking';
    }

    /** query params */
    @tracked queryParams = [
        'page',
        'limit',
        'sort',
        'query',
        'public_id',
        'internal_id',
        'payload',
        'tracking_number',
        'facilitator',
        'customer',
        'driver',
        'vehicle',
        'pickup',
        'dropoff',
        'created_by',
        'updated_by',
        'created_at',
        'updated_at',
        'scheduled_at',
        'status',
        'type',
        'without_driver',
        'bulk_query',
        'layout',
        'date',
        'drawerOpen',
        'drawerTab',
        'orderPanelOpen',
    ];
    @tracked page = 1;
    @tracked limit;
    @tracked sort = '-created_at';
    @tracked public_id;
    @tracked internal_id;
    @tracked tracking;
    @tracked facilitator;
    @tracked customer;
    @tracked driver;
    @tracked vehicle;
    @tracked payload;
    @tracked pickup;
    @tracked dropoff;
    @tracked updated_by;
    @tracked created_by;
    @tracked created_at;
    @tracked updated_at;
    @tracked scheduled_at;
    @tracked without_driver;
    @tracked status;
    @tracked type;
    @tracked orderConfig;
    @tracked bulkSearchValue = '';
    @tracked bulk_query = '';
    /** Dispatch Grid is the default landing view; Map/Table/Board remain one click away. */
    @tracked layout = 'grid';
    /** Active Dispatch Grid date (YYYY-MM-DD or 'all'); null means today. */
    @tracked date = null;
    @tracked isFutureLimoDrawerOpen = false;

    /** Ask AI dispatch assistant state (kept on the controller so it survives close/open). */
    @tracked isAiDrawerOpen = false;
    @tracked aiMessages = [];
    @tracked aiFocusRequest = null;

    /** action buttons */
    get actionButtons() {
        return [
            {
                icon: 'refresh',
                onClick: this.orderActions.refresh,
                helpText: this.intl.t('common.refresh'),
            },
            {
                text: this.intl.t('common.new'),
                type: 'primary',
                icon: 'plus',
                onClick: this.orderActions.transition.create,
            },
            {
                text: this.intl.t('common.export'),
                icon: 'long-arrow-up',
                iconClass: 'rotate-icon-45',
                wrapperClass: 'hidden md:flex',
                onClick: this.orderActions.export,
            },
            {
                text: this.intl.t('common.import'),
                icon: 'file-import',
                wrapperClass: 'hidden md:flex',
                onClick: () => this.orderActions.importOrders({ onImportComplete: this.orderActions.refresh }),
            },
        ];
    }

    /** bulk actions */
    get bulkActions() {
        return [
            {
                label: this.intl.t('common.cancel-resource', { resource: this.intl.t('resource.orders') }),
                icon: 'ban',
                fn: this.orderActions.bulkCancel,
            },
            {
                label: this.intl.t('common.delete-resource', { resource: this.intl.t('resource.orders') }),
                icon: 'trash',
                class: 'text-red-500',
                fn: this.orderActions.bulkDelete,
            },
            { separator: true },
            {
                label: this.intl.t('common.dispatch-orders'),
                icon: 'rocket',
                fn: this.orderActions.bulkDispatch,
            },
            {
                label: this.intl.t('common.assign-drivers'),
                icon: 'user-plus',
                fn: this.orderActions.bulkAssignDriver,
            },
        ];
    }

    /** columns */
    get columns() {
        return [
            {
                sticky: true,
                label: this.intl.t('column.id'),
                valuePath: 'public_id',
                cellComponent: 'table/cell/link-to',
                route: 'operations.orders.index.details',
                onLinkClick: this.orderActions.transition.view,
                permission: 'fleet-ops view order',
                resizable: true,
                sortable: true,
                filterable: true,
                filterComponent: 'filter/string',
            },
            {
                label: this.intl.t('column.route-type'),
                valuePath: 'payload.waypoints.length',
                cellComponent: 'cell/order-route-type',
                cellClassNames: 'overflow-visible',
                resizable: true,
            },
            {
                label: this.intl.t('column.internal-id'),
                valuePath: 'internal_id',
                cellComponent: 'click-to-copy',
                hidden: true,
                resizable: true,
                sortable: true,
                filterable: true,
                filterComponent: 'filter/string',
            },
            {
                label: this.intl.t('column.payload'),
                valuePath: 'payload.public_id',
                cellComponent: 'click-to-copy',
                resizable: true,
                hidden: true,
                filterable: true,
                filterLabel: 'Trip ID',
                filterParam: 'payload',
                filterComponent: 'filter/string',
            },
            {
                label: this.intl.t('column.driver-assigned'),
                cellComponent: 'cell/driver-name',
                valuePath: 'driver_assigned',
                modelPath: 'driver_assigned',
                resizable: true,
                sortable: true,
                filterable: true,
                filterComponent: 'filter/model',
                filterComponentPlaceholder: 'Select driver for order',
                filterParam: 'driver',
                model: 'driver',
            },
            {
                label: this.intl.t('column.pickup'),
                valuePath: 'pickupName',
                cellComponent: 'table/cell/base',
                resizable: true,
                sortable: true,
                filterable: true,
                filterComponent: 'filter/model',
                filterOptionLabel: 'address',
                filterComponentPlaceholder: 'Select order pickup location',
                filterParam: 'pickup',
                modelNamePath: 'address',
                model: 'place',
            },
            {
                label: this.intl.t('column.dropoff'),
                valuePath: 'dropoffName',
                cellComponent: 'table/cell/base',
                resizable: true,
                sortable: true,
                filterable: true,
                filterComponent: 'filter/model',
                filterComponentPlaceholder: 'Select order dropoff location',
                filterParam: 'dropoff',
                modelNamePath: 'address',
                model: 'place',
            },
            {
                label: this.intl.t('column.customer'),
                valuePath: 'customer.name',
                cellComponent: 'table/cell/base',
                resizable: true,
                sortable: true,
                hidden: false,
                filterable: true,
                filterComponent: 'filter/model',
                filterComponentPlaceholder: 'Select order customer',
                filterParam: 'customer',
                model: 'customer',
            },
            {
                label: this.intl.t('column.vehicle-assigned'),
                cellComponent: 'cell/vehicle-name',
                valuePath: 'vehicle_assigned.display_name',
                modelPath: 'vehicle_assigned',
                showOnlineIndicator: true,
                hidden: true,
                resizable: true,
                sortable: true,
                filterable: true,
                filterComponent: 'filter/model',
                filterComponentPlaceholder: 'Select vehicle for order',
                filterParam: 'vehicle',
                modelNamePath: 'display_name',
                model: 'vehicle',
            },
            {
                label: this.intl.t('column.facilitator'),
                valuePath: 'facilitator.name',
                cellComponent: 'table/cell/base',
                resizable: true,
                hidden: true,
                sortable: true,
                filterable: true,
                filterComponent: 'filter/model',
                filterComponentPlaceholder: 'Select order facilitator',
                filterParam: 'facilitator',
                model: 'vendor',
            },
            {
                label: this.intl.t('column.scheduled-at'),
                valuePath: 'scheduledAt',
                cellComponent: 'cell/pickup-time',
                sortParam: 'scheduled_at',
                filterParam: 'scheduled_at',
                resizable: true,
                sortable: true,
                filterable: true,
                filterComponent: 'filter/date',
            },
            {
                label: this.intl.t('column.items'),
                cellComponent: 'table/cell/base',
                valuePath: 'item_count',
                resizable: true,
                hidden: true,
            },
            {
                label: this.intl.t('column.transaction'),
                cellComponent: 'table/cell/base',
                valuePath: 'transaction_amount',
                resizable: true,
                hidden: true,
                sortable: true,
            },
            {
                label: this.intl.t('column.tracking'),
                valuePath: 'tracking_number.tracking_number',
                cellComponent: 'click-to-copy',
                resizable: true,
                sortable: true,
                filterable: true,
                filterComponent: 'filter/string',
            },
            {
                label: this.intl.t('column.type'),
                valuePath: 'type',
                resizable: true,
                humanize: true,
                sortable: true,
                filterable: true,
                filterComponent: 'filter/model',
                model: 'order-config',
                filterComponentPlaceholder: 'Filter by order config',
            },
            {
                label: this.intl.t('column.status'),
                valuePath: 'status',
                cellComponent: 'table/cell/status',
                resizable: true,
                sortable: true,
                filterable: true,
                filterComponent: 'filter/multi-option',
                fetchUri: 'orders/statuses',
            },
            {
                label: this.intl.t('column.created-at'),
                valuePath: 'createdAt',
                sortParam: 'created_at',
                filterParam: 'created_at',
                resizable: true,
                sortable: true,
                filterable: true,
                filterComponent: 'filter/date',
            },
            {
                label: this.intl.t('column.updated-at'),
                valuePath: 'updatedAt',
                sortParam: 'updated_at',
                filterParam: 'updated_at',
                resizable: true,
                sortable: true,
                hidden: true,
                filterable: true,
                filterComponent: 'filter/date',
            },
            {
                label: this.intl.t('column.created-by'),
                valuePath: 'created_by_name',
                resizable: true,
                hidden: true,
                filterable: true,
                filterComponent: 'filter/model',
                filterComponentPlaceholder: 'Select user',
                filterParam: 'created_by',
                model: 'user',
            },
            {
                label: this.intl.t('column.updated-by'),
                valuePath: 'updated_by_name',
                resizable: true,
                hidden: true,
                filterable: true,
                filterComponent: 'filter/model',
                filterComponentPlaceholder: 'Select user',
                filterParam: 'updated_by',
                model: 'user',
            },
            {
                label: '',
                cellComponent: 'table/cell/base',
                filterParam: 'without_driver',
                filterComponent: 'filter/checkbox',
                filterLabel: 'Without Driver Assigned',
                noFilterLabel: true,
                filterable: true,
                hidden: true,
            },
            {
                label: '',
                cellComponent: 'table/cell/dropdown',
                ddButtonText: false,
                ddButtonIcon: 'ellipsis-h',
                ddButtonIconPrefix: 'fas',
                ddMenuLabel: this.intl.t('common.resource-actions', { resource: this.intl.t('resource.order') }),
                cellClassNames: 'overflow-visible',
                wrapperClass: 'flex items-center justify-end mx-2',
                sticky: 'right',
                width: 60,
                actions: [
                    {
                        label: this.intl.t('common.view-resource', { resource: this.intl.t('resource.order') }),
                        icon: 'eye',
                        fn: this.orderActions.transition.view,
                        permission: 'fleet-ops view order',
                    },
                    {
                        label: this.intl.t('common.dispatch-order'),
                        icon: 'paper-plane',
                        fn: this.orderActions.dispatch,
                        permission: 'fleet-ops dispatch order',
                        isVisible: (order) => order.canBeDispatched,
                    },
                    {
                        label: this.intl.t('common.cancel-resource', { resource: this.intl.t('resource.order') }),
                        icon: 'ban',
                        fn: this.orderActions.cancel,
                        permission: 'fleet-ops cancel order',
                    },
                    {
                        separator: true,
                    },
                    {
                        label: this.intl.t('common.delete-resource', { resource: this.intl.t('resource.order') }),
                        icon: 'trash',
                        fn: this.orderActions.delete,
                        permission: 'fleet-ops delete order',
                    },
                ],
                sortable: false,
                filterable: false,
                resizable: false,
                searchable: false,
            },
        ];
    }

    constructor() {
        super(...arguments);
        this.orderSocketEvents.startCompany();
        if (typeof window !== 'undefined') {
            window.addEventListener('keydown', this.handleAiShortcut);
        }
    }

    /** Alt + L toggles the Ask AI drawer while on the orders screen. Uses event.code so macOS Option+L (¬) works. */
    @action
    handleAiShortcut(event) {
        if (!event.altKey || event.ctrlKey || event.metaKey || event.code !== 'KeyL') {
            return;
        }
        const routeName = this.hostRouter.currentRouteName || '';
        if (!routeName.includes('operations.orders.index')) {
            return;
        }
        event.preventDefault();
        this.toggleAiDrawer();
    }

    @action
    toggleAiDrawer() {
        if (!this.isAiDrawerOpen && this.layout !== 'grid') {
            // The assistant docks beside the Dispatch Grid.
            this.changeLayout('grid');
        }
        this.isAiDrawerOpen = !this.isAiDrawerOpen;
    }

    @action
    closeAiDrawer() {
        this.isAiDrawerOpen = false;
    }

    @action
    setAiMessages(messages) {
        this.aiMessages = messages;
    }

    /** Grid date passed to Ask AI as context: a specific YYYY-MM-DD, else null (today / all dates). */
    get aiGridDate() {
        return /^\d{4}-\d{2}-\d{2}$/.test(this.date || '') ? this.date : null;
    }

    /**
     * After an approved Ask AI action: show the order's day in the grid, reload
     * the orders, then highlight the affected row.
     */
    @action
    async onAiActionExecuted(result = {}) {
        if (this.layout !== 'grid') {
            this.changeLayout('grid');
        }
        if (/^\d{4}-\d{2}-\d{2}$/.test(result.date || '')) {
            const now = new Date();
            const today = `${now.getFullYear()}-${String(now.getMonth() + 1).padStart(2, '0')}-${String(now.getDate()).padStart(2, '0')}`;
            this.setGridDate(result.date === today ? null : result.date);
        }
        try {
            await this.orderActions.refresh();
        } catch {
            // A failed refresh shouldn't hide the success; live socket updates will catch up.
        }
        if (result.order_public_id) {
            this.aiFocusRequest = { publicId: result.order_public_id, at: Date.now() };
        }
    }

    /** Highlight the order's grid row and open the existing order details drawer. */
    @action
    openOrderFromAi(publicId) {
        if (!publicId) {
            return;
        }
        if (this.layout !== 'grid') {
            this.changeLayout('grid');
        }
        this.aiFocusRequest = { publicId, at: Date.now() };
        return this.orderActions.transition.view(publicId);
    }

    @action setGridDate(date) {
        this.date = date || null;
    }

    @action changeLayout(mode) {
        this.layout = mode;

        if (mode === 'table') {
            this.isSearchVisible = false;
        }
    }

    @action
    toggleFutureLimoDrawer() {
        if (this.isFutureLimoDrawerOpen) {
            this.closeFutureLimoDrawer();
            return;
        }
        this.isFutureLimoDrawerOpen = true;
        this.setupDrawerEscListener();
        this.pushDrawerHistoryEntry();
    }

    @action
    closeFutureLimoDrawer() {
        this.isFutureLimoDrawerOpen = false;
        this.teardownDrawerEscListener();
        this.popDrawerHistoryEntry();
    }

    /* Mobile Back button / swipe-back closes the Booking drawer instead of leaving the Orders view.
       Phones and touch devices only, so desktop history behaviour is unchanged. */
    drawerHistoryPushed = false;

    get usesDrawerHistory() {
        return typeof window !== 'undefined' && typeof window.matchMedia === 'function' && window.matchMedia('(max-width: 639px), (pointer: coarse)').matches;
    }

    pushDrawerHistoryEntry() {
        if (this.drawerHistoryPushed || !this.usesDrawerHistory) return;
        // Same URL, Ember's own {path, uuid} kept, so the router treats Back as a no-op.
        window.history.pushState({ ...(window.history.state ?? {}), futureLimoDrawer: true }, '', window.location.href);
        this.drawerHistoryPushed = true;
        window.addEventListener('popstate', this.handleDrawerPopState);
    }

    /** Closed by X, Esc or backdrop: drop our history entry so Back still leaves the page on the next press. */
    popDrawerHistoryEntry() {
        if (!this.drawerHistoryPushed) return;
        this.drawerHistoryPushed = false;
        window.removeEventListener('popstate', this.handleDrawerPopState);
        if (window.history.state?.futureLimoDrawer) {
            window.history.back();
        }
    }

    @action
    handleDrawerPopState() {
        // Back already removed our entry: close without calling history.back() again.
        this.drawerHistoryPushed = false;
        window.removeEventListener('popstate', this.handleDrawerPopState);
        if (this.isFutureLimoDrawerOpen) {
            this.isFutureLimoDrawerOpen = false;
            this.teardownDrawerEscListener();
        }
    }

    @action
    handleDrawerKeyDown(event) {
        if (event.key === 'Escape' || event.keyCode === 27) {
            this.closeFutureLimoDrawer();
        }
    }

    setupDrawerEscListener() {
        if (typeof window !== 'undefined') {
            window.addEventListener('keydown', this.handleDrawerKeyDown);
        }
    }

    teardownDrawerEscListener() {
        if (typeof window !== 'undefined') {
            window.removeEventListener('keydown', this.handleDrawerKeyDown);
        }
    }

    willDestroy() {
        super.willDestroy(...arguments);
        this.teardownDrawerEscListener();
        if (typeof window !== 'undefined') {
            window.removeEventListener('keydown', this.handleAiShortcut);
            window.removeEventListener('popstate', this.handleDrawerPopState);
        }
    }
}
