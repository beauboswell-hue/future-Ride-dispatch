import Component from '@glimmer/component';
import { tracked } from '@glimmer/tracking';
import { action, set } from '@ember/object';
import { inject as service } from '@ember/service';
import { SERIES_FREQUENCIES, SERIES_DURATIONS } from '../../services/ride-series';

/**
 * Modals::MakeRideSeries — opened by the ride-series service.
 * Frequency/duration live on @options (read by the service's confirm); the preview line comes from
 * POST int/v1/orders/{id}/make-series with dry_run, so the count matches exactly what will be created.
 */
export default class ModalsMakeRideSeriesComponent extends Component {
    @service fetch;

    frequencies = SERIES_FREQUENCIES;
    durations = SERIES_DURATIONS;

    @tracked preview = null;
    @tracked anchorNote = null;
    @tracked error = null;
    @tracked isPreviewing = false;

    requestSeq = 0;

    constructor() {
        super(...arguments);
        this.refreshPreview();
    }

    get options() {
        return this.args.options;
    }

    get isUntil() {
        return this.options.duration === 'until_date';
    }

    get minUntilDate() {
        // A past ride's series starts at its next upcoming occurrence, so never offer dates before today.
        const seed = this.options.order?.scheduled_at ? new Date(this.options.order.scheduled_at) : null;
        const now = new Date();
        const at = seed && seed.getTime() > now.getTime() ? seed : now;
        if (at === seed) at.setDate(at.getDate() + 1);
        return `${at.getFullYear()}-${String(at.getMonth() + 1).padStart(2, '0')}-${String(at.getDate()).padStart(2, '0')}`;
    }

    @action setFrequency(event) {
        set(this.options, 'frequency', event.target.value);
        this.refreshPreview();
    }

    @action setDuration(event) {
        set(this.options, 'duration', event.target.value);
        this.refreshPreview();
    }

    @action setUntilDate(event) {
        set(this.options, 'untilDate', event.target.value);
        this.refreshPreview();
    }

    async refreshPreview() {
        const seq = ++this.requestSeq;
        set(this.options, 'acceptButtonDisabled', true);
        this.error = null;

        if (this.isUntil && !this.options.untilDate) {
            this.preview = null;
            this.anchorNote = null;
            this.error = 'Pick the last date for the series.';
            return;
        }

        const body = { frequency: this.options.frequency, duration: this.options.duration, dry_run: true };
        if (this.isUntil) body.until_date = this.options.untilDate;

        this.isPreviewing = true;
        try {
            const result = await this.fetch.post(`orders/${this.options.orderKey}/make-series`, body);
            if (seq !== this.requestSeq || this.isDestroying || this.isDestroyed) return;
            this.preview = result?.preview || null;
            this.anchorNote = result?.anchored ? result.anchor_note || null : null;
            set(this.options, 'acceptButtonText', result?.count ? `Create ${result.count} ${result.count === 1 ? 'ride' : 'rides'}` : 'Create rides');
            set(this.options, 'acceptButtonDisabled', !result?.count);
        } catch (error) {
            if (seq !== this.requestSeq || this.isDestroying || this.isDestroyed) return;
            this.preview = null;
            this.anchorNote = null;
            this.error = error?.message || error?.errors?.[0] || 'Could not preview this series.';
        } finally {
            if (seq === this.requestSeq && !this.isDestroying && !this.isDestroyed) {
                this.isPreviewing = false;
            }
        }
    }
}
