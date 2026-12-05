/**
 * Shipping orders page — mounted into WooCommerce's own admin app (`wc-admin`)
 * through `addFilter( 'woocommerce_admin_pages_list', ... )`, see `./index`.
 *
 * The table is `@woocommerce/components`' `TableCard` (Route B, `./wc-globals`),
 * not a hand-written `<table>` — sorting, pagination and the loading skeleton
 * are all `TableCard`'s own (`onSort`, `onPageChange`/`onQueryChange`,
 * `isLoading`). The carrier dimension #694 asked for is a `FilterPicker` ABOVE
 * the card — the control WooCommerce's own «Аналитика → Заказы» uses to switch
 * report scope («Показать: Все заказы»). Settled by the operator on the rig,
 * 08.09.2026, with both pages open side by side; the first implementation put a
 * `SelectControl` inside `TableCard`'s `actions` slot and that is now wrong.
 *
 * ⚠ Consequence worth knowing: `FilterPicker` is URL-driven. The chosen carrier
 * lives in the `carrier` query parameter, so the view is linkable and the
 * browser's back button works on it — the component navigates rather than
 * calling back with a value, so this page reads the carrier out of the query
 * and re-reads it on every history change.
 *
 * SP-10 increment 7 (D10/D11) adds the rest of the filter row beside it, all
 * URL-driven the same way: the «Период» picker (`./period-picker` — ours since
 * #855, because this page's default period is «всё время» and WooCommerce's own
 * picker has no such preset and no seam to add one) and `AdvancedFilters`
 * for delivery status / WC order status / tracking presence — the three D10
 * measured as actually reachable through `Orders_Controller`'s `after`,
 * `before`, `delivery_status`, `status` and `has_tracking` args (increment 6's
 * server half, already merged). No delivery-type filter: three hops ending in
 * the shipping zones, nothing to query. `filters.ts` carries the pure
 * URL <-> filter-state translation; this file only wires it to the components.
 *
 * Authored in JSX (automatic runtime — WP 6.6+).
 *
 * @package woodev-plugin-framework
 */

import { createPortal, useEffect, useRef, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import {
	Button,
	CheckboxControl,
	Dashicon,
	Modal,
	Notice,
	SearchControl,
	SelectControl,
	SnackbarList,
	Spinner,
	ToggleControl,
	Tooltip,
} from '@wordpress/components';
import { dispatch, useSelect } from '@wordpress/data';
import { store as noticesStore } from '@wordpress/notices';
import {
	fetchOrderPreview,
	fetchOrders,
	fetchToolbarActions,
	fetchSyncStatus,
	fetchBulkDocument,
	fetchOrderDocument,
	getProviders,
	getReachableDeliveryStatuses,
	performBulkOrderAction,
	performOrderAction,
} from './rest';
import { ActionInputModal } from './action-input-modal';
import { BulkFailureList, describeBulkFailures } from './bulk-failures';
import type { BulkFailureLine } from './bulk-failures';
import { ToolbarDialog } from './toolbar-dialog';
import { isPollCancelled, pollUntilReady } from './document-poll';
import type {
	BulkActionResult,
	OrderActionFieldError,
	OrderActionPayload,
	OrderDocument,
	OrderPreview,
	OrderRow,
	OrderRowAction,
	OrderRowCarrier,
	OrderRowCustomer,
	OrderRowDeliveryStatus,
	OrderRowFlag,
	OrderRowPayment,
	OrderRowTracking,
	OrdersScopeCounts,
	SkippedOrder,
	SyncStatusResponse,
	ToolbarActionButton,
} from './rest';
import {
	DELIVERY_STATUS_LABELS,
	formatOrderDate,
	formatSyncTimestamp,
	getStatusTone,
	hasTrackingNumber,
} from './columns';
import {
	ADVANCED_FILTERS_VALUE,
	ALL_CARRIERS,
	CARRIER_PARAM,
	DELIVERY_STATUS_NOT_PARAM,
	DELIVERY_STATUS_PARAM,
	FILTER_PARAM,
	HAS_PICKUP_POINT_PARAM,
	HAS_TRACKING_PARAM,
	NEW_SCOPE,
	ORDER_STATUS_NOT_PARAM,
	ORDER_STATUS_PARAM,
	SCOPE_PARAM,
	advancedFiltersToggleQuery,
	buildAdvancedFiltersConfig,
	filtersEqual,
	getCarrierFromQuery,
	getDeliveryStatusFromQuery,
	getDeliveryStatusNotFromQuery,
	getHasPickupPointFromQuery,
	getHasTrackingFromQuery,
	getMatchFromQuery,
	getOrderStatusFromQuery,
	getOrderStatusNotFromQuery,
	getScopeFromQuery,
	isAdvancedFiltersOpen,
	isExportedForScope,
	readDateFilters,
	scopeQuery,
} from './filters';
import type { UrlFilters } from './filters';
import { ExportsInProgressNotice } from './exports-in-progress';
import { MatchLabelScope } from './match-labels';
import PeriodPicker from './period-picker';
import { Pager, useFooterSlot } from '../admin-records/pager';
import OrderWizard from './order-wizard/order-wizard';
import type { SaveResult } from './order-wizard/types';
import type { WcFilterPickerConfig, WcTableHeader, WcTableRowCell } from './wc-globals';

/**
 * Rows per page: the smallest of WooCommerce's own page-size picker (25, 50, 75, 100). A page of any other size (it was 20) leaves the
 * picker's `<select>` with no matching option, so it shows its first one, 25, over a page of 20 rows (#1902).
 */
const DEFAULT_PER_PAGE = 25;

/**
 * The page sizes of WooCommerce's own picker. WooCommerce draws that picker only for a result of more rows than the smallest size,
 * so a result of 25 rows or fewer gets the page's own picker in the footer, with the same sizes (#1903).
 */
const PER_PAGE_SIZES = [ 25, 50, 75, 100 ];

/** The footer picker of a result of 25 rows or fewer draws no page arrows, so it needs none of the pager's sentences. */
const NO_PAGER_MESSAGES = {};

/**
 * The id of the «Документ формируется…» snackbar. Given a fixed id so the page can TAKE IT DOWN the moment the wait
 * ends — it used to stay on screen beside «Документ готов» (rig, 09.10.2026).
 */
const DOCUMENT_PENDING_NOTICE = 'woodev-document-pending';

/**
 * The date-range and `AdvancedFilters` query keys — every filter-row key that
 * belongs to neither `CARRIER_PARAM` nor `FILTER_PARAM`. Listed in both pickers'
 * `staticParams`.
 *
 * ⚠ NOT because an unlisted param would be dropped — it would not.
 * `FilterPicker.update()` re-asserts `staticParams` from the current query and
 * then calls `updateQueryString()`, which merges the WHOLE existing query
 * (`getNewPath()`); an unlisted param survives on its own. What `staticParams`
 * actually protects against is `getAllFilterParams()`, which explicitly sets
 * every param belonging to THIS picker's own config to `undefined` on each
 * update. Listing them is cheap and harmless either way, but the reason matters:
 * the earlier comment here claimed a contract the component does not have.
 */
const DATE_AND_ADVANCED_PARAMS = [
	'period',
	'compare',
	'before',
	'after',
	DELIVERY_STATUS_PARAM,
	DELIVERY_STATUS_NOT_PARAM,
	ORDER_STATUS_PARAM,
	ORDER_STATUS_NOT_PARAM,
	HAS_TRACKING_PARAM,
	HAS_PICKUP_POINT_PARAM,
];

/** Reads the URL query WooCommerce's navigation module currently reports, or `{}` when the module itself is unavailable. */
function getQuery(): Record<string, string | undefined> {
	return window.wc?.navigation?.getQuery() || {};
}

/** The query argument of an «Оформить доставку» link (`Orders_Registry::get_delivery_url()`, #2010). */
const DELIVERY_PARAM = 'deliver_order';

/** What the order wizard is open on: `orderId: null` creates; `forDelivery` — opened by an «Оформить доставку» link. */
interface WizardTarget {
	orderId: number | null;
	forDelivery?: boolean;
}

/** The wizard an «Оформить доставку» link asks for, or `null` for any other address. */
function deliveryTargetOfQuery( query: Record<string, string | undefined> ): WizardTarget | null {
	const orderId = Number( query[ DELIVERY_PARAM ] );

	return Number.isInteger( orderId ) && orderId > 0 ? { orderId, forDelivery: true } : null;
}

/** Builds one comparable snapshot of every URL-driven filter (`filters.ts`) from the current query. */
function readUrlFilters( query: Record<string, string | undefined> ): UrlFilters {
	const dateApi = window.wc?.date;
	const { after, before } = dateApi
		? readDateFilters( dateApi, query )
		: { after: '', before: '' };

	return {
		carrier: getCarrierFromQuery( query ),
		scope: getScopeFromQuery( query ),
		after,
		before,
		deliveryStatus: getDeliveryStatusFromQuery( query ),
		deliveryStatusNot: getDeliveryStatusNotFromQuery( query ),
		status: getOrderStatusFromQuery( query ),
		statusNot: getOrderStatusNotFromQuery( query ),
		hasTracking: getHasTrackingFromQuery( query ),
		hasPickupPoint: getHasPickupPointFromQuery( query ),
		match: getMatchFromQuery( query ),
	};
}

/** Debounce for the search box, ms. */
const SEARCH_DEBOUNCE_MS = 400;

/** `type` => short Russian label. `unknown` omits the prefix. */
const TYPE_LABELS: Record<string, string> = {
	courier: __( 'Курьер', 'woodev-plugin-framework' ),
	pickup: __( 'Пункт выдачи', 'woodev-plugin-framework' ),
	postal: __( 'Почта', 'woodev-plugin-framework' ),
};

/**
 * Renders the «Статус» cell: one WooCommerce-coloured badge carrying our
 * canonical status (#829) — `unknown` renders visibly as "Неизвестно", never
 * dressed up as a real state (it already carries its own canonical_label
 * from the server, so no special-casing is needed here).
 */
export function StatusCell( {
	deliveryStatus,
	cancelFailed = false,
	refusalRequested = false,
}: {
	deliveryStatus: OrderRowDeliveryStatus;
	cancelFailed?: boolean;
	refusalRequested?: boolean;
} ) {
	const tone = getStatusTone( deliveryStatus.canonical );
	const badge = (
		<span className={ `woodev-orders-status woodev-orders-status--${ tone }` }>
			{ deliveryStatus.canonical_label }
		</span>
	);

	// The carrier's own word (#829) lives in a hover tooltip, not a second
	// visible line — it stays valuable exactly when it carries something the
	// canonical status lost ("Неизвестно" / "Задержан на таможне"). No
	// tooltip at all when there is nothing to say, per the card: an empty
	// `raw_label` renders no `Tooltip`, never an empty one.
	const status = deliveryStatus.raw_label ? <Tooltip text={ deliveryStatus.raw_label }>{ badge }</Tooltip> : badge;

	// #1204: the carrier accepted the refusal — the parcel is coming back. Said under the status, not offered again.
	if ( refusalRequested ) {
		return (
			<>
				{ status }
				<span className="woodev-orders-cell__meta">
					<span className="woodev-orders-badge">
						{ __( 'Отказ оформлен, ждём возврата', 'woodev-plugin-framework' ) }
					</span>
				</span>
			</>
		);
	}

	if ( ! cancelFailed ) {
		return status;
	}

	// #1007: the order is cancelled in the shop, but the carrier kept the request alive. The
	// badge sits under the status (its own block line) and explains itself on hover.
	return (
		<>
			{ status }
			<span className="woodev-orders-cell__meta">
				<span
					className="woodev-orders-badge woodev-orders-badge--warn"
					title={ __( 'Заказ отменён в магазине, но перевозчик не отменил заявку — свяжитесь с перевозчиком', 'woodev-plugin-framework' ) }
				>
					{ __( 'Не отменена у перевозчика', 'woodev-plugin-framework' ) }
				</span>
			</span>
		</>
	);
}

/**
 * Renders the «Доставка» cell: an optional short type prefix, the resolved
 * destination (M1: pickup point first, else the formatted address), and the
 * method+total as the muted secondary line.
 */
function ShippingCell( { row }: { row: OrderRow } ) {
	const typeLabel = TYPE_LABELS[ row.type ];
	const destination = typeLabel
		? `${ typeLabel } · ${ row.shipping.destination_text }`
		: row.shipping.destination_text;

	return (
		<>
			<span>{ destination }</span>
			<span className="woodev-orders-cell__meta">
				{ row.shipping.method_title }: { row.shipping.formatted_total }
			</span>
		</>
	);
}

/**
 * Renders the «Покупатель» cell: name (linked when there is a user account),
 * email, and phone when present.
 */
function CustomerCell( { customer }: { customer: OrderRowCustomer } ) {
	return (
		<>
			<span>
				{ customer.user_edit_url ? (
					<a href={ customer.user_edit_url }>{ customer.name }</a>
				) : (
					customer.name
				) }
			</span>
			<span className="woodev-orders-cell__meta">{ customer.email }</span>
			{ customer.phone && (
				<span className="woodev-orders-cell__meta">{ customer.phone }</span>
			) }
		</>
	);
}

/**
 * Renders the «Оплата» cell: method + formatted total, with a soft warning
 * badge when the order still needs payment.
 *
 * ⚠ The total carries its OWN class on top of the shared meta one (#865). A
 * formatted price separates thousands with a space, so «3 980,00 ₽» breaks
 * across two lines the moment the column is narrower than the amount — which
 * is exactly what happened once #861 gave seeded orders real totals. The
 * shared `woodev-orders-cell__meta` cannot carry `white-space: nowrap`: the
 * «Доставка» cell renders a postal address through the same class and that one
 * MUST wrap. Hence a dedicated class rather than a rule on the shared one, and
 * rather than an `:nth-child()` on the cell — `TableCard` gives its cells no
 * per-column class, and adding the «Действие» column (#824) would shift any
 * positional selector.
 */
function PaymentCell( { payment }: { payment: OrderRowPayment } ) {
	return (
		<>
			<span>{ payment.method_title }</span>
			<span className="woodev-orders-cell__meta woodev-orders-amount">
				{ payment.formatted_total }
			</span>
			{ payment.needs_payment && (
				<span className="woodev-orders-badge woodev-orders-badge--warn">
					{ __( 'Ожидает оплаты', 'woodev-plugin-framework' ) }
				</span>
			) }
		</>
	);
}

/**
 * Renders the «Трек» cell: a link when the row carries a tracking number,
 * an em dash otherwise — the dash is this component's own display choice,
 * never something the row payload carries.
 */
function TrackingCell( { tracking, flags = [] }: { tracking: OrderRowTracking; flags?: OrderRowFlag[] } ) {
	const number = ! hasTrackingNumber( tracking ) ? (
		<span className="woodev-orders-cell__meta">—</span>
	) : tracking.url ? (
		<a href={ tracking.url } target="_blank" rel="noopener noreferrer">
			{ tracking.number }
		</a>
	) : (
		<span>{ tracking.number }</span>
	);

	if ( 0 === flags.length ) {
		return number;
	}

	// An icon flag sits on the number's own line; the rest hang below it as badges.
	const iconFlags = flags.filter( ( flag ) => flag.icon );
	const badgeFlags = flags.filter( ( flag ) => ! flag.icon );

	return (
		<>
			{ iconFlags.length > 0 ? (
				<span className="woodev-orders-tracking-line">
					{ number }
					{ iconFlags.map( ( flag ) => (
						<FlagIcon key={ flag.label } flag={ flag } />
					) ) }
				</span>
			) : (
				number
			) }
			{ badgeFlags.length > 0 && <RowFlags flags={ badgeFlags } /> }
		</>
	);
}

/**
 * The triangle-with-«!» glyph of `@wordpress/icons` (`error`), inlined: the package is only a transitive dependency
 * here, and one path is not worth declaring it.
 */
const WARNING_TRIANGLE_PATH =
	'M12.218 5.377a.25.25 0 0 0-.436 0l-7.29 12.96a.25.25 0 0 0 .218.373h14.58a.25.25 0 0 0 .218-.372l-7.29-12.96Zm-1.743-.735c.669-1.19 2.381-1.19 3.05 0l7.29 12.96a1.75 1.75 0 0 1-1.525 2.608H4.71a1.75 1.75 0 0 1-1.525-2.608l7.29-12.96ZM12.75 17.46h-1.5v-1.5h1.5v1.5Zm-1.5-3h1.5v-5h-1.5v5Z';

/**
 * A flag that declares an `icon` (s164): just the glyph in its tone's colour, on the tracking number's line. The
 * label is its accessible name, the tooltip is `title` when the carrier gave one, else the label. The `warning` icon
 * is a triangle with «!» (SVG); any other slug is the Dashicon of that name.
 */
export function FlagIcon( { flag }: { flag: OrderRowFlag } ) {
	const triangle = 'warning' === flag.icon;

	return (
		<span
			className={
				`woodev-orders-flag-icon woodev-orders-flag-icon--${ flag.tone } ` +
				( triangle ? 'woodev-orders-flag-icon--svg' : `dashicons dashicons-${ flag.icon }` )
			}
			role="img"
			aria-label={ flag.label }
			title={ flag.title || flag.label }
		>
			{ triangle && (
				<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" width="18" height="18" aria-hidden="true" focusable="false">
					<path fillRule="evenodd" clipRule="evenodd" d={ WARNING_TRIANGLE_PATH } />
				</svg>
			) }
		</span>
	);
}

/**
 * The badges a carrier plugin hangs under the tracking number (s164, `woodev_shipping_order_row_flags`) — small,
 * one per line, in the delivery badge's own tones. The server sends them sanitised and capped; `title` is a tooltip.
 */
export function RowFlags( { flags }: { flags: OrderRowFlag[] } ) {
	return (
		<ul className="woodev-orders-flags">
			{ flags.map( ( flag ) => (
				<li
					key={ flag.label }
					className={ `woodev-orders-flag woodev-orders-flag--${ flag.tone }` }
					title={ flag.title || undefined }
				>
					{ flag.label }
				</li>
			) ) }
		</ul>
	);
}

/**
 * One row's action-button state (#824), keyed by order id in the page's own
 * `actionRowStates`. `pendingAction` scopes the in-flight/disabled state to THIS row —
 * one order's export must not freeze every other row's buttons. `confirmingAction` is the
 * «Да / Нет» popover step a `destructive` action needs before it fires; both are cleared
 * together once the request settles (success or failure), so a row never gets stuck
 * showing a stale confirm after its own request already answered.
 */
interface RowActionState {
	pendingAction: string | null;
	confirmingAction: string | null;
}

/** A row currently has a pending action — shared by #873's busy marker and #874's `cb` disable. */
function isRowBusy( rowState?: RowActionState ): boolean {
	return Boolean( rowState?.pendingAction );
}

/**
 * The minimum a single-action call actually needs — `performAction`/`onActionClick`/
 * `confirmQuestion` never read anything else off the row. Widened from a bare `OrderRow`
 * (#824) to this narrower shape so #875's preview modal — which fetches an `OrderPreview`,
 * a DIFFERENT response shape — can drive the exact same functions on the exact same order
 * without a cast: `OrderPreview` carries `id` and `carrier` too, so it satisfies this
 * structurally.
 */
interface ActionableOrder {
	id: number;
	carrier: OrderRowCarrier | null;
}

/**
 * The icon of an action: the Dashicons slug the SERVER declared on the entry (`icon`, no `dashicons-` prefix), drawn
 * from the Dashicons font — the same vocabulary the order-edit metabox draws from its PHP view, so both surfaces show
 * one glyph per action. The built-in ones are declared in `Order_Actions` (export `upload`, update `update`,
 * cancel `remove`, edit `edit`, waybill `media-document`, barcode `tag` — the first three read out of the reference
 * plugins' own `orders-table.css`: `317`/`463`/`14f`); a carrier extra picks its own.
 *
 * ⚠ An action that declares none gets {@see FALLBACK_ACTION_ICON} — a neutral «run» glyph, never the settings gear
 * (operator, s164: *«шестерёнка — это настройки, а не действие»*). A locked «Редактировать» keeps its lock.
 */
const FALLBACK_ACTION_ICON = 'controls-play';

/** The Dashicons slug of an action's button; a slug the server did not send as a plain word is ignored. */
function actionIconSlug( action: OrderRowAction ): string {
	if ( action.disabled && EDIT_ACTION === action.action ) {
		return 'lock';
	}

	return 'string' === typeof action.icon && /^[a-z][a-z0-9-]*$/.test( action.icon )
		? action.icon
		: FALLBACK_ACTION_ICON;
}

/**
 * Associative background per action (operator, rig round 2): *«экспортировать — зелёная,
 * отменить — красная, обновить — оранжевая, скачать документ — серая, default — серая»*.
 *
 * The tone names map onto the SAME four WooCommerce colours the status badges already use
 * — measured off a live WooCommerce 11.1.0 `assets/css/admin.css` and documented in
 * `columns.ts`. Reusing them rather than picking fresh greens and reds is what keeps the
 * row reading as one palette instead of two.
 *
 * A document action (waybill/barcode) is grey by his rule; both are SP-7/SP-8 and do not
 * exist yet, so they would land on the default anyway — named here so the rule is legible
 * rather than implied.
 */
type ActionTone = 'go' | 'stop' | 'warn' | 'neutral';

/**
 * `cancel` is not listed: red is not a property of an action's NAME but of its `destructive` flag, so «Отменить»,
 * «Отменить вызов» and any carrier extra that declares `destructive` are drawn alike ({@see actionTone()}).
 */
const ACTION_TONES: Record< string, ActionTone > = {
	edit: 'neutral',
	export: 'go',
	update: 'warn',
	waybill: 'neutral',
	barcode: 'neutral',
};

const FALLBACK_ACTION_TONE: ActionTone = 'neutral';

/** A destructive action is always red; the rest keep the associative colour of their id. */
function actionTone( action: OrderRowAction ): ActionTone {
	return action.destructive ? 'stop' : ACTION_TONES[ action.action ] || FALLBACK_ACTION_TONE;
}

/**
 * Renders the «Действие» cell (#824) as a BUTTON GROUP, not a row of bare icons
 * (operator, rig round 2: *«кнопки должны быть кнопками»*). One action is a single square
 * button; two or more are pressed flush against each other with a visible divider
 * between them, and only the outer corners are rounded — the same 4px the status badges
 * use, so the two controls read as one family.
 *
 * ⚠ Inline, never stacked, and never text: both were rejected on the rig.
 *
 * ⚠ A destructive action confirms in a `Modal`, not a popover — the popover was rejected
 * outright. Still never `window.confirm()`: a native modal dialog blocks the page and the
 * browser automation the rig is verified with.
 *
 * ⚠ #873's busy-row marker lives HERE, not in a new cell of its own — a busy row is only
 * possible when it has an action in flight, and this cell already knows that
 * (`rowBusy`). `.woodev-orders-row-busy` is an otherwise-empty, `aria-hidden` element with
 * no visual role of its own; `style.scss` reaches the ANCESTOR `<tr>` through
 * `tr:has( .woodev-orders-row-busy )`, because `table.tsx` gives the row itself no class or
 * attribute to write into (`wc-globals.d.ts`'s own doc comment, read off the real component,
 * not recalled) — a `:nth-child()` was ruled out by the brief, and this is the seam picked
 * instead: an element rendered inside the cell that styles its ancestor row.
 */
function ActionsCell( {
	row,
	rowState,
	onActionClick,
	onCancelConfirm,
}: {
	row: OrderRow;
	rowState?: RowActionState;
	onActionClick: ( row: ActionableOrder, action: OrderRowAction ) => void;
	onCancelConfirm: ( orderId: number ) => void;
} ) {
	if ( ! row.actions || 0 === row.actions.length ) {
		return null;
	}

	const actions = row.actions;
	const pendingAction = rowState?.pendingAction ?? null;
	const confirmingAction = rowState?.confirmingAction ?? null;
	const rowBusy = isRowBusy( rowState );
	const confirming = confirmingAction
		? actions.find( ( a ) => a.action === confirmingAction ) || null
		: null;

	return (
		<>
			{ rowBusy && <span className="woodev-orders-row-busy" aria-hidden="true" /> }
			<div
				className={
					'woodev-orders-actions' +
					( 1 === actions.length ? ' woodev-orders-actions--single' : '' )
				}
			>
				{ actions.map( ( action ) => {
					const tone = actionTone( action );
					const locked = Boolean( action.disabled );

					return (
						<Tooltip key={ action.action } text={ action.title || action.label }>
							<Button
								icon={ <span className={ `dashicons dashicons-${ actionIconSlug( action ) }` } aria-hidden="true" /> }
								label={ action.label }
								showTooltip={ false }
								className={ `woodev-orders-actions__button woodev-orders-actions__button--${ tone }` }
								isBusy={ pendingAction === action.action }
								disabled={ rowBusy || action.disabled }
								accessibleWhenDisabled={ locked }
								onClick={ () => onActionClick( row, action ) }
							/>
						</Tooltip>
					);
				} ) }
			</div>
			{ confirming && (
				<Modal
					title={ confirming.label }
					onRequestClose={ () => onCancelConfirm( row.id ) }
					className="woodev-orders-actions__confirm"
					size="small"
				>
					<p>{ confirmQuestion( confirming, row ) }</p>
					<div className="woodev-orders-actions__confirm-buttons">
						<Button variant="tertiary" onClick={ () => onCancelConfirm( row.id ) }>
							{ __( 'Нет', 'woodev-plugin-framework' ) }
						</Button>
						<Button
							variant="primary"
							isDestructive={ confirming.destructive }
							onClick={ () => onActionClick( row, confirming ) }
						>
							{ __( 'Да', 'woodev-plugin-framework' ) }
						</Button>
					</div>
				</Modal>
			) }
		</>
	);
}

/**
 * The confirm question, in the operator's own words for the case that exists today:
 * *«Вы уверены что хотите отменить этот заказ в %carrier_name%»*.
 *
 * A carrier that could not be resolved renders `carrier: null` (the row builder never
 * guesses one), so the question drops the "в …" clause rather than printing an empty
 * name or the word "null". A non-cancel destructive action — none ships today, but the
 * `woodev_shipping_order_actions` filter can declare one — gets the generic form built
 * from its own label.
 *
 * Accepts {@link ActionableOrder} rather than a full `OrderRow` — #875's preview modal
 * drives the same confirm off an `OrderPreview`, which carries `carrier` but none of a
 * row's other fields, and both shapes satisfy this one structurally.
 */
function confirmQuestion( action: OrderRowAction, row: ActionableOrder ): string {
	const carrier = row.carrier ? row.carrier.label : '';

	// s164: a destructive action that worded its own question (the carrier knows what cancelling costs) asks that one.
	if ( action.confirm ) {
		return action.confirm;
	}

	if ( 'cancel' === action.action ) {
		return carrier
			? sprintf(
					/* translators: %s: carrier name, e.g. "СДЭК". */
					// ⚠ The name is QUOTED. The operator's wording is «…в %carrier_name%», and
					// with a real carrier «в СДЭК» reads fine — but a multi-word name does
					// not decline: «в Почта России» is wrong Russian, and so is the rig's «в
					// Тестовая доставка». Quoting the proper noun is the standard way out and
					// keeps his sentence intact for every carrier.
					__( 'Вы уверены, что хотите отменить этот заказ в «%s»?', 'woodev-plugin-framework' ),
					carrier
			  )
			: __( 'Вы уверены, что хотите отменить этот заказ у перевозчика?', 'woodev-plugin-framework' );
	}

	return carrier
		? sprintf(
				/* translators: 1: action label, e.g. "Обновить". 2: carrier name, e.g. "СДЭК". */
				__( 'Вы уверены, что хотите выполнить «%1$s» для этого заказа в «%2$s»?', 'woodev-plugin-framework' ),
				action.label,
				carrier
		  )
		: sprintf(
				/* translators: %s: action label, e.g. "Обновить". */
				__( 'Вы уверены, что хотите выполнить «%s» для этого заказа?', 'woodev-plugin-framework' ),
				action.label
		  );
}

/** The server-side id of the one row action that opens the wizard instead of calling the carrier (#972). */
const EDIT_ACTION = 'edit';

/**
 * The action that carries a row's edit lock (#1000): the server greys out EVERY action of an order
 * another manager is editing and stamps each with that manager's name. `null` for a free row.
 */
function rowLockAction( row: Pick<OrderRow, 'actions'> ): OrderRowAction | null {
	return row.actions?.find( ( action ) => action.disabled && action.lock_owner ) ?? null;
}

/**
 * Whether the server can EXECUTE any of a row's actions — what makes it worth a bulk checkbox.
 * «Редактировать» only opens the wizard on the client, so a row that offers nothing else is not
 * selectable: the bulk routes would refuse it (#972). A row under another manager's edit lock is
 * not selectable either: the bulk route would skip it (#1000).
 */
function hasBulkableActions( row: Pick<OrderRow, 'actions'> ): boolean {
	return Boolean(
		row.actions &&
			! rowLockAction( row ) &&
			row.actions.some( ( action ) => EDIT_ACTION !== action.action )
	);
}

/**
 * The `cb` column's per-row cell (#874). A row whose `actions` is absent or empty renders
 * NO checkbox at all — the operator's own rule, so a merchant never selects an order the
 * bulk toolbar could not act on anyway. Busy (an action in flight, either this row's own or
 * a bulk request that targeted it — {@link isRowBusy}) disables the control without hiding
 * it, so the row stays legible as "selected, currently working" rather than vanishing from
 * the selection the merchant just made.
 *
 * A row under another manager's edit lock shows a lock in place of the checkbox, as
 * WooCommerce's own order list does (`wp-locked`), with the manager's name as its tooltip
 * (#1000).
 */
function CheckboxCell( {
	row,
	checked,
	rowState,
	onToggle,
}: {
	row: OrderRow;
	checked: boolean;
	rowState?: RowActionState;
	onToggle: ( orderId: number, checked: boolean ) => void;
} ) {
	const lock = rowLockAction( row );

	if ( lock ) {
		return (
			<span
				className="woodev-orders-cb-lock"
				role="img"
				title={ lock.title }
				aria-label={ lock.title }
			>
				<Dashicon icon="lock" />
			</span>
		);
	}

	if ( ! hasBulkableActions( row ) ) {
		return null;
	}

	return (
		<CheckboxControl
			__nextHasNoMarginBottom
			checked={ checked }
			disabled={ isRowBusy( rowState ) }
			onChange={ ( next ) => onToggle( row.id, next ) }
			aria-label={ sprintf(
				/* translators: %s: order number, e.g. "42". */
				__( 'Выбрать заказ %s', 'woodev-plugin-framework' ),
				row.order_number
			) }
		/>
	);
}

/**
 * The three framework verbs #874 asks for, as DATA rather than three hard-coded JSX
 * `<option>`s — the operator's own extension seam: a carrier can declare a fourth action
 * through the server-side `woodev_shipping_order_actions` filter, and with the picker built
 * off this array, adding that fourth one here is a data change, not a markup change. Tones
 * intentionally NOT reused from `ACTION_TONES` — a bulk picker has no per-row button to
 * colour, only this list and the confirm modal below it.
 */
interface BulkAction {
	action: string;
	label: string;
	destructive: boolean;
	/** #1192: set on a bulk PRINT entry — the document type it fetches as one file. It never reaches the bulk action route. */
	document?: string;
}

const BULK_ACTIONS: BulkAction[] = [
	{ action: 'export', label: __( 'Экспортировать', 'woodev-plugin-framework' ), destructive: false },
	{ action: 'update', label: __( 'Обновить', 'woodev-plugin-framework' ), destructive: false },
	{ action: 'cancel', label: __( 'Отменить', 'woodev-plugin-framework' ), destructive: true },
];

/**
 * #1192 / #1257 — the bulk print entries, built from the rows on the page: one per document type a row's action marks
 * `bulk` (the carrier's source implements `Bulk_Document_Source` and declares the type), worded by the carrier's
 * `bulk_label`. A carrier that cannot print several orders in one file never gets an entry; a type the page has never
 * heard of gets one all the same.
 */
function bulkDocumentActionsFor( rows: OrderRow[] | null ): BulkAction[] {
	const entries = new Map<string, BulkAction>();

	( rows || [] ).forEach( ( row ) =>
		( row.actions || [] ).forEach( ( action ) => {
			if ( action.bulk && action.document && ! entries.has( action.action ) ) {
				entries.set( action.action, {
					action: `print:${ action.action }`,
					label: action.bulk_label || action.label,
					destructive: false,
					document: action.action,
				} );
			}
		} )
	);

	return [ ...entries.values() ];
}

/** The bulk picker's entries for the rows on screen. */
function bulkActionsFor( rows: OrderRow[] | null ): BulkAction[] {
	const offered = new Set(
		( rows || [] ).flatMap( ( row ) => ( row.actions || [] ).map( ( action ) => action.action ) )
	);

	return [
		...BULK_ACTIONS.filter( ( action ) => offered.has( action.action ) ),
		...bulkDocumentActionsFor( rows ),
	];
}

/** What the bulk notices show: the server's sentences, and under the error one the reason of each failed order (#2194). */
type BulkNotice = BulkActionResult[ 'messages' ] & { failures?: BulkFailureLine[] };

/** Why an order is missing from a bulk document, in the merchant's words (codes: `Document_Controller::SKIP_CODES`). */
function skippedReason( code: string ): string {
	switch ( code ) {
		case 'not_found':
			return __( 'заказ не найден', 'woodev-plugin-framework' );
		case 'not_shipping':
			return __( 'у заказа нет документов перевозчика', 'woodev-plugin-framework' );
		case 'not_exported':
			return __( 'ещё не выгружен перевозчику', 'woodev-plugin-framework' );
		case 'unsupported':
			return __( 'перевозчик не печатает этот документ для заказа', 'woodev-plugin-framework' );
		default:
			return __( 'перевозчик не включил заказ в файл', 'woodev-plugin-framework' );
	}
}

/** «В файл не вошли заказы: №12 — …; №15 — …» for the orders a bulk document leaves out. */
function skippedSentence( skipped: SkippedOrder[], numberOf: ( id: number ) => string ): string {
	return sprintf(
		/* translators: %s: list like «№12 — ещё не выгружен перевозчику; №15 — …». */
		__( 'В файл не вошли заказы: %s.', 'woodev-plugin-framework' ),
		skipped.map( ( entry ) => `№${ numberOf( entry.id ) } — ${ skippedReason( entry.code ) }` ).join( '; ' )
	);
}

/**
 * The bulk confirm question — the same shape {@link confirmQuestion} builds for a single
 * row, generalised to a COUNT rather than one order's carrier (a bulk request can span
 * several carriers at once, so naming one would misrepresent the rest).
 */
/**
 * The bulk destructive confirm's question.
 *
 * ⚠ `_n()` HERE IS SAFE, AND THE REASON IS NOT GENERAL — read before rewording. This
 * entry has no translation, so `@wordpress/i18n`'s `_n()` falls back to its own BINARY
 * rule — `1 === n ? single : plural` (JS translations are delivered since #1032, but only for
 * entries whose `msgstr[n]` are filled in; this one is not). Russian has three forms, so a JS
 * plural is normally wrong at 2-4 unless the `.po` carries all three.
 *
 * This particular phrasing survives that because of the preposition: «для» takes the
 * genitive, and there both 2 and 5 inflect identically — «для 1 выбранного заказа», «для 2
 * выбранных заказов», «для 5 выбранных заказов». Two forms genuinely cover it.
 *
 * Change the preposition or drop it and that stops being true silently — «экспортировано 2
 * заказа» vs «5 заказов» needs three. If you reword, either keep a construction where the
 * 2-4 form matches the 5+ form, or make the phrase count-neutral («Выбрано заказов: %d»).
 * See gotcha `russian-source-i18n-plural-n`.
 */
function bulkConfirmQuestion( action: BulkAction, count: number ): string {
	return sprintf(
		/* translators: 1: action label, e.g. "Отменить". 2: number of selected orders. */
		_n(
			'Вы уверены, что хотите выполнить «%1$s» для %2$d выбранного заказа?',
			'Вы уверены, что хотите выполнить «%1$s» для %2$d выбранных заказов?',
			count,
			'woodev-plugin-framework'
		),
		action.label,
		count
	);
}

/**
 * The bulk-action control (#874) — a picker plus an apply button, beside `TableCard`'s own
 * `SearchControl` in its `actions` slot (the brief's "above the table, beside the existing
 * filters"; `SearchControl` is the one existing control already living there). A destructive
 * pick confirms in the SAME `Modal` pattern {@link ActionsCell} uses, naming how many orders
 * it will touch rather than any one of them — `onApply` decides whether to confirm first.
 */
function BulkActionsBar( {
	actions,
	selectedCount,
	busy,
	value,
	onChange,
	onApply,
	confirming,
	onConfirm,
	onCancelConfirm,
}: {
	actions: BulkAction[];
	selectedCount: number;
	/** A bulk document is being prepared: applying again would start a second wait for the same orders. */
	busy: boolean;
	value: string;
	onChange: ( action: string ) => void;
	onApply: () => void;
	confirming: BulkAction | null;
	onConfirm: () => void;
	onCancelConfirm: () => void;
} ) {
	return (
		<div className="woodev-orders-bulk">
			<SelectControl
				__nextHasNoMarginBottom
				__next40pxDefaultSize
				hideLabelFromVision
				label={ __( 'Массовые действия', 'woodev-plugin-framework' ) }
				value={ value }
				options={ [
					// The operator's own sketch labels the empty state «Выберите действие» —
					// an instruction, not a repeat of the control's name.
					{ label: __( 'Выберите действие', 'woodev-plugin-framework' ), value: '' },
					...actions.map( ( a ) => ( { label: a.label, value: a.action } ) ),
				] }
				onChange={ onChange }
			/>
			<Button
				className="woodev-orders-bulk__apply"
				variant="secondary"
				disabled={ ! value || 0 === selectedCount || busy }
				onClick={ onApply }
			>
				{ /*
				 * NOT the bare «Применить» a bulk-action row usually carries — this page's
				 * own «Период» control already has one, visible on the same screen the
				 * moment its dropdown is open, and two controls sharing one accessible
				 * name is a real ambiguity for a screen reader, not just a test artifact
				 * (caught by `shipping-orders-page-app.test.js`'s existing period-picker
				 * suite the first time this label collided with it).
				 */ }
				{ __( 'Применить действие', 'woodev-plugin-framework' ) }
			</Button>
			{ confirming && (
				<Modal
					title={ confirming.label }
					onRequestClose={ onCancelConfirm }
					className="woodev-orders-actions__confirm"
					size="small"
				>
					<p>{ bulkConfirmQuestion( confirming, selectedCount ) }</p>
					<div className="woodev-orders-actions__confirm-buttons">
						<Button variant="tertiary" onClick={ onCancelConfirm }>
							{ __( 'Нет', 'woodev-plugin-framework' ) }
						</Button>
						<Button variant="primary" isDestructive onClick={ onConfirm }>
							{ __( 'Да', 'woodev-plugin-framework' ) }
						</Button>
					</div>
				</Modal>
			) }
		</div>
	);
}

/**
 * The eye button (#875) beside the order link in the «Заказ» cell — icon-only, an accessible
 * name AND a tooltip (the brief asks for both explicitly, unlike the action buttons above,
 * which only carry a tooltip because their `label` already doubles as the accessible name via
 * `aria-label`; this one needs its own since it sits next to plain link text).
 */
function PreviewButton( {
	row,
	isLoading,
	onOpen,
}: {
	row: OrderRow;
	isLoading: boolean;
	onOpen: ( orderId: number ) => void;
} ) {
	const name = sprintf(
		/* translators: %s: order number, e.g. "42". */
		__( 'Просмотреть заказ %s', 'woodev-plugin-framework' ),
		row.order_number
	);

	return (
		<Tooltip text={ name }>
			<Button
				icon={ <Dashicon icon="visibility" /> }
				label={ name }
				showTooltip={ false }
				className="woodev-orders-preview-button"
				// The spinner runs ON THE ICON while the preview loads, and the modal opens
				// only once the data is in hand (operator, rig round 3) — WooCommerce's own
				// behaviour. A second click needs no request at all.
				isBusy={ isLoading }
				disabled={ isLoading }
				onClick={ () => onOpen( row.id ) }
			/>
		</Tooltip>
	);
}

/**
 * One line of the preview's item table (#875). An absent SKU renders NOTHING — never a dash
 * or the word "null", the same rule {@link TrackingCell} follows for a missing number.
 */
function PreviewItemRow( { item }: { item: { name: string; sku: string; quantity: number; formatted_total: string } } ) {
	return (
		<tr>
			<td>
				<span className="woodev-orders-preview__item-name">{ item.name }</span>
				{ item.sku && <span className="woodev-orders-cell__meta">{ item.sku }</span> }
			</td>
			<td className="woodev-orders-preview__item-qty">{ item.quantity }</td>
			<td className="woodev-orders-preview__item-total">{ item.formatted_total }</td>
		</tr>
	);
}

/**
 * The order preview (#875), recomposed after the operator's rig pass: the first version was
 * a wall of unstyled paragraphs at full viewport width, and he asked for WooCommerce's own
 * preview «только лучше».
 *
 * The brief pins the visual language — this must read as native WordPress admin — so nothing
 * here invents a palette or a typeface. What it does instead is compose:
 *
 * 1. **The header answers THIS page's question first.** WooCommerce's preview leads with the
 *    ORDER's status; this page exists for the SHIPMENT, so the delivery-status badge leads,
 *    with the carrier beside it. It is the very same `StatusCell` the table renders, not a
 *    second styling of the same idea.
 * 2. **No tracked-out capital labels.** The previous version headed each column with grey
 *    uppercase («ПОКУПАТЕЛЬ»). WooCommerce itself uses sentence-case bold, and a caps eyebrow
 *    over every block is the surest tell of a template.
 * 3. **A label only where the value is ambiguous.** A phone and an email announce themselves
 *    by shape; a bare carrier code does not, so «Трек» is labelled and they are not.
 * 4. **Money lives in the item table's foot**, beside the amounts it belongs with, rather than
 *    as a third labelled block competing with the two that matter.
 * 5. **The address is a real address.** It arrives with newlines and is now rendered with them
 *    — the old version collapsed it into one unreadable run, which was most of why the modal
 *    looked the way it did.
 *
 * ⚠ Takes a LOADED `preview` and never fetches. The fetch, its spinner (on the eye icon) and
 * the cache all live on the page — see `onOpenPreview()`. A modal that fetched on mount had to
 * mount first, which is exactly the small-then-huge flash the operator rejected.
 */
function OrderPreviewModal( {
	preview,
	rowState,
	onActionClick,
	onCancelConfirm,
	onClose,
}: {
	preview: OrderPreview;
	rowState?: RowActionState;
	onActionClick: ( row: ActionableOrder, action: OrderRowAction ) => void;
	onCancelConfirm: ( orderId: number ) => void;
	onClose: () => void;
} ) {
	const confirmingAction = rowState?.confirmingAction ?? null;
	const confirming = confirmingAction
		? preview.actions.find( ( a ) => a.action === confirmingAction ) || null
		: null;
	const target: ActionableOrder = { id: preview.id, carrier: preview.carrier };
	const date = formatOrderDate( preview.date_created );

	return (
		<Modal
			title={ sprintf(
				/* translators: %s: order number, e.g. "301". */
				__( 'Заказ %s', 'woodev-plugin-framework' ),
				preview.order_number
			) }
			onRequestClose={ onClose }
			className="woodev-orders-preview"
		>
			<div className="woodev-orders-preview__summary">
				<StatusCell deliveryStatus={ preview.delivery_status } />
				{ preview.carrier && (
					<span className="woodev-orders-preview__carrier">{ preview.carrier.label }</span>
				) }
				{ date.text && (
					<span className="woodev-orders-preview__date" title={ date.title }>
						{ date.text }
					</span>
				) }
			</div>

			<div className="woodev-orders-preview__columns">
				<section className="woodev-orders-preview__column">
					<h3>{ __( 'Покупатель', 'woodev-plugin-framework' ) }</h3>
					<p className="woodev-orders-preview__lead">{ preview.customer.name }</p>
					{ preview.billing.phone && (
						<p>
							<a href={ 'tel:' + preview.billing.phone }>{ preview.billing.phone }</a>
						</p>
					) }
					{ preview.billing.email && (
						<p>
							<a href={ 'mailto:' + preview.billing.email }>{ preview.billing.email }</a>
						</p>
					) }
					{ preview.billing.address && (
						<p className="woodev-orders-preview__address">{ preview.billing.address }</p>
					) }
				</section>

				<section className="woodev-orders-preview__column">
					<h3>{ __( 'Доставка', 'woodev-plugin-framework' ) }</h3>
					<p className="woodev-orders-preview__lead">{ preview.shipping.destination_text }</p>
					{ preview.shipping.method_title && (
						<p className="woodev-orders-cell__meta">{ preview.shipping.method_title }</p>
					) }
					{ preview.tracking.number && (
						<p className="woodev-orders-preview__tracking">
							<span className="woodev-orders-preview__label">
								{ __( 'Трек', 'woodev-plugin-framework' ) }
							</span>
							{ preview.tracking.url ? (
								<a href={ preview.tracking.url } target="_blank" rel="noreferrer">
									{ preview.tracking.number }
								</a>
							) : (
								<span>{ preview.tracking.number }</span>
							) }
						</p>
					) }
					{ /* #1180 — lines a carrier plugin adds (`woodev_shipping_orders_preview_fields`). */ }
					{ ( preview.extra_fields ?? [] ).map( ( field, index ) => (
						<p key={ index } className="woodev-orders-preview__tracking">
							<span className="woodev-orders-preview__label">{ field.label }</span>
							{ field.url ? (
								<a href={ field.url } target="_blank" rel="noreferrer">
									{ field.value }
								</a>
							) : field.tone ? (
								<span className={ `woodev-orders-status woodev-orders-status--${ field.tone }` }>
									{ field.value }
								</span>
							) : (
								<span>{ field.value }</span>
							) }
						</p>
					) ) }
				</section>
			</div>

			{ preview.items.length > 0 && (
				<table className="woodev-orders-preview__items">
					<thead>
						<tr>
							<th scope="col">{ __( 'Товар', 'woodev-plugin-framework' ) }</th>
							<th scope="col" className="woodev-orders-preview__item-qty">
								{ __( 'Кол-во', 'woodev-plugin-framework' ) }
							</th>
							<th scope="col" className="woodev-orders-preview__item-total">
								{ __( 'Сумма', 'woodev-plugin-framework' ) }
							</th>
						</tr>
					</thead>
					<tbody>
						{ preview.items.map( ( item, index ) => (
							<PreviewItemRow key={ index } item={ item } />
						) ) }
					</tbody>
					<tfoot>
						<tr>
							<th scope="row" colSpan={ 2 }>
								{ preview.payment.method_title || __( 'Итого', 'woodev-plugin-framework' ) }
							</th>
							<td className="woodev-orders-preview__item-total">
								{ preview.payment.formatted_total }
								{ preview.payment.needs_payment && (
									<span className="woodev-orders-badge woodev-orders-badge--warn">
										{ __( 'Ожидает оплаты', 'woodev-plugin-framework' ) }
									</span>
								) }
							</td>
						</tr>
					</tfoot>
				</table>
			) }

			{ preview.customer_note && (
				<section className="woodev-orders-preview__note">
					<h3>{ __( 'Комментарий покупателя', 'woodev-plugin-framework' ) }</h3>
					<p>{ preview.customer_note }</p>
				</section>
			) }

			{ confirming ? (
				<footer className="woodev-orders-preview__footer">
					<p className="woodev-orders-preview__confirm">
						{ confirmQuestion( confirming, target ) }
					</p>
					<div className="woodev-orders-preview__buttons">
						<Button variant="tertiary" onClick={ () => onCancelConfirm( preview.id ) }>
							{ __( 'Нет', 'woodev-plugin-framework' ) }
						</Button>
						<Button
							variant="primary"
							isDestructive={ confirming.destructive }
							onClick={ () => onActionClick( target, confirming ) }
						>
							{ __( 'Да', 'woodev-plugin-framework' ) }
						</Button>
					</div>
				</footer>
			) : (
				<footer className="woodev-orders-preview__footer">
					<a className="woodev-orders-preview__edit" href={ preview.edit_url }>
						{ __( 'Открыть заказ', 'woodev-plugin-framework' ) }
					</a>
					{ preview.actions.length > 0 && (
						<div className="woodev-orders-preview__buttons">
							{ preview.actions.map( ( action ) => (
								<Button
									key={ action.action }
									variant={ action.destructive ? 'secondary' : 'primary' }
									isDestructive={ action.destructive }
									isBusy={ rowState?.pendingAction === action.action }
									disabled={ isRowBusy( rowState ) || action.disabled }
									onClick={ () => onActionClick( target, action ) }
								>
									{ action.label }
								</Button>
							) ) }
						</div>
					) }
				</footer>
			) }
		</Modal>
	);
}

/**
 * `TableCard`'s column headers. Only `ID` and `date` carry `isSortable` —
 * increment 1's REST route (`Orders_Controller::register_routes()`) passes
 * `orderby` straight through to `wc_get_orders()`, and those are the two
 * keys it was ever exercised against; the rest have no server-side ordering
 * behind them, so they stay non-sortable rather than sending an `orderby`
 * the query layer would silently ignore. `Покупатель`/`Доставка`/`Оплата`/`Трек`
 * are left non-`required` so `TableCard`'s own column-visibility menu
 * (`showMenu`) has something real to toggle.
 */
/**
 * Builds `TableCard`'s column headers — a function rather than a constant array since #874's
 * `cb` header needs to render the select-all checkbox, wired to page-level state. Only `ID`
 * and `date` carry `isSortable` — increment 1's REST route (`Orders_Controller::register_routes()`)
 * passes `orderby` straight through to `wc_get_orders()`, and those are the two keys it was
 * ever exercised against; the rest have no server-side ordering behind them, so they stay
 * non-sortable rather than sending an `orderby` the query layer would silently ignore.
 * `Покупатель`/`Доставка`/`Оплата`/`Трек` are left non-`required` so `TableCard`'s own
 * column-visibility menu (`showMenu`) has something real to toggle.
 */
function buildHeaders( {
	selectAllChecked,
	selectAllDisabled,
	onSelectAll,
}: {
	selectAllChecked: boolean;
	selectAllDisabled: boolean;
	onSelectAll: ( checked: boolean ) => void;
} ): WcTableHeader[] {
	return [
		{
			key: 'cb',
			// ⚠ NO `screenReaderLabel` here — `table.tsx` wraps `label` in
			// `aria-hidden={ Boolean( screenReaderLabel ) }`, and this `label` IS the
			// accessible control. Adding one would hide the real checkbox from assistive
			// tech entirely (see `wc-globals.d.ts`'s doc comment on `WcTableHeader`).
			label: (
				<CheckboxControl
					__nextHasNoMarginBottom
					checked={ selectAllChecked }
					disabled={ selectAllDisabled }
					onChange={ onSelectAll }
					aria-label={ __( 'Выбрать все заказы на странице', 'woodev-plugin-framework' ) }
				/>
			),
			cellClassName: 'woodev-orders-cb-cell',
			// ⚠ `required` keeps it OUT of `TableCard`'s column-visibility menu, and that is
			// the only reason it is set — the selection column is not something a merchant
			// hides. Without it the menu listed `cb` as a toggleable column whose "label" is
			// this very `<CheckboxControl>`, so a live select-all checkbox was rendered inside
			// the dropdown with no caption beside it (operator, rig, 13.09.2026).
			required: true,
		},
		// The classes size the columns ({@see ./style.scss}): a predictable column gets a width in `ch`, a text column wraps.
		{ key: 'ID', label: __( 'Заказ', 'woodev-plugin-framework' ), isSortable: true, required: true, cellClassName: 'woodev-orders-col-order' },
		{ key: 'date', label: __( 'Дата', 'woodev-plugin-framework' ), isSortable: true, required: true, cellClassName: 'woodev-orders-col-date' },
		{ key: 'status', label: __( 'Статус', 'woodev-plugin-framework' ), required: true, cellClassName: 'woodev-orders-col-status' },
		{ key: 'customer', label: __( 'Покупатель', 'woodev-plugin-framework' ), cellClassName: 'woodev-orders-col-text' },
		{ key: 'shipping', label: __( 'Доставка', 'woodev-plugin-framework' ), cellClassName: 'woodev-orders-col-text' },
		{ key: 'payment', label: __( 'Оплата', 'woodev-plugin-framework' ), cellClassName: 'woodev-orders-col-text' },
		{ key: 'tracking', label: __( 'Трек', 'woodev-plugin-framework' ), cellClassName: 'woodev-orders-col-text' },
		{ key: 'actions', label: __( 'Действие', 'woodev-plugin-framework' ) },
	];
}

/** The per-row callbacks {@link buildRow} needs, threaded through from `OrdersPage`. */
interface OrderActionsCallbacks {
	rowState?: RowActionState;
	onActionClick: ( row: ActionableOrder, action: OrderRowAction ) => void;
	onCancelConfirm: ( orderId: number ) => void;
	/** #874 — whether this row is currently in the bulk-action selection. */
	selected: boolean;
	onToggleSelected: ( orderId: number, checked: boolean ) => void;
	/** #875 — opens the preview modal for this row. */
	onOpenPreview: ( orderId: number ) => void;
	/** #875 — the order whose preview is being fetched right now, or null. */
	previewLoadingId: number | null;
}

/** Builds one `TableCard` row from a REST row — display cell + raw sort value each. */
function buildRow( row: OrderRow, actions: OrderActionsCallbacks ): WcTableRowCell[] {
	const date = formatOrderDate( row.date_created );

	return [
		{
			display: (
				<CheckboxCell
					row={ row }
					checked={ actions.selected }
					rowState={ actions.rowState }
					onToggle={ actions.onToggleSelected }
				/>
			),
			// No ordering behind this column, same reason the «Действие» cell below has none.
			value: '',
		},
		{
			display: (
				<>
					<a href={ row.edit_url }>
						{ sprintf( __( 'Заказ %s', 'woodev-plugin-framework' ), row.order_number ) }
					</a>
					<PreviewButton
						row={ row }
						isLoading={ actions.previewLoadingId === row.id }
						onOpen={ actions.onOpenPreview }
					/>
				</>
			),
			value: row.id,
		},
		{ display: <span title={ date.title }>{ date.text }</span>, value: row.date_created || '' },
		{ display: <StatusCell deliveryStatus={ row.delivery_status } cancelFailed={ true === row.cancel_failed } refusalRequested={ true === row.refusal_requested } />, value: row.delivery_status.canonical },
		{ display: <CustomerCell customer={ row.customer } />, value: row.customer.name },
		{ display: <ShippingCell row={ row } />, value: row.shipping.destination_text },
		{ display: <PaymentCell payment={ row.payment } />, value: row.payment.formatted_total },
		{ display: <TrackingCell tracking={ row.tracking } flags={ row.flags } />, value: row.tracking.number || '' },
		{
			display: (
				<ActionsCell
					row={ row }
					rowState={ actions.rowState }
					onActionClick={ actions.onActionClick }
					onCancelConfirm={ actions.onCancelConfirm }
				/>
			),
			// No meaningful ordering behind this column — nothing sorts on it server-side,
			// same reason the header itself carries no `isSortable`.
			value: '',
		},
	];
}

/**
 * The «Data status» panel (#828 increment 8, SP-10 spec D9) — the third block
 * in the filter row, beside «Перевозчик» and the date range picker. Consumes
 * the seam `Orders_Controller::get_sync_status()` already exposes (#831,
 * increment 7's server half); this component only renders it.
 *
 * Degrades gracefully: no data yet, or the fetch
 * failed, and the block simply does not render rather than breaking the page.
 * A registry with no carriers at all is the one case that is not a loading
 * or error state — it is rendered, and it means there is nothing to show.
 *
 * The aggregate `last_updated` reads `null` the instant ANY registered
 * carrier has never synced (server-side decision, not this component's) —
 * overstating freshness is exactly the defect this panel exists to prevent,
 * so that case gets an honest sentence instead of a blank «Обновлено», and
 * the per-carrier breakdown beneath it — always rendered — is what shows
 * WHICH carrier is the reason.
 */
function DataStatusPanel() {
	const [ syncStatus, setSyncStatus ] = useState<SyncStatusResponse | null>( null );

	useEffect( () => {
		let cancelled = false;

		fetchSyncStatus()
			.then( ( res ) => {
				if ( ! cancelled ) {
					setSyncStatus( res );
				}
			} )
			// Degrades quietly — no error notice of its own; the block
			// just does not render (`syncStatus` stays `null`).
			.catch( () => undefined );

		return () => {
			cancelled = true;
		};
	}, [] );

	if ( ! syncStatus || 0 === syncStatus.carriers.length ) {
		return null;
	}

	/**
	 * ⚠ Shaped after WooCommerce's OWN «Data status» block, captured from the rig
	 * 09.09.2026 rather than approximated: a label above a bordered bar, and inside it
	 * two `label above value` columns («Last updated» / «Next update»). The operator
	 * asked for that block, not for something in the same row — the first attempt was a
	 * heading plus prose, and its long sentence could not fit the row at all, so flex
	 * dropped the whole block onto its own line.
	 *
	 * The per-carrier breakdown that sentence carried is not lost: it moves into the
	 * bar's tooltip, which is the only place it can live without deciding the width of
	 * the filter row.
	 */
	const lastUpdated = formatSyncTimestamp( syncStatus.last_updated );

	/**
	 * The soonest scheduled update across carriers — «when will anything refresh»,
	 * which is the question the column asks. A carrier on webhooks alone carries no
	 * `next_update` and simply does not participate; when none does, the column says so
	 * rather than rendering an empty cell.
	 */
	const nextUpdates = syncStatus.carriers
		.map( ( carrier ) => carrier.next_update )
		.filter( ( value ): value is number => 'number' === typeof value );
	const nextUpdate = nextUpdates.length > 0 ? formatSyncTimestamp( Math.min( ...nextUpdates ) ) : null;

	/**
	 * ⚠ The aggregate reads `null` the moment ANY carrier has never synced (a server-side
	 * decision, see `Orders_Controller::get_sync_status()`), so «Ни разу» here is a
	 * statement about the WHOLE table, not about one carrier. The tooltip is what says
	 * which carrier is the reason — without it the value would be true but unactionable.
	 */
	const breakdown = syncStatus.carriers
		.map( ( carrier ) => {
			const synced =
				null === carrier.last_updated
					? __( 'ни разу не синхронизировалось', 'woodev-plugin-framework' )
					: formatSyncTimestamp( carrier.last_updated ).title;
			const scheduled =
				null === carrier.next_update
					? __( 'по расписанию не обновляется', 'woodev-plugin-framework' )
					: formatSyncTimestamp( carrier.next_update ).title;

			return `${ carrier.label }: ${ synced }, ${ scheduled }`;
		} )
		.join( '\n' );

	return (
		<div className="woodev-orders-sync">
			<div className="woodev-orders-sync__label">
				{ __( 'Статус данных', 'woodev-plugin-framework' ) }
			</div>
			{ /*
			 * `role="status"` + `aria-live="polite"` mirror WooCommerce's own bar: the
			 * values arrive after a fetch, and a screen reader has to hear them without
			 * the focus moving.
			 */ }
			<div
				className="woodev-orders-sync__bar"
				role="status"
				aria-live="polite"
				aria-atomic="true"
				title={ breakdown }
			>
				<div className="woodev-orders-sync__content">
					<span className="woodev-orders-sync__item">
						<span className="woodev-orders-sync__item-label">
							{ __( 'Обновлено', 'woodev-plugin-framework' ) }
						</span>
						<span className="woodev-orders-sync__item-value">
							{ null === syncStatus.last_updated
								? __( 'Ни разу', 'woodev-plugin-framework' )
								: lastUpdated.title }
						</span>
					</span>
					<span className="woodev-orders-sync__item">
						<span className="woodev-orders-sync__item-label">
							{ __( 'Обновится', 'woodev-plugin-framework' ) }
						</span>
						<span className="woodev-orders-sync__item-value">
							{ null === nextUpdate
								? __( 'Не по расписанию', 'woodev-plugin-framework' )
								: nextUpdate.title }
						</span>
					</span>
				</div>
			</div>
		</div>
	);
}

/**
 * The «Все (134) | Новые (7)» scope links directly above the table (#841).
 *
 * ⚠ **The NUMBERS are the requirement, not the switching.** The operator chose this
 * form over a toggle on 11.09.2026, with an ASCII mock in front of him, for one
 * stated reason: the count is visible, so the merchant can check «Новые (7)» against
 * the badge in the admin menu with their own eyes. A control that switched scope
 * without showing both counts would satisfy the mechanics and lose the point.
 *
 * Both numbers come from ONE response (`scope_counts`,
 * `Orders_Controller::build_scope_counts()`), and that too is the requirement rather
 * than an optimisation — two round trips can answer from two different states of the
 * table, and a pair of links whose numbers can contradict each other is worse than
 * no links.
 *
 * ⚠ **Real `href`s, not buttons.** Same rule as every other filter on this page: the
 * scope lives in the URL, so the view is linkable and the browser's back button works
 * on it. `getNewPath()` builds the href and `Link type="wc-admin"` prefixes it and
 * keeps the click inside the single-page app — the two are a documented pair, and
 * hand-building that prefix would be a guess. Missing either one means an older
 * runtime, and then this control does not render rather than rendering a dead link
 * (the same degrade rule {@link DataStatusPanel} follows).
 *
 * The shape is WordPress's own counted-scope row («Все (134) | Новые (7)»), including
 * marking the current one `current` the way a WP list table does. The separator is
 * drawn in CSS rather than written into the DOM, so a screen reader hears two links
 * and not a stray pipe.
 */
function ScopeLinks( {
	scope,
	counts,
}: {
	scope: string;
	counts: OrdersScopeCounts;
} ) {
	const Link = window.wc?.components?.Link;
	const navigation = window.wc?.navigation;
	const getNewPath = navigation?.getNewPath;

	if ( ! Link || ! navigation || ! getNewPath ) {
		return null;
	}

	const path = navigation.getPath();
	const query = navigation.getQuery();

	const scopes: { value: string; label: string; count: number }[] = [
		{ value: 'all', label: __( 'Все', 'woodev-plugin-framework' ), count: counts.all },
		{ value: NEW_SCOPE, label: __( 'Новые', 'woodev-plugin-framework' ), count: counts.new },
	];

	return (
		<ul className="woodev-orders__scopes">
			{ scopes.map( ( entry ) => {
				const isCurrent = entry.value === scope;

				return (
					<li key={ entry.value } className="woodev-orders__scope">
						<Link
							href={ getNewPath( scopeQuery( entry.value ), path, query ) }
							type="wc-admin"
							className={
								isCurrent
									? 'woodev-orders__scope-link current'
									: 'woodev-orders__scope-link'
							}
							aria-current={ isCurrent ? 'page' : undefined }
						>
							{ entry.label }{ ' ' }
							{ /*
							 * Rendered at zero as well — a count that disappears when it
							 * reaches 0 is exactly the moment the merchant most needs to
							 * read it, because «Новые (0)» is the answer «нет новых
							 * заказов», while a missing number reads as a broken control.
							 */ }
							<span className="woodev-orders__scope-count">
								({ entry.count })
							</span>
						</Link>
					</li>
				);
			} ) }
		</ul>
	);
}

export default function OrdersPage() {
	const providers = getProviders();
	const hasCarrierFilter = providers.length > 1;

	const [ urlFilters, setUrlFilters ] = useState<UrlFilters>( () => readUrlFilters( getQuery() ) );
	const [ page, setPage ] = useState( 1 );
	const [ perPage, setPerPage ] = useState( DEFAULT_PER_PAGE );
	const [ orderby, setOrderby ] = useState( 'date' );
	const [ order, setOrder ] = useState<'ASC' | 'DESC'>( 'DESC' );
	const [ searchInput, setSearchInput ] = useState( '' );
	const [ search, setSearch ] = useState( '' );
	const [ rows, setRows ] = useState<OrderRow[] | null>( null );
	const [ total, setTotal ] = useState( 0 );
	const tableHost = useRef< HTMLDivElement >( null );
	const footer = useFooterSlot( tableHost );
	/**
	 * #841 — both scope-link numbers, straight from the response that built the rows.
	 * `null` means "we do not have them", which is why {@link ScopeLinks} does not
	 * render then: showing a number the page had to invent would defeat the whole
	 * reason the operator chose counted links.
	 */
	const [ scopeCounts, setScopeCounts ] = useState<OrdersScopeCounts | null>( null );
	/**
	 * #855 — one number per carrier, from the response that built the rows, so the
	 * carrier picker's counts follow the period and every other active filter instead of
	 * standing for "the whole table, forever" the way the inlined bootstrap ones did.
	 *
	 * `null` means «мы ещё не знаем», and that is NOT zero: before the first response the
	 * options render with no number at all rather than with «(0)», which would be a
	 * measurement the page never took.
	 */
	const [ carrierCounts, setCarrierCounts ] = useState<Record<string, number> | null>( null );
	const [ error, setError ] = useState( '' );
	/**
	 * #824 — one {@link RowActionState} per order id, only for rows that currently have
	 * something to show (pending or awaiting confirm); a row absent from this map is
	 * neither. A plain object rather than a `Map` because it is only ever read/written
	 * through `setState`, the same way every other piece of state on this page is.
	 */
	const [ actionRowStates, setActionRowStates ] = useState<Record<number, RowActionState>>( {} );

	/**
	 * #1180 — the action whose input dialog is open, with the server's answer to the last submit: per-field
	 * errors (a 422) and, for a failure that is not about one field, a sentence.
	 */
	const [ actionInput, setActionInput ] = useState<{ row: ActionableOrder; action: OrderRowAction } | null>( null );
	const [ actionInputErrors, setActionInputErrors ] = useState<OrderActionFieldError[]>( [] );
	const [ actionInputMessage, setActionInputMessage ] = useState( '' );
	/**
	 * #824 — the last row action's outcome, shown in the SAME `Notice` slot the fetch
	 * error above already uses rather than a second mechanism. Unlike `error`, this is
	 * dismissible: it reports a single past event, not a condition the table is still in,
	 * so there is nothing wrong with the merchant clearing it themselves.
	 */
	const [ actionNotice, setActionNotice ] = useState<{ status: 'success' | 'error' | 'info'; text: string } | null>(
		null
	);
	/**
	 * #874 — the bulk request's OWN two sentences, separate from `actionNotice` above: a
	 * bulk response can carry BOTH a success and an error message at once (partial
	 * failure), and `actionNotice` only ever holds one. Both render — inline here, and as
	 * a snackbar each, same as `actionNotice` — when both are present.
	 */
	const [ bulkNotice, setBulkNotice ] = useState<BulkNotice | null>( null );
	/**
	 * #874 — the ids currently checked in the `cb` column, page-scoped: cleared whenever a
	 * new page of `rows` is fetched (below), so a stale id from a page the merchant has
	 * navigated away from can never ride along in a bulk request.
	 */
	const [ selectedIds, setSelectedIds ] = useState<Set<number>>( new Set() );
	/** #874 — the bulk-action picker's own current value; `''` is "nothing chosen". */
	const [ bulkAction, setBulkAction ] = useState( '' );
	/** #874 — a destructive bulk pick awaiting «Да / Нет», page-level (not keyed by row). */
	const [ bulkConfirming, setBulkConfirming ] = useState<BulkAction | null>( null );
	/**
	 * #969 — the order wizard (#710): `null` closed, `{ orderId: null }` creating a new order,
	 * `{ orderId }` editing that one — the «Редактировать» row action (#972) opens it so. A page opened by an
	 * «Оформить доставку» link (#2010) starts with the wizard open on that order.
	 */
	const [ wizard, setWizard ] = useState<WizardTarget | null>( () => deliveryTargetOfQuery( getQuery() ) );
	/** Closes the wizard and takes the link's argument out of the address, so a reload does not open it again. */
	const closeWizard = () => {
		setWizard( null );

		const navigation = window.wc?.navigation;

		if ( navigation && undefined !== navigation.getQuery()[ DELIVERY_PARAM ] ) {
			navigation.updateQueryString?.( { [ DELIVERY_PARAM ]: undefined }, navigation.getPath(), navigation.getQuery() );
		}
	};
	/**
	 * #969 — bumped when the wizard saves an order, so the fetch effect below runs again and the
	 * new order appears in the table (O9). A counter rather than a flag: two saves in a row
	 * must each refetch.
	 */
	const [ reloadKey, setReloadKey ] = useState( 0 );
	/**
	 * s164 — the carrier-declared buttons above the table (`GET /shipping/orders/toolbar-actions`) and the one whose
	 * dialog is open. Fetched on mount and again whenever something may have changed what they count: a row action,
	 * a bulk action, the wizard, or the dialog itself. A failed fetch leaves the buttons as they were — a missing
	 * button is better than an error banner over a table that works.
	 */
	const [ toolbarActions, setToolbarActions ] = useState<ToolbarActionButton[]>( [] );
	const [ toolbarDialog, setToolbarDialog ] = useState<ToolbarActionButton | null>( null );
	const refreshToolbarActions = () => {
		fetchToolbarActions()
			.then( ( res ) => setToolbarActions( ( res && res.actions ) || [] ) )
			.catch( () => undefined );
	};
	useEffect( () => {
		refreshToolbarActions();
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [ reloadKey ] );
	/** #875 — which order's preview `Modal` is open, or `null` for closed. */
	const [ previewOrderId, setPreviewOrderId ] = useState<number | null>( null );
	/**
	 * #875 round 2 — previews already fetched, keyed by order id, and the id currently being
	 * fetched (at most one: the merchant clicks one eye at a time).
	 *
	 * Operator, on the rig: *«при клике по глазу спиннер крутится на иконке, как только данные
	 * получены — открывается модалка сразу уже с данными. При повторном клике нового запроса
	 * уже нет»*. That is WooCommerce's own behaviour, and it is why the fetch lives HERE rather
	 * than inside the modal: a modal that fetches on mount has to be mounted first, which is
	 * exactly the small-then-huge flash he rejected.
	 *
	 * The cache is dropped whenever a row is rebuilt by an action, so a preview can never show
	 * a state the action has already changed.
	 */
	const [ previewCache, setPreviewCache ] = useState<Record< number, OrderPreview >>( {} );
	const [ previewLoadingId, setPreviewLoadingId ] = useState<number | null>( null );
	/**
	 * #824 round 2 — the native WP snackbar queue, the same mechanism the settings page
	 * already uses (`src/settings-page/app.js`). Operator, on the rig: the inline notice
	 * above the table *«просто не видно»*, and a toast is what the settings pages do.
	 *
	 * ⚠ The inline `Notice` STAYS — he was explicit that the existing notification type
	 * remains as well. The toast is additive: it is what catches the eye at the moment the
	 * request settles, the inline notice is what is still readable afterwards.
	 */
	const snackbars = useSelect(
		( select ) => select( noticesStore ).getNotices().filter( ( n ) => 'snackbar' === n.type ),
		[]
	);

	const searchDebounce = useRef<ReturnType<typeof setTimeout> | null>( null );
	/**
	 * #824 round 2 (MEDIUM 4) — bumped every time the fetch effect below starts a NEW
	 * GET, so {@link performAction} can tell whether the view it fired an action from
	 * is still the current one by the time the action's response comes back.
	 *
	 * Sequence this guards: click «Выгрузить» on order 42 in «Все»; switch to «Новые»
	 * while the POST is in flight; the new GET (which bumps this ref) legitimately
	 * excludes 42; the POST then resolves — without the guard it would still write the
	 * exported row 42 into the rows array, resurrecting it into a table it no longer
	 * belongs in. The NOTICE still shows either way: the action really did happen and
	 * the merchant must be told. Only the row swap is conditional.
	 */
	const fetchGeneration = useRef( 0 );

	// #1191: every document wait in flight, so leaving the page cancels them all.
	const documentPolls = useRef<Set<AbortController>>( new Set() );

	/** Stops every document wait: the merchant left the page or moved to another view of the orders. */
	const cancelDocumentPolls = () => {
		const waits = Array.from( documentPolls.current );

		documentPolls.current.clear();
		waits.forEach( ( controller ) => controller.abort() );
	};

	// Unmount, and `pagehide` — a page parked in the back/forward cache keeps its timers and would resume the wait.
	useEffect( () => {
		window.addEventListener( 'pagehide', cancelDocumentPolls );

		return () => {
			window.removeEventListener( 'pagehide', cancelDocumentPolls );
			cancelDocumentPolls();
		};
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [] );

	// Who holds each busy row: an operation may only free the rows it still owns, so a late settle of an old
	// operation never clears the busy state of a newer one on the same order.
	const rowOwners = useRef<Map<number, object>>( new Map() );
	// The bulk document being prepared (#1192) — keeps «Применить действие» disabled and blocks a second click
	// before React re-renders.
	const bulkDocumentOwner = useRef<object | null>( null );
	const [ bulkDocumentBusy, setBulkDocumentBusy ] = useState( false );

	/** Marks `ids` busy with `pendingAction` for a new operation; returns its token for {@link releaseRows}. */
	const claimRows = ( ids: number[], pendingAction: string ): object => {
		const token = {};

		ids.forEach( ( id ) => rowOwners.current.set( id, token ) );
		setActionRowStates( ( current ) => {
			const next = { ...current };
			ids.forEach( ( id ) => {
				next[ id ] = { pendingAction, confirmingAction: null };
			} );
			return next;
		} );

		return token;
	};

	/** Frees the rows `token` still owns. */
	const releaseRows = ( ids: number[], token: object ) => {
		const owned = ids.filter( ( id ) => rowOwners.current.get( id ) === token );

		owned.forEach( ( id ) => rowOwners.current.delete( id ) );
		setActionRowStates( ( current ) => {
			const next = { ...current };
			owned.forEach( ( id ) => delete next[ id ] );
			return next;
		} );
	};

	// Every control in the filter row — both `FilterPicker`s, `DateRangeFilterPicker`,
	// `AdvancedFilters` — changes the URL by NAVIGATING rather than calling back with a
	// value, so the only way to learn about a pick, or about the browser's back button,
	// is the history.
	//
	// ⚠ TWO steps, and it is not a style choice. `addHistoryListener` monkey-patches
	// `window.history.pushState` (`packages/js/navigation/src/index.js:134`) and fires its
	// `pushstate` event BEFORE delegating to the real `pushState`:
	//
	//     history.pushState = function ( state ) {
	//         window.dispatchEvent( pushStateEvent );       // listeners run HERE
	//         return pushState.apply( history, arguments ); // the URL changes AFTER
	//     };
	//
	// so calling `getQuery()` inside the listener reads the PREVIOUS URL and the page is
	// permanently one navigation behind — measured on the rig 09.09.2026: pressing «Filter»
	// wrote `delivery_status_is=pending` into the address bar and the table went on showing
	// every order. Raising a flag here and reading the query in the effect below puts the
	// read after the current call stack, by which time the URL has settled. This is exactly
	// the shape WooCommerce's own `useQuery()` hook uses (same file, :216) and for exactly
	// this reason.
	const [ locationChanged, setLocationChanged ] = useState( false );

	useEffect( () => {
		const navigation = window.wc?.navigation;

		if ( ! navigation ) {
			return;
		}

		// The listener returns its own unlisten function (verified against the live runtime).
		return navigation.addHistoryListener( () => setLocationChanged( true ) );
	}, [] );

	// A change to any filter starts at page 1 (requirement #4) — `filtersEqual` decides "any".
	useEffect( () => {
		if ( ! locationChanged ) {
			return;
		}

		const query = getQuery();

		setUrlFilters( ( current ) => {
			const next = readUrlFilters( query );

			/**
			 * ⚠ Returning `current` — the SAME reference — is what stops a navigation that
			 * changed no filter from refetching the table (#850, operator on the rig
			 * 11.09.2026: the «Расширенные фильтры» toggle sent an identical request).
			 *
			 * `readUrlFilters()` builds a fresh object every time, and React bails out of a
			 * state update by `Object.is`, not by contents — so handing back an equal-but-new
			 * object IS a state change. The fetch effect below lists `urlFilters` among its
			 * dependencies, so it re-ran, `setRows( null )` dropped the table into its loading
			 * skeleton, and the same query came back with the same rows.
			 *
			 * `filter=advanced` is not one of the ten fields `readUrlFilters()` reads, which
			 * is why this shows up on a control that selects nothing at all. The verdict was
			 * already being computed here — it was spent on the page reset and thrown away for
			 * the identity, which is the whole defect.
			 */
			if ( filtersEqual( current, next ) ) {
				return current;
			}

			setPage( 1 );

			return next;
		} );

		setLocationChanged( false );
	}, [ locationChanged ] );

	// Debounce the search box into `search`, which is what actually drives the fetch.
	useEffect( () => {
		if ( searchDebounce.current ) {
			clearTimeout( searchDebounce.current );
		}
		searchDebounce.current = setTimeout( () => {
			setPage( 1 );
			setSearch( searchInput );
		}, SEARCH_DEBOUNCE_MS );

		return () => clearTimeout( searchDebounce.current as ReturnType<typeof setTimeout> );
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [ searchInput ] );

	useEffect( () => {
		let cancelled = false;

		fetchGeneration.current += 1;
		// A new view of the orders (page, filter, search, carrier): a document still being prepared for the old one
		// must not turn up as a download in this one.
		cancelDocumentPolls();

		setError( '' );
		setRows( null );
		// #874: a fresh page of rows makes any prior selection page-scoped nonsense — an
		// id selected on the page the merchant just left must never ride along silently
		// in the NEXT bulk request.
		setSelectedIds( new Set() );

		fetchOrders( {
			carrier: urlFilters.carrier,
			page,
			perPage,
			orderby,
			order,
			search,
			after: urlFilters.after,
			before: urlFilters.before,
			status: urlFilters.status,
			statusNot: urlFilters.statusNot,
			deliveryStatus: urlFilters.deliveryStatus,
			deliveryStatusNot: urlFilters.deliveryStatusNot,
			hasTracking: urlFilters.hasTracking,
			hasPickupPoint: urlFilters.hasPickupPoint,
			// #843: «Все / Любое» — the server ORs the advanced filters under `any`.
			match: urlFilters.match,
			// #841: «Новые» IS `is_exported=false`, and «Все» is the absence of the arg
			// rather than `true` — `filters.ts` owns that mapping because the tri-state
			// is a REST contract, not a display choice.
			isExported: isExportedForScope( urlFilters.scope ),
		} )
			.then( ( res ) => {
				if ( cancelled ) {
					return;
				}
				setRows( ( res && res.rows ) || [] );
				setTotal( ( res && res.total ) || 0 );
				// An older server sends no `scope_counts` at all; `null` is «not
				// stated», which hides the links rather than showing them zeros.
				setScopeCounts( ( res && res.scope_counts ) || null );
				// #855: same rule for the carrier counts — «not stated» leaves the
				// picker's options unnumbered rather than numbered zero.
				setCarrierCounts( ( res && res.carrier_counts ) || null );
			} )
			.catch( ( err: { message?: string } ) => {
				if ( cancelled ) {
					return;
				}
				setError(
					( err && err.message ) ||
						__( 'Не удалось загрузить заказы.', 'woodev-plugin-framework' )
				);
				// `rows` was reset to `null` at the top of this effect and this
				// branch never touched it, so `TableCard`'s `isLoading={ null ===
				// rows }` stayed `true` forever — a permanent loading skeleton
				// under the error notice above it. Settling to an empty table
				// here is what `isLoading` becoming `false` actually looks like.
				setRows( [] );
				setTotal( 0 );
				// #841: the last response's counts described a table that is no longer
				// on screen, and a stale «Новые (7)» above an empty table is exactly
				// the number the merchant would carry over to the menu badge and
				// mistrust. Dropping the links is the honest answer; the carrier
				// picker and the toggle stay mounted, so the view is still escapable.
				setScopeCounts( null );
				// #855: and the carrier counts described the same dead table. Dropping
				// them leaves the picker's options unnumbered — the control still works,
				// it just stops claiming to know how many orders each carrier has.
				setCarrierCounts( null );
			} );

		return () => {
			cancelled = true;
		};
	}, [ urlFilters, page, perPage, orderby, order, search, reloadKey ] );

	/**
	 * #969 — the wizard saved an order: report it in the same `Notice` slot and toast every
	 * other action uses, and refetch the table so the order shows up (O9).
	 */
	const onWizardSaved = ( result: SaveResult ) => {
		// #974 (D6): the order exists either way; when the immediate export was asked for and the carrier
		// refused it, the same sentence — it carries the carrier's own text — is shown as an error, so the
		// merchant notices the order did not reach the carrier.
		const exportFailed = !! result.export && ! result.export.success;

		setActionNotice( { status: exportFailed ? 'error' : 'success', text: result.message } );
		dispatch( noticesStore )[ exportFailed ? 'createErrorNotice' : 'createSuccessNotice' ]( result.message, { type: 'snackbar' } );
		// An edited order's cached preview describes it BEFORE the edit (#972) — same reason as after a row action.
		setPreviewCache( ( current ) => {
			const next = { ...current };
			delete next[ result.id ];
			return next;
		} );
		setReloadKey( ( key ) => key + 1 );
	};

	/**
	 * `Table` (inside `TableCard`) computes the NEXT sort direction itself from
	 * the `query.orderby`/`query.order` we hand it, and calls this with that
	 * already-toggled direction — verified in `table.tsx`'s `sortBy()`. This
	 * only needs to store what it is given, never invert it again.
	 */
	const onSort = ( key: string, direction: string ) => {
		setOrderby( key );
		setOrder( 'asc' === direction ? 'ASC' : 'DESC' );
		setPage( 1 );
	};

	/** `TableCard`'s per-page-size control routes through `onQueryChange('per_page')`, not `onPageChange`. */
	const onQueryChange = ( param: string ) => ( value: string ) => {
		if ( 'per_page' === param ) {
			setPerPage( Number( value ) || DEFAULT_PER_PAGE );
			setPage( 1 );
		} else if ( 'paged' === param ) {
			setPage( Number( value ) || 1 );
		}
	};

	/**
	 * #824 — sends one row action. Success swaps the row IN PLACE (never a refetch: a
	 * refetch can return a different page of a moving dataset and the merchant loses
	 * their place) and shows the server's message; failure leaves the row untouched and
	 * shows the server's message as an error. Both branches clear this row's
	 * pending/confirm state, whether the call succeeded or not.
	 *
	 * ⚠ The scope counts and carrier counts above the table are computed by the SAME
	 * request that built the rows, and a successful export changes which bucket the order
	 * is in — replacing one row does not update them. Left stale until the next natural
	 * refetch on purpose: recomputing them client-side would defeat the reason they are
	 * server-computed at all (#841/#855 — the merchant checks them against the menu
	 * badge), and staleness here is honest, not silent.
	 *
	 * Accepts {@link ActionableOrder} rather than a full `OrderRow` since #875 — the
	 * preview modal drives this same function off an `OrderPreview`. Both branches also
	 * close the preview modal WHEN IT IS OPEN ON THIS ORDER, whether the call succeeded
	 * or failed — the brief's own "reflects the result (or closes)": this modal has no
	 * detailed re-fetch of its own, so closing is what keeps it from showing a now-stale
	 * preview after the underlying order changed.
	 */
	/**
	 * Saves a ready document: a carrier link opens in a new tab, PDF bytes are handed to the browser as a download.
	 */
	const saveDocument = ( doc: Exclude<OrderDocument, { kind: 'pending' }> ) => {
		if ( 'link' === doc.kind ) {
			window.open( doc.url, '_blank', 'noopener' );
			return;
		}

		const objectUrl = window.URL.createObjectURL( doc.blob );
		const anchor = document.createElement( 'a' );

		anchor.href = objectUrl;
		anchor.download = doc.filename;
		document.body.appendChild( anchor );
		anchor.click();
		document.body.removeChild( anchor );
		window.URL.revokeObjectURL( objectUrl );
	};

	/**
	 * #1191 — runs `fetchOnce` until the document is ready and saves it by itself: the merchant clicks ONCE. The first
	 * «ещё готовится» answer says «Документ формируется…» (one toast, however many polls follow); the caller's busy
	 * marker stays up the whole time. The wait is cancelled when the page unmounts, and a failure — or the cap
	 * running out — is said once, in the page.
	 *
	 * @return the saved document, or `null` when it failed or was cancelled.
	 */
	const fetchAndSaveDocument = (
		fetchOnce: ( signal: AbortSignal ) => Promise<OrderDocument>
	): Promise<OrderDocument | null> => {
		const controller = new AbortController();

		documentPolls.current.add( controller );

		return pollUntilReady( fetchOnce, {
			signal: controller.signal,
			onPending: ( attempt ) => {
				if ( 1 !== attempt ) {
					return;
				}

				const text = __( 'Документ формируется…', 'woodev-plugin-framework' );

				setActionNotice( { status: 'info', text } );
				dispatch( noticesStore ).createInfoNotice( text, { type: 'snackbar', id: DOCUMENT_PENDING_NOTICE } );
			},
		} )
			.then( ( doc ) => {
				// The inline «формируется» line has done its job; leaving it up beside a finished download would lie.
				setActionNotice( ( current ) => ( current && 'info' === current.status ? null : current ) );
				saveDocument( doc );
				return doc;
			} )
			.catch( ( err: { message?: string } ) => {
				// Leaving the page is not a failure: say nothing — and take the «формируется» line down with the wait.
				if ( isPollCancelled( err ) ) {
					setActionNotice( ( current ) => ( current && 'info' === current.status ? null : current ) );
				} else {
					const text =
						( err && err.message ) ||
						__( 'Не удалось получить документ у перевозчика.', 'woodev-plugin-framework' );

					setActionNotice( { status: 'error', text } );
					dispatch( noticesStore ).createErrorNotice( text, { type: 'snackbar' } );
				}

				return null;
			} )
			.finally( () => {
				documentPolls.current.delete( controller );

				// The wait is over, however it ended: the «формируется» toast has nothing left to say — once the
				// LAST wait is over. The notice is shared by every download, and one finishing must not take it
				// down while another is still polling.
				if ( 0 === documentPolls.current.size ) {
					dispatch( noticesStore ).removeNotice( DOCUMENT_PENDING_NOTICE );
				}
			} );
	};

	/**
	 * #1134 / #1191 — one carrier document for one order: the row is busy (button disabled, busy bar) from the click
	 * until the file is saved.
	 */
	const downloadDocument = ( row: ActionableOrder, type: string ) => {
		const token = claimRows( [ row.id ], type );

		fetchAndSaveDocument( ( signal ) => fetchOrderDocument( row.id, type, signal ) ).finally( () => {
			releaseRows( [ row.id ], token );
		} );
	};

	/**
	 * #1192 — ONE file (waybills, barcodes) for the selected orders. Every selected row is busy meanwhile; the
	 * selection stays, since nothing changed. The orders the carrier or the framework left out are named in a warning.
	 */
	const printBulkDocument = ( type: string, ids: number[] ) => {
		// One bulk document at a time, and never over rows another operation is still busy with.
		if ( bulkDocumentOwner.current || ids.some( ( id ) => rowOwners.current.has( id ) ) ) {
			return;
		}

		const token = claimRows( ids, `print:${ type }` );

		bulkDocumentOwner.current = token;
		setBulkDocumentBusy( true );

		const numberOf = ( id: number ): string => {
			const found = ( rows || [] ).find( ( r ) => r.id === id );

			return found ? String( found.order_number ) : String( id );
		};

		fetchAndSaveDocument( ( signal ) => fetchBulkDocument( ids, type, signal ) )
			.then( ( doc ) => {
				if ( ! doc || 'pending' === doc.kind ) {
					return;
				}

				const skipped = doc.skipped || [];
				const printed = ids.length - skipped.length;
				const messages: BulkActionResult[ 'messages' ] = {
					success: sprintf(
						/* translators: %d: number of orders in the downloaded file. */
						__( 'Документ готов. Заказов в файле: %d.', 'woodev-plugin-framework' ),
						printed
					),
				};

				dispatch( noticesStore ).createSuccessNotice( messages.success as string, { type: 'snackbar' } );

				if ( skipped.length > 0 ) {
					messages.warning = skippedSentence( skipped, numberOf );
					dispatch( noticesStore ).createWarningNotice( messages.warning, { type: 'snackbar' } );
				}

				setBulkNotice( messages );
			} )
			.finally( () => {
				releaseRows( ids, token );

				if ( bulkDocumentOwner.current === token ) {
					bulkDocumentOwner.current = null;
					setBulkDocumentBusy( false );
				}
			} );
	};

	/**
	 * A request may only close the input dialog it owns (#1180): the one opened for THIS order and action. A slow
	 * «Обновить» on order A settling while the merchant fills in the courier dialog of order B must not take B's values.
	 */
	const closeActionInputOf = ( row: ActionableOrder, action: OrderRowAction ) =>
		setActionInput( ( current ) =>
			current && current.row.id === row.id && current.action.action === action.action ? null : current
		);

	const performAction = ( row: ActionableOrder, action: OrderRowAction, payload?: OrderActionPayload, confirmed = false ) => {
		if ( action.document ) {
			downloadDocument( row, action.action );
			return;
		}

		setActionRowStates( ( current ) => ( {
			...current,
			[ row.id ]: { pendingAction: action.action, confirmingAction: null },
		} ) );

		// Captured NOW, before the request goes out — compared against the live ref
		// when the response comes back, so a refetch that lands first (the merchant
		// switched scope/filter/page while the action was in flight) is detected.
		const generation = fetchGeneration.current;

		( payload
			? performOrderAction( row.id, action.action, payload )
			: confirmed
			? performOrderAction( row.id, action.action, undefined, true )
			: performOrderAction( row.id, action.action ) )
			.then( ( res ) => {
				// #1180: the dialog of an action with fields closes with the action — THIS action's dialog only.
				closeActionInputOf( row, action );
				// A single order's action may change what a toolbar button counts («Нужно вызвать курьера»).
				refreshToolbarActions();
				setActionNotice( { status: 'success', text: res.message } );
				dispatch( noticesStore ).createSuccessNotice( res.message, { type: 'snackbar' } );

				// The action really did happen — the notice above always shows. Only the
				// row swap is conditional: a table refetched since this action started is
				// no longer the view this row belongs in.
				if ( fetchGeneration.current === generation ) {
					setRows( ( current ) =>
						current ? current.map( ( r ) => ( r.id === row.id ? res.row : r ) ) : current
					);
				}
				setActionRowStates( ( current ) => {
					const next = { ...current };
					delete next[ row.id ];
					return next;
				} );
				setPreviewOrderId( ( current ) => ( current === row.id ? null : current ) );
				// A cached preview describes the order BEFORE the action; drop it, or a second
				// click on the eye would reopen the stale one instantly (which is exactly what
				// the cache makes possible).
				setPreviewCache( ( current ) => {
					const next = { ...current };
					delete next[ row.id ];
					return next;
				} );
			} )
			.catch( ( err: { message?: string; code?: string; data?: { errors?: OrderActionFieldError[] } } ) => {
				// #1180: the server refused the VALUES, not the action — nothing ran. The dialog stays open
				// with each message under its field; no toast, the merchant is looking at the form.
				if ( payload && err && 'woodev_shipping_orders_invalid_payload' === err.code ) {
					setActionInputErrors( err.data?.errors ?? [] );
					setActionInputMessage( '' );
					setActionRowStates( ( current ) => {
						const next = { ...current };
						delete next[ row.id ];
						return next;
					} );
					return;
				}

				const text =
					( err && err.message ) ||
					__( 'Не удалось выполнить действие.', 'woodev-plugin-framework' );

				setActionNotice( { status: 'error', text } );
				dispatch( noticesStore ).createErrorNotice( text, { type: 'snackbar' } );
				// #1180: a refusal that is not about one field (the carrier said no) is also shown IN the dialog,
				// which stays open — the values are worth keeping for a second try.
				if ( payload && 'woodev_shipping_order_locked' !== err?.code ) {
					setActionInputMessage( text );
				} else {
					closeActionInputOf( row, action );
				}
				setActionRowStates( ( current ) => {
					const next = { ...current };
					delete next[ row.id ];
					return next;
				} );
				setPreviewOrderId( ( current ) => ( current === row.id ? null : current ) );
				// A cached preview describes the order BEFORE the action; drop it, or a second
				// click on the eye would reopen the stale one instantly (which is exactly what
				// the cache makes possible).
				setPreviewCache( ( current ) => {
					const next = { ...current };
					delete next[ row.id ];
					return next;
				} );
				// #1000 — another manager took the order's edit lock after this table loaded: the
				// server now builds the row locked, so refetch and grey it at once instead of
				// letting a second click repeat the 409.
				if ( err && 'woodev_shipping_order_locked' === err.code ) {
					setReloadKey( ( key ) => key + 1 );
				}
			} );
	};

	/**
	 * #874 — sends one bulk action over the currently selected ids. Every targeted id is
	 * marked busy in the SAME `actionRowStates` map a single-row action uses (so the `cb`
	 * column disables and #873's busy bar shows for every targeted row, not just one),
	 * and cleared from it once the request settles either way — success, failure, or a
	 * network-level rejection with no `messages` at all.
	 *
	 * ⚠ Selection clearing is SELECTIVE, per the brief: only the ids present in the
	 * response's `rows` (the ones that actually changed) drop out of `selectedIds`; a
	 * skipped or failed id stays selected, since nothing happened to it.
	 */
	const performBulkAction = ( action: string, ids: number[] ) => {
		const token = claimRows( ids, action );

		const generation = fetchGeneration.current;

		const clearBusy = () => releaseRows( ids, token );
		// The rows as sent: a failed order is named from them even if the table has moved on by the answer.
		const sentRows = rows || [];

		performBulkOrderAction( action, ids )
			.then( ( res: BulkActionResult ) => {
				setBulkNotice( { ...res.messages, failures: describeBulkFailures( res.failures || [], sentRows ) } );

				if ( res.messages.success ) {
					dispatch( noticesStore ).createSuccessNotice( res.messages.success, { type: 'snackbar' } );
				}
				if ( res.messages.error ) {
					dispatch( noticesStore ).createErrorNotice( res.messages.error, { type: 'snackbar' } );
				}
				if ( res.messages.warning ) {
					dispatch( noticesStore ).createWarningNotice( res.messages.warning, { type: 'snackbar' } );
				}

				const changedIds = new Set( res.rows.map( ( r ) => r.id ) );

				refreshToolbarActions();

				// Same reason as the single-action path: a cached preview of an order this
				// bulk run changed is now stale, and the cache would serve it instantly.
				setPreviewCache( ( current ) => {
					const next = { ...current };
					changedIds.forEach( ( id ) => delete next[ id ] );
					return next;
				} );

				if ( fetchGeneration.current === generation ) {
					setRows( ( current ) =>
						current
							? current.map( ( r ) => {
									const updated = res.rows.find( ( u ) => u.id === r.id );
									return updated || r;
							  } )
							: current
					);
				}

				setSelectedIds( ( current ) => {
					const next = new Set( current );
					changedIds.forEach( ( id ) => next.delete( id ) );
					return next;
				} );

				clearBusy();
			} )
			.catch( ( err: { message?: string } ) => {
				const text =
					( err && err.message ) ||
					__( 'Не удалось выполнить массовое действие.', 'woodev-plugin-framework' );

				setBulkNotice( { error: text } );
				dispatch( noticesStore ).createErrorNotice( text, { type: 'snackbar' } );
				clearBusy();
			} );
	};

	/**
	 * A `destructive` action's first click never reaches the network — it only flips
	 * this row into the inline «Да / Нет» confirm state. A second click on the SAME
	 * action (now rendered as «Да») is what {@link ActionsCell} routes back here as the
	 * real confirmation, so a non-destructive action and a confirmed destructive one
	 * both end up calling {@link performAction} the same way.
	 */
	const onActionClick = ( row: ActionableOrder, action: OrderRowAction ) => {
		// #1000 — an action greyed out for another manager's edit lock does nothing; the server would
		// refuse it with a 409 anyway.
		if ( action.disabled ) {
			return;
		}

		// #972 — «Редактировать» opens the wizard on this order; nothing goes to the carrier, so it
		// skips the pending/confirm bookkeeping below. A preview it was clicked in closes first —
		// two modals stacked would leave the stale preview under the wizard.
		if ( EDIT_ACTION === action.action ) {
			setPreviewOrderId( null );
			setWizard( { orderId: row.id } );
			return;
		}

		// #1180 — an action that declares fields asks for them first, in a dialog; its submit is what runs it.
		// The dialog IS the confirmation, so a destructive one does not ask twice. A preview it was clicked in
		// closes first, like the wizard above: two modals stacked leave a stale preview underneath.
		if ( action.fields && action.fields.length > 0 ) {
			setPreviewOrderId( null );
			setActionInputErrors( [] );
			setActionInputMessage( '' );
			setActionInput( { row, action } );
			return;
		}

		if ( action.destructive && actionRowStates[ row.id ]?.confirmingAction !== action.action ) {
			setActionRowStates( ( current ) => ( {
				...current,
				[ row.id ]: { pendingAction: null, confirmingAction: action.action },
			} ) );
			return;
		}

		// #1204: reaching here for a destructive action means the merchant said «Да» — the server requires it for a paid one.
		performAction( row, action, undefined, true === action.destructive );
	};

	/** «Нет» on the inline confirm — drops the row back to its normal, un-confirming state. */
	const onCancelConfirm = ( orderId: number ) => {
		setActionRowStates( ( current ) => {
			const next = { ...current };
			delete next[ orderId ];
			return next;
		} );
	};

	/** #874 — one row's `cb` checkbox toggled. */
	const onToggleSelected = ( orderId: number, checked: boolean ) => {
		setSelectedIds( ( current ) => {
			const next = new Set( current );
			if ( checked ) {
				next.add( orderId );
			} else {
				next.delete( orderId );
			}
			return next;
		} );
	};

	// #874: every row on the CURRENT page that has a checkbox at all — never the ones
	// `CheckboxCell` renders nothing for, never another page's ids, since `rows` only ever
	// holds this page's data.
	const checkableIds = ( rows || [] )
		.filter( hasBulkableActions )
		.map( ( r ) => r.id );
	const selectAllChecked =
		checkableIds.length > 0 && checkableIds.every( ( id ) => selectedIds.has( id ) );

	// #1192: the picker's entries — the print ones only while a row on screen can print in bulk.
	const bulkActions = bulkActionsFor( rows );
	/** #1345 — a pick whose option left the menu (page, filter or refresh) reads as nothing chosen. */
	const bulkValue = bulkActions.some( ( a ) => a.action === bulkAction ) ? bulkAction : '';

	/** The header `cb`'s select-all — sets the underlying selection directly, busy rows included. */
	const onSelectAll = ( checked: boolean ) => {
		setSelectedIds( ( current ) => {
			const next = new Set( current );
			checkableIds.forEach( ( id ) => {
				if ( checked ) {
					next.add( id );
				} else {
					next.delete( id );
				}
			} );
			return next;
		} );
	};

	/** #874 — the bulk picker's «Применить»: a destructive pick confirms first, same as a row action. */
	const onBulkApply = () => {
		const chosen = bulkActions.find( ( a ) => a.action === bulkAction );

		if ( ! chosen || 0 === selectedIds.size || bulkDocumentOwner.current ) {
			return;
		}

		if ( chosen.document ) {
			printBulkDocument( chosen.document, Array.from( selectedIds ) );
			return;
		}

		if ( chosen.destructive ) {
			setBulkConfirming( chosen );
			return;
		}

		performBulkAction( chosen.action, Array.from( selectedIds ) );
	};

	const onBulkConfirm = () => {
		if ( ! bulkConfirming ) {
			return;
		}

		performBulkAction( bulkConfirming.action, Array.from( selectedIds ) );
		setBulkConfirming( null );
	};

	/** #875 — the eye button opens the preview `Modal` for that order. */
	const onOpenPreview = ( orderId: number ) => {
		if ( previewCache[ orderId ] ) {
			setPreviewOrderId( orderId );
			return;
		}

		setPreviewLoadingId( orderId );

		fetchOrderPreview( orderId )
			.then( ( res ) => {
				setPreviewCache( ( current ) => ( { ...current, [ orderId ]: res } ) );
				setPreviewLoadingId( null );
				setPreviewOrderId( orderId );
			} )
			.catch( ( err: { message?: string } ) => {
				const text =
					( err && err.message ) ||
					__( 'Не удалось загрузить заказ.', 'woodev-plugin-framework' );

				setPreviewLoadingId( null );
				setActionNotice( { status: 'error', text } );
				dispatch( noticesStore ).createErrorNotice( text, { type: 'snackbar' } );
			} );
	};

	// ⚠ Bulk group FIRST, search second (operator, rig round 3). `TableCard` renders this
	// array in order, so DOM order is the desktop order: the group sits at the left and the
	// search field takes the rest of the row, ending at the right edge. On a narrow screen
	// `style.scss` flips them — search full width on top, the group beneath — which is the
	// opposite priority and the reason this is not just `flex-direction` on one breakpoint.
	// ⚠ ONE element, not two. `TableCard` gives each entry of `actions` its own slot child,
	// and WooCommerce's own `.woocommerce-table__actions` stretches those children to the
	// full row — measured on the rig: both controls came back 1146px wide and stacked. Fighting
	// that with specificity would be a bet on their internals; owning one wrapper and laying it
	// out ourselves is not.
	const actions = [
		<div className="woodev-orders__toolbar-row" key="toolbar">
			<BulkActionsBar
				actions={ bulkActions }
				selectedCount={ selectedIds.size }
				busy={ bulkDocumentBusy }
				value={ bulkValue }
				onChange={ setBulkAction }
				onApply={ onBulkApply }
				confirming={ bulkConfirming }
				onConfirm={ onBulkConfirm }
				onCancelConfirm={ () => setBulkConfirming( null ) }
			/>
			<SearchControl
				value={ searchInput }
				placeholder={ __( 'Поиск по заказам…', 'woodev-plugin-framework' ) }
				onChange={ setSearchInput }
			/>
		</div>,
	];

	// #835: carrier SCOPE and display MODE are two independent `FilterPicker`s
	// now, each on its own param — see `filters.ts`'s `CARRIER_PARAM`/
	// `FILTER_PARAM` doc comments for why. Each one's `staticParams` carries
	// the OTHER picker's param plus the date-range/advanced keys, or a pick on
	// one silently drops the other (`FilterPicker`'s own contract). `paged` is
	// deliberately in neither list — it is component state, not a URL param at
	// all here — so it still cannot survive a change and strand the merchant on
	// a page that no longer exists.
	const carrierConfig: WcFilterPickerConfig = {
		label: __( 'Перевозчик', 'woodev-plugin-framework' ),
		param: CARRIER_PARAM,
		// `SCOPE_PARAM` (#841) belongs to neither picker's config, so it would survive
		// `getAllFilterParams()` on its own — it is listed for the same reason as the
		// rest: «which work queue am I in» is independent of carrier, and the list is
		// where that intent is written down.
		staticParams: [ FILTER_PARAM, SCOPE_PARAM, ...DATE_AND_ADVANCED_PARAMS ],
		showFilters: () => true,
		defaultValue: ALL_CARRIERS,
		/**
		 * #855: the number comes from the RESPONSE, not from the inlined bootstrap, so
		 * it describes the same orders the table beside it does — pick «С начала
		 * недели» and «СДЭК (3)» means three this week, not three ever.
		 *
		 * ⚠ No number at all until a response has arrived, and «(0)» is not the same
		 * statement. `undefined` here is «мы ещё не считали»; zero is «посчитали, и их
		 * нет». Rendering the second while meaning the first is how a merchant reads a
		 * loading page as an empty shop.
		 */
		filters: providers.map( ( p ) => {
			const count = carrierCounts ? carrierCounts[ p.id ] : undefined;

			return {
				label: undefined === count ? p.label : `${ p.label } (${ count })`,
				value: p.id,
			};
		} ),
	};

	const dateApi = window.wc?.date;
	// ⚠ `window.wc.currency` is the MODULE, not the factory — measured on the rig:
	// `typeof wc.currency === 'object'` and it is NOT callable, while
	// `wc.currency.CurrencyFactory` is the function and calling it returns the
	// instance `AdvancedFilters` wants. Calling the module directly threw
	// `TypeError: B is not a function` and took the whole wc-admin app down.
	const currency = window.wc?.currency?.CurrencyFactory?.();
	const orderStatusOptions = window.wc?.wcSettings?.getSetting<Record<string, string>>(
		'orderStatuses',
		{}
	);
	const advancedFiltersConfig = buildAdvancedFiltersConfig(
		DELIVERY_STATUS_LABELS,
		orderStatusOptions,
		getReachableDeliveryStatuses()
	);

	const TableCard = window.wc?.components?.TableCard;
	const FilterPicker = window.wc?.components?.FilterPicker;
	const AdvancedFilters = window.wc?.components?.AdvancedFilters;
	const navigation = window.wc?.navigation;

	if ( ! TableCard ) {
		return (
			<Notice status="error" isDismissible={ false }>
				{ __(
					'Компонент WooCommerce «TableCard» недоступен — обновите WooCommerce.',
					'woodev-plugin-framework'
				) }
			</Notice>
		);
	}

	// Each control below is checked again, inline, right where it renders — TS
	// only narrows `dateApi`/`currency` etc. from the actual condition guarding
	// that JSX, not from a boolean copy of it — so this is only for the wrapper
	// `<div>`'s own visibility.
	/**
	 * The advanced block is revealed by the display-mode picker's LAST option
	 * (#835 — its own `FILTER_PARAM`, split from the carrier picker), never
	 * standing open. Read from the URL like every other filter here —
	 * `FilterPicker` navigates instead of calling back.
	 */
	const advancedOpen = isAdvancedFiltersOpen( getQuery() );

	// The display-mode picker (#835) is offered whenever `FilterPicker` exists, so it
	// subsumes the carrier picker's own condition — `hasCarrierFilter` only decides
	// whether the CARRIER picker renders, further down, not whether the row does.
	const hasAnyFilterControl = Boolean(
		( FilterPicker && navigation ) ||
			( navigation && dateApi ) ||
			( advancedOpen && AdvancedFilters && navigation && currency )
	);

	return (
		<>
			{ /*
			 * #969 — the one «Создать заказ» button, shared by every carrier (the page is
			 * shared, #694; O2). Left-aligned, right under the page's own title, the way
			 * WooCommerce's «Orders → Add order» sits beside its `<h1>` (operator rig
			 * acceptance round 2, #710, finding 1) — NOT a `WooHeaderItem` fill into
			 * `woocommerce-layout__header`: measured against the shipped WooCommerce 11.1.0
			 * admin bundle, `woocommerce_header_item` is defined by `@woocommerce/admin-layout`
			 * but no `<Slot>` in this build's `Header` consumes it, so a Fill there renders
			 * into nothing. `TableCard`'s own `title` also cannot host it: that string is
			 * reused verbatim as the inner `<Table>`'s `caption`, so a `Button` element there
			 * would land inside a `<caption>` — invalid content for the element and a broken
			 * announcement for screen readers. This is the fallback the brief authorized.
			 */ }
			<div className="woodev-orders__create-row">
				<Button variant="primary" onClick={ () => setWizard( { orderId: null } ) }>
					{ __( 'Создать заказ', 'woodev-plugin-framework' ) }
				</Button>
				{ /* s164 — what a carrier declares as a page-level action («Вызвать курьера»): the server decides whether it shows. */ }
				{ toolbarActions.map( ( button ) => (
					<Button
						key={ button.id }
						variant="secondary"
						className="woodev-orders__toolbar-button"
						icon={ <span className={ `dashicons dashicons-${ button.icon || 'controls-play' }` } aria-hidden="true" /> }
						title={ button.title || undefined }
						onClick={ () => setToolbarDialog( button ) }
					>
						{ button.label }
						{ null !== button.count && <span className="woodev-orders__toolbar-count">{ button.count }</span> }
					</Button>
				) ) }
			</div>
			{ /*
			 * #837 defect 5: a rejected query parameter used to return this
			 * `Notice` INSTEAD OF the whole page, leaving bare text on an
			 * otherwise empty screen with no way back. It now renders ABOVE the
			 * filter row and table, which stay mounted, so the merchant can use
			 * the very controls that caused the error to fix it.
			 */ }
			{ error && (
				<Notice status="error" isDismissible={ false }>
					{ error }
				</Notice>
			) }
			{ /* #1007 — background carrier exports still running; the server words the sentence. */ }
			<ExportsInProgressNotice />
			{ /* #824 — one row action's outcome, in the SAME slot as the fetch error above. */ }
			{ actionNotice && (
				<Notice
					status={ actionNotice.status }
					isDismissible
					onRemove={ () => setActionNotice( null ) }
				>
					{ actionNotice.text }
				</Notice>
			) }
			{ /*
			 * #874 — a bulk response can carry BOTH sentences at once (partial failure);
			 * both render, per the operator, so this is two `Notice`s, not one.
			 */ }
			{ bulkNotice?.success && (
				<Notice
					status="success"
					isDismissible
					onRemove={ () => setBulkNotice( ( current ) => current && { ...current, success: undefined } ) }
				>
					{ bulkNotice.success }
				</Notice>
			) }
			{ bulkNotice?.error && (
				<Notice
					status="error"
					isDismissible
					onRemove={ () => setBulkNotice( ( current ) => current && { ...current, error: undefined } ) }
				>
					{ bulkNotice.error }
					<BulkFailureList lines={ bulkNotice.failures || [] } />
				</Notice>
			) }
			{ bulkNotice?.warning && (
				<Notice
					status="warning"
					isDismissible
					onRemove={ () => setBulkNotice( ( current ) => current && { ...current, warning: undefined } ) }
				>
					{ bulkNotice.warning }
				</Notice>
			) }
			{ hasAnyFilterControl && (
				<div className="woodev-orders__filters">
					<div className="woodev-orders__header">
					{ /*
					 * The basic pickers sit on ONE row. WooCommerce's own
					 * «Аналитика → Заказы» puts both inside a single flex
					 * `.woocommerce-filters__basic-filters` — measured on the rig,
					 * 08.09.2026. Stacking them was a defect the operator caught.
					 */ }
					<div className="woodev-orders__basic-filters">
					{ hasCarrierFilter && FilterPicker && navigation && (
						<FilterPicker
							config={ carrierConfig }
							path={ navigation.getPath() }
							query={ navigation.getQuery() }
						/>
					) }
					{ /*
					 * #855: OUR control, not `DateRangeFilterPicker` — the default
					 * period on this page is «всё время», which theirs cannot offer
					 * (its preset list comes from `@woocommerce/date`'s module export,
					 * not from a prop). It reuses their calendar for the custom range
					 * and their class names for the shape.
					 *
					 * Degrades — renders nothing for this one control — when `wc-date`
					 * is unavailable (an older WooCommerce), the same degrade rule
					 * the page's other WooCommerce-dependent parts follow, rather than crashing the whole page over one
					 * missing filter. Without `wc.date` there is nothing to resolve a
					 * period INTO, so a picker that still rendered would write a URL
					 * that filters nothing.
					 */ }
					{ navigation && dateApi && (
						<PeriodPicker
							query={ getQuery() }
							dateApi={ dateApi }
							onUpdate={ ( patch ) => {
								navigation.updateQueryString?.(
									patch,
									navigation.getPath(),
									navigation.getQuery()
								);
							} }
						/>
					) }
					</div>
					{ /*
					 * ⚠ The «Статус данных» block is a SIBLING of the pickers, not one of
					 * them — that is how WooCommerce lays its own out, measured on the rig
					 * 09.09.2026: `.woocommerce-analytics-report-header` is the flex row, and
					 * it holds `.woocommerce-filters` and the status wrapper side by side.
					 * Putting it INSIDE the pickers row is what made it wrap onto its own
					 * line (operator, same day). It manages its own visibility.
					 */ }
					<DataStatusPanel />
					</div>
					{ /*
					 * The display MODE is a TOGGLE, not a picker — operator, 09.09.2026, on the
					 * rig. While «Показать» held one axis (a specific carrier OR a pointwise
					 * filter across all of them) a list was the honest control. Splitting the
					 * carrier out onto its own picker (#835) left this one with exactly two
					 * states, and a two-state list is a wasted click plus a false promise of a
					 * third option. The control type carries part of the meaning (Rule 10a).
					 *
					 * It sits on its OWN row BENEATH the two pickers, not between them — operator,
					 * 09.09.2026, after seeing it wedged in the middle. A toggle has no label above
					 * it, so in a row of labelled selects it reads as something that fell out of
					 * alignment rather than as a control of its own.
					 *
					 * ⚠ Turning it OFF must also clear the advanced filters, and that is now OUR
					 * job: the clearing used to come free from `FilterPicker.update()`'s
					 * hard-coded `param === 'filter'` branch, which no longer runs. See
					 * `advancedFiltersToggleQuery()`.
					 */ }
					{ navigation && (
						<div className="woodev-orders__mode-toggle">
							<ToggleControl
								__nextHasNoMarginBottom
								label={ __( 'Расширенные фильтры', 'woodev-plugin-framework' ) }
								checked={ advancedOpen }
								onChange={ ( next: boolean ) => {
									navigation.updateQueryString?.(
										advancedFiltersToggleQuery( next ),
										navigation.getPath(),
										navigation.getQuery()
									);
								} }
							/>
						</div>
					) }
					{ /*
					 * NOT a permanently visible region: revealed by the display-mode TOGGLE
					 * above (#835, operator 09.09.2026), the way Analytics reveals its own.
					 *
					 * `currency` is required by `AdvancedFilters`' own contract (its
					 * README: an instance of `@woocommerce/currency`'s `CurrencyFactory`).
					 * No instance means the runtime is missing `wc-currency`, and this
					 * control degrades the same way as the other two.
					 */ }
					{ advancedOpen && AdvancedFilters && navigation && currency && (
						<MatchLabelScope>
							<AdvancedFilters
								config={ advancedFiltersConfig }
								path={ navigation.getPath() }
								query={ navigation.getQuery() }
								siteLocale="ru_RU"
								currency={ currency }
							/>
						</MatchLabelScope>
					) }
				</div>
			) }
			{ /*
			 * ⚠ The scope links sit BETWEEN the filter row and the table — their own
			 * row, outside `.woodev-orders__filters` entirely (#841, operator
			 * 11.09.2026, ASCII mock). NOT in the row of pickers: he has corrected
			 * that row's geometry twice in two days, and a counted-link pair is not a
			 * filter control anyway — it is the same «Все (134) | Новые (7)» row an
			 * ordinary WordPress list puts directly above its table.
			 */ }
			{ scopeCounts && <ScopeLinks scope={ urlFilters.scope } counts={ scopeCounts } /> }
			<div ref={ tableHost }>
				<TableCard
					className="woodev-orders"
					title={ __( 'Заказы доставки', 'woodev-plugin-framework' ) }
					headers={ buildHeaders( {
						selectAllChecked,
						selectAllDisabled: 0 === checkableIds.length,
						onSelectAll,
					} ) }
					rows={
						null === rows
							? []
							: rows.map( ( row ) =>
									buildRow( row, {
										rowState: actionRowStates[ row.id ],
										onActionClick,
										onCancelConfirm,
										selected: selectedIds.has( row.id ),
										onToggleSelected,
										onOpenPreview,
										previewLoadingId,
									} )
							  )
					}
					rowsPerPage={ perPage }
					totalRows={ total }
					isLoading={ null === rows }
					query={ { orderby, order: order.toLowerCase(), paged: String( page ) } }
					onSort={ onSort }
					onPageChange={ setPage }
					onQueryChange={ onQueryChange }
					actions={ actions }
					hasSearch
					showMenu
					emptyMessage={ __( 'Заказов доставки пока нет.', 'woodev-plugin-framework' ) }
					summary={
						null === rows
							? undefined
							: [ { label: __( 'Заказов', 'woodev-plugin-framework' ), value: total } ]
					}
				/>
			</div>
			{ /* WooCommerce's pagination draws no page-size picker for a result of 25 rows or fewer, so the footer gets ours
			     there; above that its own picker is the one shown. */ }
			{ footer &&
				null !== rows &&
				total <= PER_PAGE_SIZES[ 0 ] &&
				createPortal(
					<Pager
						page={ 1 }
						perPage={ perPage }
						total={ total }
						sizes={ PER_PAGE_SIZES }
						sizeLabel={ __( 'Заказов на странице', 'woodev-plugin-framework' ) }
						messages={ NO_PAGER_MESSAGES }
						onPage={ setPage }
						onPerPage={ onQueryChange( 'per_page' ) }
					/>,
					footer
				) }
			{ /* #875 — opened only once its data is in hand, from `previewCache`; see
			     `onOpenPreview()` for the fetch, the icon spinner and the cache. */ }
			{ null !== previewOrderId && previewCache[ previewOrderId ] && (
				<OrderPreviewModal
					preview={ previewCache[ previewOrderId ] }
					rowState={ actionRowStates[ previewOrderId ] }
					onActionClick={ onActionClick }
					onCancelConfirm={ onCancelConfirm }
					onClose={ () => setPreviewOrderId( null ) }
				/>
			) }
			{ null !== actionInput && actionInput.action.fields && (
				<ActionInputModal
					orderId={ actionInput.row.id }
					action={ { ...actionInput.action, fields: actionInput.action.fields } }
					errors={ actionInputErrors }
					message={ actionInputMessage }
					busy={ actionRowStates[ actionInput.row.id ]?.pendingAction === actionInput.action.action }
					onSubmit={ ( payload ) => performAction( actionInput.row, actionInput.action, payload ) }
					onClose={ () => setActionInput( null ) }
				/>
			) }
			{ null !== toolbarDialog && (
				<ToolbarDialog
					button={ toolbarDialog }
					onClose={ () => setToolbarDialog( null ) }
					onChanged={ () => setReloadKey( ( key ) => key + 1 ) }
				/>
			) }
			{ null !== wizard && (
				<OrderWizard
					orderId={ wizard.orderId }
					forDelivery={ wizard.forDelivery }
					onClose={ closeWizard }
					onSaved={ onWizardSaved }
				/>
			) }
			{ /* #824 round 2 — native WP toasts, the same queue the settings page uses. Rendered
			     last so it floats over the page rather than sitting inside the table card. */ }
			<SnackbarList
				className="woodev-orders__snackbars"
				notices={ snackbars }
				onRemove={ ( id: string ) => dispatch( noticesStore ).removeNotice( id ) }
			/>
		</>
	);
}
