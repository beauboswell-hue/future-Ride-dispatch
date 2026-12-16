import Service, { inject as service } from '@ember/service';
import { formatPickupTime, pickupTimezone } from '../utils/pickup-time';

/**
 * Ride Series actions shared by the Dispatch Grid right-click menu and the ride details Actions menu.
 * Backend: api/app/Http/Controllers/RideSeriesController.php (int/v1/orders/{id}/...).
 * A series is rides sharing meta.series_id; bulk create/cancel send one summary SMS, not one per ride.
 */

export const SERIES_FREQUENCIES = [
    { value: 'weekly', label: 'Weekly' },
    { value: 'biweekly', label: 'Every 2 weeks' },
    { value: 'daily', label: 'Daily' },
    { value: 'monthly', label: 'Monthly' },
];

export const SERIES_DURATIONS = [
    { value: '1m', label: '1 month' },
    { value: '2m', label: '2 months' },
    { value: '3m', label: '3 months' },
    { value: '6m', label: '6 months' },
    { value: '12m', label: '12 months' },
    { value: 'until_date', label: 'Until date…' },
];

const FREQUENCY_LABELS = Object.fromEntries(SERIES_FREQUENCIES.map((f) => [f.value, f.label]));

/** { id, frequency, sequence, label } for a ride in a series, else null. Accepts a model or a plain object. */
export function seriesOf(order) {
    let meta = order?.meta;
    if (typeof meta === 'string') {
        try {
            meta = JSON.parse(meta);
        } catch {
            meta = null;
        }
    }
    const id = meta && typeof meta === 'object' ? meta.series_id : null;
    if (!id) return null;
    const frequency = meta.series_frequency || null;
    const sequence = Number(meta.series_sequence) || null;
    const label = `${FREQUENCY_LABELS[frequency] ?? 'Repeating'} ride series${sequence ? ` · ride ${sequence}` : ''}`;
    return { id, frequency, sequence, label };
}

function orderKey(order) {
    return order?.public_id || order?.id;
}

function isClosed(order) {
    return ['completed', 'canceled', 'cancelled'].includes(String(order?.status || '').toLowerCase());
}

export default class RideSeriesService extends Service {
    @service modalsManager;
    @service fetch;
    @service notifications;
    @service orderActions;

    seriesOf(order) {
        return seriesOf(order);
    }

    canMakeSeries(order) {
        return Boolean(order) && !seriesOf(order) && String(order.status || '').toLowerCase() !== 'canceled';
    }

    canSkip(order) {
        if (!seriesOf(order) || isClosed(order)) return false;
        const at = order.scheduled_at ? new Date(order.scheduled_at) : null;
        return !at || at.getTime() > Date.now();
    }

    /** Make Series…: frequency/duration modal with a live server preview, then one POST. */
    makeSeries(order, { onDone } = {}) {
        if (!order) return;
        this.modalsManager.show('modals/make-ride-series', {
            title: 'Make Ride Series',
            acceptButtonText: 'Create rides',
            acceptButtonIcon: 'repeat',
            acceptButtonDisabled: true,
            order,
            orderKey: orderKey(order),
            frequency: 'weekly',
            duration: '3m',
            untilDate: '',
            confirm: async (modal) => {
                const duration = modal.getOption('duration');
                const body = { frequency: modal.getOption('frequency'), duration };
                if (duration === 'until_date') body.until_date = modal.getOption('untilDate');

                modal.startLoading();
                try {
                    const result = await this.fetch.post(`orders/${orderKey(order)}/make-series`, body);
                    this.notifications.success(result?.message || 'Ride series created.');
                    modal.done();
                    await this.afterChange(onDone, result);
                } catch (error) {
                    this.notifications.serverError(error);
                    modal.stopLoading();
                }
            },
        });
    }

    /** Cancel Series…: fetch the exact future count first, then confirm. */
    async cancelSeries(order, { onDone } = {}) {
        if (!seriesOf(order)) return;
        let info;
        try {
            info = await this.fetch.get(`orders/${orderKey(order)}/series`);
        } catch (error) {
            this.notifications.serverError(error);
            return;
        }
        const n = Number(info?.future_count) || 0;
        if (n === 0) {
            this.notifications.info('There are no future rides left to cancel in this series.');
            return;
        }

        this.modalsManager.confirm({
            title: 'Cancel Ride Series',
            body: `Cancel ${n} future ${n === 1 ? 'ride' : 'rides'} in this series? Past completed rides will be kept.`,
            acceptButtonText: `Cancel ${n} ${n === 1 ? 'ride' : 'rides'}`,
            acceptButtonType: 'danger',
            acceptButtonIcon: 'ban',
            declineButtonText: 'Keep series',
            confirm: async (modal) => {
                modal.startLoading();
                try {
                    const result = await this.fetch.post(`orders/${orderKey(order)}/cancel-series`, {});
                    if (result?.status === 'partial') {
                        this.notifications.warning(result.message);
                    } else {
                        this.notifications.success(result?.message || 'Ride series canceled.');
                    }
                    modal.done();
                    await this.afterChange(onDone, result);
                } catch (error) {
                    this.notifications.serverError(error);
                    modal.stopLoading();
                }
            },
        });
    }

    /** Skip This Ride: cancel only this occurrence. */
    skip(order, { onDone } = {}) {
        if (!seriesOf(order)) return;
        const when = formatPickupTime(order.scheduled_at, pickupTimezone(order), { full: true });
        const whenText = when ? ` on ${when}` : '';

        this.modalsManager.confirm({
            title: 'Skip This Ride',
            body: `Skip ${order.public_id}${whenText}? Only this ride is canceled; the rest of the series stays booked.`,
            acceptButtonText: 'Skip ride',
            acceptButtonType: 'danger',
            acceptButtonIcon: 'forward',
            confirm: async (modal) => {
                modal.startLoading();
                try {
                    const result = await this.fetch.post(`orders/${orderKey(order)}/skip`, {});
                    order.set?.('status', 'canceled');
                    this.notifications.success(result?.message || 'Ride skipped.');
                    modal.done();
                    await this.afterChange(onDone, result);
                } catch (error) {
                    this.notifications.serverError(error);
                    modal.stopLoading();
                }
            },
        });
    }

    async afterChange(onDone, result) {
        try {
            await this.orderActions.refresh?.();
        } catch {
            // live socket updates will catch up
        }
        if (typeof onDone === 'function') {
            onDone(result);
        }
    }
}
