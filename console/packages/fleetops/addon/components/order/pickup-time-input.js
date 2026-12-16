import Component from '@glimmer/component';
import { tracked } from '@glimmer/tracking';
import { action } from '@ember/object';
import { editingPickupTimezone, fromZonedInputValue, toZonedInputValue, zonedDateString, zonedParts } from '../../utils/pickup-time';

/**
 * Date and time of a ride's pickup, typed in the pickup location's timezone.
 * @order is the ride; @onUpdate receives the new pickup time as a Date.
 */
export default class OrderPickupTimeInputComponent extends Component {
    @tracked date = '';
    @tracked time = '';

    constructor() {
        super(...arguments);
        this.readOrder();
    }

    get timezone() {
        return editingPickupTimezone(this.args.order);
    }

    get minDate() {
        return zonedDateString(new Date(), this.timezone);
    }

    /** "Local time at pickup (EST)"; the abbreviation follows the chosen date, so summer dates say EDT. */
    get zoneLabel() {
        const at = this.date ? fromZonedInputValue(`${this.date}T${this.time || '12:00'}`, this.timezone) : new Date();
        return `Local time at pickup (${zonedParts(at, this.timezone)?.zone ?? this.timezone})`;
    }

    readOrder() {
        const [date = '', time = ''] = toZonedInputValue(this.args.order?.scheduled_at, this.timezone).split('T');
        this.date = date;
        this.time = time;
    }

    emit() {
        const at = this.date ? fromZonedInputValue(`${this.date}T${this.time || '00:00'}`, this.timezone) : null;
        if (at) {
            this.args.onUpdate?.(at);
        }
    }

    @action update(field, { target }) {
        this[field] = target.value;
        if (field === 'time' && target.value && !this.date) {
            this.date = this.minDate; // a time alone means today
        }
        this.emit();
    }

    /** The pickup was picked or changed. */
    @action onTimezoneChange() {
        if (this.args.order?.isNew) {
            this.emit(); // keep what was typed: 1:30 PM stays 1:30 PM at the new pickup
        } else {
            this.readOrder(); // the booked moment stays; show it in the new timezone
        }
    }
}
