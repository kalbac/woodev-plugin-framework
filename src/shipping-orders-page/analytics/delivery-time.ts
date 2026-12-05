/**
 * Which delivery time the «Аналитика» tab shows (#711, #1654): one definition for the whole screen, so the tile and the
 * carrier table never compare two different intervals. Until the status log (#1564) has seen an order from the carrier taking
 * the parcel to the buyer receiving it, that is order → completion date; from then on the exact handover → delivery.
 *
 * @package woodev-plugin-framework
 */

import { __ } from '@wordpress/i18n';
import type { AnalyticsMetrics, AnalyticsResponse } from './types';

/** Whether the period has an exact handover-to-delivery sample, so it replaces the order-to-delivery figure. */
export function hasExactTime( data: AnalyticsResponse ): boolean {
	return data.totals.current.handover_sample > 0;
}

export function deliveryTimeLabel( exact: boolean ): string {
	return exact
		? __( 'От передачи до вручения, дней', 'woodev-plugin-framework' )
		: __( 'От заказа до вручения, дней', 'woodev-plugin-framework' );
}

/** The same definition as a column heading: shorter, so it does not stand five lines tall in the eleven-column table. */
export function deliveryTimeColumnLabel( exact: boolean ): string {
	return exact
		? __( 'Срок с передачи, дней', 'woodev-plugin-framework' )
		: __( 'Срок с заказа, дней', 'woodev-plugin-framework' );
}

/** The average in days and how many delivered orders it is based on. */
export function deliveryTimeOf( metrics: AnalyticsMetrics, exact: boolean ): { days: number | null; sample: number } {
	return exact
		? { days: metrics.avg_days_handover_to_delivery, sample: metrics.handover_sample }
		: { days: metrics.avg_days_to_delivery, sample: metrics.time_sample };
}
