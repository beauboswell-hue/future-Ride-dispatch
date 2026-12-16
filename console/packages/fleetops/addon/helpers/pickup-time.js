import { helper } from '@ember/component/helper';
import { formatPickupTime, pickupTimezone } from '../utils/pickup-time';

/** {{pickup-time order.scheduled_at order.meta full=true}}: the ride's pickup time in its pickup timezone, or null. */
export default helper(function pickupTime([scheduledAt, meta], options) {
    return formatPickupTime(scheduledAt, pickupTimezone({ meta }), options);
});
