/**
 * Why each order of a bulk action did not go through (#2194): the server sends one reason per failed order
 * (`failures[]`, #872), and the error notice lists them in a collapsed «details».
 *
 * @package woodev-plugin-framework
 */

import { __, sprintf } from '@wordpress/i18n';
import type { BulkActionFailure, OrderRow } from './rest';

/** One failed order as the notice shows it: the server's reason plus what the row knows about the order. */
export interface BulkFailureLine extends BulkActionFailure {
	orderNumber: string;
	/** Empty when the order was not on the page; its number is then plain text. */
	editUrl: string;
}

/** Names each failed order from the rows that were on screen when the bulk action was sent. */
export function describeBulkFailures( failures: BulkActionFailure[], rows: OrderRow[] ): BulkFailureLine[] {
	return failures.map( ( failure ) => {
		const row = rows.find( ( candidate ) => candidate.id === failure.id );

		return {
			...failure,
			orderNumber: row ? row.order_number : String( failure.id ),
			editUrl: row ? row.edit_url : '',
		};
	} );
}

function OrderName( { line }: { line: BulkFailureLine } ) {
	const name = sprintf( __( 'Заказ %s', 'woodev-plugin-framework' ), line.orderNumber );

	return line.editUrl ? <a href={ line.editUrl }>{ name }</a> : <span>{ name }</span>;
}

/** The collapsed list under the error sentence of a bulk action. Nothing to list renders nothing. */
export function BulkFailureList( { lines }: { lines: BulkFailureLine[] } ) {
	if ( 0 === lines.length ) {
		return null;
	}

	return (
		<details className="woodev-orders-bulk-failures">
			<summary>{ __( 'Причины по заказам', 'woodev-plugin-framework' ) }</summary>
			<ul>
				{ lines.map( ( line ) => (
					<li key={ line.id }>
						<OrderName line={ line } />
						{ ' — ' }
						{ line.message }
					</li>
				) ) }
			</ul>
		</details>
	);
}
