/**
 * Whether a row is busy: it has a process of its own in flight. One that says `keeps_row_open` — a wait the merchant may act
 * past — does not count: such a row stays usable and says what it waits for under its name (`waitingLine`).
 *
 * One answer for everything that must stop at once — the full-width bar along the row's bottom edge, the selection
 * checkbox and the action buttons — the way «Заказы доставки» blocks a row whose action is running.
 *
 * @package woodev-plugin-framework
 */

import type { AdminRecord } from '../types';
import type { ActivityProcess, ProcessState } from './types';

/** A process in these states is still going; `failed` and `completed` are history, not work. */
const IN_FLIGHT: ProcessState[] = [ 'queued', 'running', 'waiting' ];

function blocksRow( process: ActivityProcess ): boolean {
	return IN_FLIGHT.includes( process.state ) && ! process.keeps_row_open;
}

/** Whether a process is a wait that leaves its row usable. */
export function isOpenWait( process: ActivityProcess ): boolean {
	return IN_FLIGHT.includes( process.state ) && process.keeps_row_open === true;
}

/**
 * @param row The row.
 */
export function isRowBusy( row: Pick< AdminRecord, 'activity' > ): boolean {
	return ( row.activity?.processes ?? [] ).some( blocksRow );
}

/**
 * What a busy row says about itself: the label of its first process in flight, with an ellipsis («Импортируется…»).
 *
 * The label is PHP's. A busy row always has such a process (that is what busy means), so the only empty answer is a process
 * PHP gave no label.
 *
 * @param row The row.
 */
export function busyLabel( row: Pick< AdminRecord, 'activity' > ): string {
	const running = ( row.activity?.processes ?? [] ).find( blocksRow );
	const label = running?.label.replace( /[.…\s]+$/, '' ) ?? '';

	return label === '' ? '' : `${ label }…`;
}

/**
 * What a usable row that waits says under its name: the first wait, PHP's label and text. Empty for a busy row (its veil
 * speaks) and for a row that waits for nothing.
 *
 * @param row The row.
 */
export function waitingLine( row: Pick< AdminRecord, 'activity' > ): string {
	const wait = isRowBusy( row ) ? undefined : ( row.activity?.processes ?? [] ).find( isOpenWait );

	return wait ? [ wait.label, wait.text ].filter( ( part ) => part !== '' ).join( ': ' ) : '';
}

/**
 * The ids a bulk action may take: a row that started a process after it was ticked is still ticked, but it is blocked now.
 *
 * @param ids  The ticked ids.
 * @param rows Every row on screen, children included.
 */
export function withoutBusyRows( ids: string[], rows: AdminRecord[] ): string[] {
	const busy = new Set( rows.filter( isRowBusy ).map( ( row ) => row.id ) );

	return ids.filter( ( id ) => ! busy.has( id ) );
}

/**
 * Whether any row on screen is busy: «every row under the filter» would take it along, so that mode is off meanwhile.
 *
 * @param rows Every row on screen, children included.
 */
export function hasBusyRow( rows: AdminRecord[] ): boolean {
	return rows.some( isRowBusy );
}
