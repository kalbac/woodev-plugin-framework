/**
 * Turns the definition and the rows on screen into what WooCommerce's `TableCard` takes: headers, and one line of
 * cells per row.
 *
 * `TableCard` has no notion of nested rows and gives a `<tr>` no attributes, so an expanded row's children are
 * ordinary lines placed right after it, marked by an indented first cell, and "loading", "failed" and "show more"
 * are lines too. Two utility columns may lead the declared ones: the expand buttons (when the definition declares
 * children) and the selection checkboxes (when bulk actions are available).
 *
 * @package woodev-plugin-framework
 */

import type { ReactNode } from 'react';
import { Button, Popover, Spinner } from '@wordpress/components';
import { useLayoutEffect, useState } from '@wordpress/element';
import { busyLabel, isRowBusy, waitingLine } from './activity/busy';
import { cellText, renderCell } from './cells';
import { MESSAGE_KEYS, fillMessage, firstMessage, joinLabel, message } from './messages';
import { searchFilter } from './query';
import type { Selection } from './selection';
import { STYLES } from './styles';
import type { AdminRecord, Column, Definition, Facet, Filter, FilterValue, Messages, RecordsQuery } from './types';
import type { ChildrenState } from './use-records';
import type { TableCell, TableHeader } from './wc-runtime';

/** Header keys of the utility columns; a column id is a slug and cannot start with an underscore. */
export const EXPAND_COLUMN = '_expand';
export const SELECT_COLUMN = '_select';

export interface TableLine {
	/** Stable across reads, so the row's DOM (and keyboard focus inside it) survives a re-render. */
	key: string;
	cells: TableCell[];
}

export interface TableModelInput {
	definition: Definition;
	messages: Messages;
	rows: AdminRecord[];
	children: Record< string, ChildrenState >;
	expanded: string[];
	/** `null` when the table has no selection column. */
	selection: Selection | null;
	onToggle: ( parentId: string ) => void;
	onMoreChildren: ( parentId: string ) => void;
	renderActions: ( row: AdminRecord, rowKey: string ) => ReactNode;
}

const EMPTY_CELL: TableCell = { display: null, value: '' };

function cell( display: ReactNode ): TableCell {
	return { display, value: '' };
}

/**
 * The column that names a row: the first one the definition marks `required`, else the first. It is the table's row header, and in a
 * child row (a variation, a note) it is the one that is indented — a photo column in front of it stays in its place.
 *
 * @param definition The table's definition.
 */
export function nameColumnIndex( definition: Definition ): number {
	return Math.max( 0, definition.columns.findIndex( ( column ) => column.required ) );
}

function rowName( definition: Definition, row: AdminRecord ): string {
	return cellText( definition.columns.map( ( column ) => row.cells[ column.id ] ) );
}

/** Rows a checkbox can select: the row itself and, for an expanded parent, its loaded children — a busy row is blocked, so it is not one. */
function selectableFamily( row: AdminRecord, children: ChildrenState | undefined ): string[] {
	return [ row, ...( children?.rows ?? [] ) ]
		.filter( ( member ) => member.selectable && ! isRowBusy( member ) )
		.map( ( member ) => member.id );
}

/**
 * Ids of every row on screen: top-level rows and the loaded children of expanded ones.
 *
 * @param rows     Top-level rows.
 * @param children Child rows by parent id.
 */
export function visibleRowIds( rows: AdminRecord[], children: Record< string, ChildrenState > ): string[] {
	return rows.flatMap( ( row ) => [ row.id, ...( children[ row.id ]?.rows ?? [] ).map( ( child ) => child.id ) ] );
}

function selectableIds( input: Pick< TableModelInput, 'rows' | 'children' > ): string[] {
	return input.rows.flatMap( ( row ) => selectableFamily( row, input.children[ row.id ] ) );
}

interface ExpandButtonProps {
	isOpen: boolean;
	/** The accessible name: the verb and the row's name. */
	label: string;
	/** The tooltip: the verb alone («Показать варианты»). */
	title: string;
	onClick: () => void;
}

/** A chevron icon button (right while the row is closed, down while it is open), not a text glyph. */
function ExpandButton( { isOpen, label, title, onClick }: ExpandButtonProps ) {
	return (
		<Button
			className="woodev-records__expand"
			icon={ <span className={ `dashicons dashicons-arrow-${ isOpen ? 'down' : 'right' }-alt2` } aria-hidden="true" /> }
			label={ label }
			showTooltip={ false }
			title={ title === '' ? undefined : title }
			aria-expanded={ isOpen }
			onClick={ onClick }
		/>
	);
}

interface CheckboxProps {
	label: string;
	checked: boolean;
	indeterminate?: boolean;
	disabled?: boolean;
	onChange: ( checked: boolean ) => void;
}

function Checkbox( { label, checked, indeterminate = false, disabled = false, onChange }: CheckboxProps ) {
	const markMixed = ( input: HTMLInputElement | null ) => {
		if ( input ) {
			input.indeterminate = indeterminate;
		}
	};

	return (
		<input
			type="checkbox"
			ref={ markMixed }
			aria-label={ label }
			checked={ checked }
			disabled={ disabled }
			onChange={ ( event ) => onChange( event.target.checked ) }
		/>
	);
}

function expandCell( input: TableModelInput, row: AdminRecord ): TableCell {
	if ( ! row.has_children ) {
		return EMPTY_CELL;
	}

	const isOpen = input.expanded.includes( row.id );
	const verb = message( input.messages, isOpen ? MESSAGE_KEYS.collapse : MESSAGE_KEYS.expand );

	return cell(
		<ExpandButton
			isOpen={ isOpen }
			label={ joinLabel( verb, rowName( input.definition, row ) ) }
			title={ verb }
			onClick={ () => input.onToggle( row.id ) }
		/>
	);
}

function selectCell( input: TableModelInput, row: AdminRecord, family: string[] ): TableCell {
	const selection = input.selection as Selection;
	const label = joinLabel( message( input.messages, MESSAGE_KEYS.selectRow ), rowName( input.definition, row ) );

	return cell(
		<Checkbox
			label={ label }
			// Every row under the filter is selected, the rows on screen — a variation opened later included — with it.
			checked={ selection.selectedIds.includes( row.id ) || ( selection.matching && row.selectable ) }
			// A row with a process in flight is blocked, its checkbox included (as in «Заказы доставки»).
			disabled={ ! row.selectable || isRowBusy( row ) }
			onChange={ ( checked ) => selection.set( family, checked ) }
		/>
	);
}

/**
 * The column that holds a busy row's marker: the actions column, else the last one. Never a pinned column — a sticky cell is the
 * containing block of an absolutely positioned child, and the bar must run along the whole row.
 */
function markerColumnIndex( definition: Definition ): number {
	const actions = definition.columns.findIndex( ( column ) => column.cell_type === 'actions' );

	return actions >= 0 ? actions : definition.columns.length - 1;
}

/**
 * A busy row's bottom progress bar (#1937): rendered in a non-sticky cell so `tr:has( .woodev-records__row-busy )` runs
 * along the whole row without covering any column's text (#2266 D8).
 */
function BusyBar() {
	return <span className="woodev-records__row-busy" aria-hidden="true" />;
}

function dataCells( input: TableModelInput, row: AdminRecord, key: string, isChild: boolean ): TableCell[] {
	const named = nameColumnIndex( input.definition );
	const busy = isRowBusy( row );
	const markerAt = busy ? markerColumnIndex( input.definition ) : -1;
	const busyText = busy ? busyLabel( row ) : '';
	const waiting = waitingLine( row );

	return input.definition.columns.map( ( column, index ) => {
		const body =
			column.cell_type === 'actions'
				? input.renderActions( row, key )
				: renderCell( column.cell_type, row.cells[ column.id ] );
		let content: ReactNode = body;
		if ( index === named && busyText !== '' ) {
			// A running process says what it is doing under the row's name, keeping the article and state readable (#2266 D8).
			content = (
				<>
					{ content }
					<span className="woodev-records__row-busy-label" role="status">
						{ busyText }
					</span>
				</>
			);
		} else if ( index === named && waiting !== '' ) {
			// A row that only waits stays usable: it says so under its name, covering no column.
			content = (
				<>
					{ content }
					<span className="woodev-records__row-waiting">{ waiting }</span>
				</>
			);
		}
		if ( index === markerAt ) {
			content = (
				<>
					<BusyBar />
					{ content }
				</>
			);
		}
		const indent = isChild && index === named;

		return cell( indent ? <span style={ STYLES.childCell }>{ content }</span> : content );
	} );
}

function leadCells( input: TableModelInput, expand: TableCell, select: TableCell ): TableCell[] {
	const lead: TableCell[] = [];

	if ( input.definition.children ) {
		lead.push( expand );
	}
	if ( input.selection ) {
		lead.push( select );
	}

	return lead;
}

function parentLine( input: TableModelInput, row: AdminRecord ): TableLine {
	const family = selectableFamily( row, input.children[ row.id ] );
	const select = input.selection ? selectCell( input, row, family ) : EMPTY_CELL;

	return {
		key: row.id,
		cells: [ ...leadCells( input, expandCell( input, row ), select ), ...dataCells( input, row, row.id, false ) ],
	};
}

function childLine( input: TableModelInput, parent: AdminRecord, child: AdminRecord ): TableLine {
	const key = `${ parent.id }/${ child.id }`;
	const select = input.selection ? selectCell( input, child, [ child.id ] ) : EMPTY_CELL;

	return { key, cells: [ ...leadCells( input, EMPTY_CELL, select ), ...dataCells( input, child, key, true ) ] };
}

/** A line that spans no data: its name column holds a status or a button, the rest stay empty. */
function noteLine( input: TableModelInput, key: string, content: ReactNode ): TableLine {
	const named = nameColumnIndex( input.definition );
	const data = input.definition.columns.map( ( _column, index ) =>
		index === named ? cell( <span style={ STYLES.childCell }>{ content }</span> ) : EMPTY_CELL
	);

	return { key, cells: [ ...leadCells( input, EMPTY_CELL, EMPTY_CELL ), ...data ] };
}

function childrenNote( input: TableModelInput, parent: AdminRecord, state: ChildrenState ): ReactNode {
	const more = () => input.onMoreChildren( parent.id );

	if ( state.status === 'loading' ) {
		return (
			<span role="status">
				<Spinner /> { message( input.messages, MESSAGE_KEYS.childrenLoading ) }
			</span>
		);
	}

	if ( state.status === 'error' ) {
		return (
			<span role="alert">
				{ state.message || message( input.messages, MESSAGE_KEYS.error ) }{ ' ' }
				<Button variant="link" onClick={ more }>
					{ message( input.messages, MESSAGE_KEYS.retry ) || '↻' }
				</Button>
			</span>
		);
	}

	if ( state.rows.length < state.total ) {
		return (
			<Button variant="link" onClick={ more }>
				{ message( input.messages, MESSAGE_KEYS.childrenMore ) || '…' }
			</Button>
		);
	}

	return null;
}

function childLines( input: TableModelInput, parent: AdminRecord ): TableLine[] {
	const state = input.children[ parent.id ];
	if ( ! state || ! input.expanded.includes( parent.id ) ) {
		return [];
	}

	const lines = state.rows.map( ( child ) => childLine( input, parent, child ) );
	const note = childrenNote( input, parent, state );

	return note === null ? lines : [ ...lines, noteLine( input, `${ parent.id }/_note`, note ) ];
}

/**
 * One line per row on screen, children right after their parent.
 *
 * @param input The table as it is on screen.
 */
export function buildLines( input: TableModelInput ): TableLine[] {
	return input.rows.flatMap( ( row ) => [ parentLine( input, row ), ...childLines( input, row ) ] );
}

/**
 * The «?» of a heading: PHP's sentence in a popover on hover and on keyboard focus. It is not a button, so a click on it only moves the
 * focus and never sorts the column.
 *
 * It is not `Tooltip`: a sortable heading is a `Button`, which is itself a tooltip anchor, and a `Tooltip` inside another one renders
 * its child alone (`isNestedInTooltip` in `@wordpress/components`) — the mark showed nothing. A popover has no such rule; its look is
 * the tooltip's ({@see ./style.scss}).
 *
 * @param help PHP's sentence.
 */
function HelpMark( { help }: { help: string } ) {
	const [ anchor, setAnchor ] = useState< HTMLSpanElement | null >( null );
	const [ shown, setShown ] = useState( false );
	const show = () => setShown( true );
	const hide = () => setShown( false );

	return (
		<>
			<span
				ref={ setAnchor }
				className="woodev-records__help"
				tabIndex={ 0 }
				role="img"
				aria-label={ help }
				onMouseEnter={ show }
				onMouseLeave={ hide }
				onFocus={ show }
				onBlur={ hide }
				onClick={ ( event ) => event.stopPropagation() }
				onKeyDown={ ( event ) => {
					if ( event.key === 'Enter' || event.key === ' ' ) {
						event.preventDefault();
						event.stopPropagation();
					}
				} }
			>
				?
			</span>
			{ shown && (
				<Popover
					anchor={ anchor }
					className="woodev-records__help-tip"
					placement="top"
					focusOnMount={ false }
					animate={ false }
				>
					{ help }
				</Popover>
			) }
		</>
	);
}

/**
 * A heading with its «?»: the sentence PHP wrote for the column — what it shows and in which format — on hover and on keyboard focus.
 *
 * @param label The column's label.
 * @param help  PHP's sentence.
 */
export function HeadingWithHelp( { label, help }: { label: string; help: string } ) {
	const [ labelNode, setLabelNode ] = useState< HTMLSpanElement | null >( null );
	const [ heading, setHeading ] = useState< HTMLTableCellElement | null >( null );

	useLayoutEffect( () => {
		setHeading( labelNode?.closest( 'th' ) ?? null );
	}, [ labelNode ] );

	// WooCommerce reuses the label in its column menu. Keep the help beside its name in a table heading, and omit it in the menu.
	return (
		<span ref={ setLabelNode } className="woodev-records__heading">
			{ label }
			{ heading && <HelpMark help={ help } /> }
		</span>
	);
}

function columnHeader( column: Column, messages: Messages ): TableHeader {
	const help = column.help ?? '';
	const header: TableHeader = {
		key: column.id,
		label: help === '' ? column.label : <HeadingWithHelp label={ column.label } help={ help } />,
		isSortable: column.sort_key !== null,
		isLeftAligned: column.align !== 'right',
		isNumeric: column.align === 'right',
		required: column.required,
		visible: column.visible,
		// WooCommerce puts this class on the header and on every cell of the column: the stylesheet sizes a column by it.
		cellClassName: `woodev-records__col woodev-records__col-${ column.id }`,
	};
	const fallbackName = column.cell_type === 'actions' ? message( messages, MESSAGE_KEYS.actionsColumn ) : '';

	if ( column.label === '' && fallbackName !== '' ) {
		header.screenReaderLabel = fallbackName;
	}

	// A label with «?» is an element, and WooCommerce names a sortable column in «Sort by %s» only from a string (#2274).
	if ( help !== '' && column.label !== '' && header.isSortable ) {
		header.screenReaderLabel = column.label;
	}

	return header;
}

function expandHeader( messages: Messages ): TableHeader {
	const name = firstMessage( messages, [ MESSAGE_KEYS.expandColumn, MESSAGE_KEYS.expand ] );
	const header: TableHeader = {
		key: EXPAND_COLUMN,
		label: '',
		required: true,
		cellClassName: 'woodev-records__col woodev-records__col-expand',
	};

	if ( name !== '' ) {
		header.screenReaderLabel = name;
	}

	return header;
}

/** The header is the "select all" checkbox itself, so it must not get a `screenReaderLabel` (that hides the label). */
function selectHeader( input: TableModelInput ): TableHeader {
	const selection = input.selection as Selection;
	const all = selectableIds( input );
	const chosen = all.filter( ( id ) => selection.selectedIds.includes( id ) );

	return {
		key: SELECT_COLUMN,
		required: true,
		cellClassName: 'woodev-records__col woodev-records__col-select',
		label: (
			<Checkbox
				label={ message( input.messages, MESSAGE_KEYS.selectAll ) }
				checked={ selection.matching || ( all.length > 0 && chosen.length === all.length ) }
				indeterminate={ chosen.length > 0 && chosen.length < all.length }
				disabled={ all.length === 0 }
				onChange={ ( checked ) => selection.set( all, checked ) }
			/>
		),
	};
}

/**
 * The headers of the table: utility columns first, then every declared column in PHP's order.
 *
 * @param input The table as it is on screen.
 */
export function buildHeaders( input: TableModelInput ): TableHeader[] {
	const lead: TableHeader[] = [];

	if ( input.definition.children ) {
		lead.push( expandHeader( input.messages ) );
	}
	if ( input.selection ) {
		lead.push( selectHeader( input ) );
	}

	return [ ...lead, ...input.definition.columns.map( ( column ) => columnHeader( column, input.messages ) ) ];
}

export interface SelectionBarInput {
	definition: Definition;
	messages: Messages;
	/** Top-level rows on screen. */
	rows: AdminRecord[];
	/** Loaded child rows by parent id. */
	childrenByParent: Record< string, ChildrenState >;
	selection: Selection;
	/** The table's own total: parent products, the unit of the table, so it matches the count above it. */
	total: number;
	/** The query on screen; the mode freezes it at the click. */
	query: RecordsQuery;
	facets: Record< string, Facet[] >;
}

/** A whole number written the way the page's own language writes it. */
function formatCount( value: number ): string {
	try {
		return new Intl.NumberFormat( document.documentElement.lang || undefined ).format( value );
	} catch ( error ) {
		return String( value );
	}
}

function optionLabel( filter: Filter, facets: Facet[], value: string ): string {
	return (
		filter.options.find( ( option ) => option.value === value )?.label ??
		facets.find( ( facet ) => facet.value === value )?.label ??
		value
	);
}

function filterValueText( filter: Filter, facets: Facet[], value: FilterValue ): string {
	if ( typeof value === 'boolean' ) {
		return value ? '✓' : '✕';
	}
	if ( typeof value === 'string' ) {
		return optionLabel( filter, facets, value );
	}
	if ( Array.isArray( value ) ) {
		return value.map( ( item ) => optionLabel( filter, facets, item ) ).join( ', ' );
	}

	return `${ value.from ?? '' } – ${ value.to ?? '' }`;
}

/**
 * The active filters in words — «Категория: Обувь · Состояние: Не связан» — so the merchant sees what «все» means before
 * choosing an action. Nothing is written when nothing narrows the table.
 *
 * @param input The table as it is on screen.
 */
function describeFilters( input: SelectionBarInput ): string {
	const { definition, facets, query } = input;
	const parts = definition.filters
		.filter( ( filter ) => filter.type !== 'search' && query.filters[ filter.id ] !== undefined )
		.map( ( filter ) => `${ filter.label }: ${ filterValueText( filter, facets[ filter.id ] ?? [], query.filters[ filter.id ] ) }` );
	const search = searchFilter( definition );

	if ( search && query.search !== '' ) {
		parts.push( `${ search.label }: «${ query.search }»` );
	}

	return parts.length === 0 ? '' : `«${ parts.join( ' · ' ) }»`;
}

/**
 * The Gmail pattern: once the header box has selected the whole page and the table holds more than the page shows, offer
 * every row under the filter; once taken, say so, name the filters, and offer the way back.
 *
 * Shown only when some bulk action declared `all_matching`, PHP sent the sentence for the state and the page holds no busy
 * row (`selection.matchingBlocked`). Unticking a row,
 * a new filter, search, page or account all end the mode (see `selection.ts`).
 *
 * @param input The table as it is on screen.
 */
export function SelectionBar( input: SelectionBarInput ) {
	const { definition, messages, rows, selection, total } = input;
	const supported = definition.bulk_actions.some(
		( action ) => action.scope === 'selection' && action.interaction !== 'link' && action.all_matching === true
	);

	if ( ! supported ) {
		return null;
	}

	if ( selection.matching ) {
		const text = fillMessage( message( messages, MESSAGE_KEYS.selectedAllMatching ), {
			count: formatCount( total ),
			filters: describeFilters( input ),
		} );

		return text === '' ? null : (
			<SelectionBarLine text={ text } action={ message( messages, MESSAGE_KEYS.clearSelection ) } onAction={ selection.clear } />
		);
	}

	const all = selectableIds( { rows, children: input.childrenByParent } );
	const pageSelected = all.length > 0 && all.every( ( id ) => selection.selectedIds.includes( id ) );
	const offer = fillMessage( message( messages, MESSAGE_KEYS.selectAllMatching ), { count: formatCount( total ) } );

	// A busy row on the page would be taken by the filter-wide mode, and no bulk action may touch it.
	if ( ! pageSelected || selection.matchingBlocked || total <= rows.length || offer === '' ) {
		return null;
	}

	return (
		<SelectionBarLine
			text={ fillMessage( message( messages, MESSAGE_KEYS.selectedPage ), { count: formatCount( rows.length ) } ) }
			action={ offer }
			onAction={ () =>
				selection.selectMatching( { filters: { ...input.query.filters }, search: input.query.search } )
			}
		/>
	);
}

interface SelectionBarLineProps {
	text: string;
	action: string;
	onAction: () => void;
}

function SelectionBarLine( { text, action, onAction }: SelectionBarLineProps ) {
	return (
		<div role="status" className="woodev-records__selection-bar" style={ STYLES.selectionBar }>
			{ text !== '' && <span>{ text }</span> }
			{ action !== '' && (
				<Button variant="link" onClick={ onAction }>
					{ action }
				</Button>
			) }
		</div>
	);
}
