/**
 * Source-level guards for the records tables' fit (#1918: Ozon Seller «Товары» and «Сопоставление» scrolled inside their card at a
 * 1024px window with the WordPress menu expanded: 883px in a 784px card, 772px in a 750px card).
 *
 * jsdom does not run the cascade, so these cannot prove the geometry — that was measured on the rig (Playwright, the compiled
 * stylesheet served in place of the rig's, 1280 and 1024px, the menu expanded and folded). What they pin are the decisions a later
 * edit would silently undo:
 *
 *  1. the cells pad 8px through one variable, like «Заказы доставки» (#1909);
 *  2. a sortable left-aligned heading's button pads nothing on EITHER side: its 12px right padding sat after the sort arrow of every
 *     sortable column;
 *  3. the article column is 14ch in a narrow card (the products table's own 19ch rule is gone) and takes a second line before it is
 *     cut (#2058); only the products table's article is wider, and only in a card of 1100px and more. A price and a stock are 12ch, the
 *     name's floor is 10ch (#1945: 12ch, plus the variations' 28px expand column, made «Товары сайта» 813px in the 784px card).
 *  4. what makes a column rigid is allowed to wrap (#1945, #1930): a badge breaks at its spaces, a date breaks from its time, the buyer
 *     breaks anywhere, and a right-aligned sortable heading pads nothing around its button.
 *  5. a table that still scrolls draws its bar: the standard `scrollbar-color` switches `::-webkit-scrollbar` off, and on macOS the
 *     standard bar is the overlay one, hidden until the table is touched (#1930).
 *
 * Measured on the rig (Playwright against :8973, the page's marketplace stylesheet and bundle replaced by the compiled worktree ones,
 * 1024px, the WP menu expanded; the table's own scrollWidth, then its minimum content width in a 200px card): «Товары сайта» 813 → 784
 * (minimum 754), «Заказы маркетплейсов» of the second account 855 → 784 (minimum 740), «Карточки Ozon» 784/784 (minimum 699–741),
 * «Сопоставление» 750/750 (unchanged).
 *
 * @see src/admin-records/style.scss
 */

'use strict';

const fs = require( 'fs' );
const path = require( 'path' );

const scss = fs.readFileSync( path.join( __dirname, '../../src/admin-records/style.scss' ), 'utf8' );

/** The body of the first block whose opening line contains `needle`, braces balanced. */
function block( source, needle ) {
	const start = source.indexOf( needle );

	expect( start ).toBeGreaterThanOrEqual( 0 );

	const open = source.indexOf( '{', start );
	let depth = 0;

	for ( let i = open; i < source.length; i++ ) {
		depth += '{' === source[ i ] ? 1 : '}' === source[ i ] ? -1 : 0;

		if ( 0 === depth ) {
			return source.slice( open + 1, i );
		}
	}

	throw new Error( 'unbalanced block for ' + needle );
}

describe( 'the records table cells', () => {
	test( 'pad 8px through one variable', () => {
		expect( scss ).toContain( '$cell-padding: 8px;' );

		const cells = block( scss, '.woocommerce-table__header,\n\t.woocommerce-table__item {' );

		expect( cells ).toMatch( /padding-left: \$cell-padding;[^}]*padding-right: \$cell-padding;/ );
	} );

	test( 'a sortable left-aligned heading pads like its cells and its button pads nothing on either side', () => {
		const sortable = block( scss, '.woocommerce-table__header.is-left-aligned.is-sortable {' );

		expect( sortable ).toMatch( /^\s*padding-left: \$cell-padding;/ );

		const button = block( sortable, '.components-button' );

		expect( button ).toMatch( /padding-left: 0;/ );
		expect( button ).toMatch( /padding-right: 0;/ );
	} );
} );

describe( 'the columns of the products and mappings tables', () => {
	test( 'the article is 14ch in every table, with no products-only widening of a narrow card', () => {
		const article = block( scss, '.woodev-records__col-sku,\n\t.woodev-records__col-offer_id {' );
		const wide = block( scss, '@container woodev-records-table (min-width: 1100px)' );

		expect( article ).toMatch( /max-width: 14ch;\s*width: 14ch;/ );
		expect( scss.replace( wide, '' ) ).not.toMatch( /\.woodev-records__col-sku\s*\{/ );
		expect( scss ).not.toContain( '19ch' );
	} );

	test( 'a long article takes a second line before it is cut; a cell with two articles keeps one line each', () => {
		const article = block( scss, '.woodev-records__col-sku,\n\t.woodev-records__col-offer_id {' );
		const clamp = block( article, '> .woodev-records__text,\n\t\t.woodev-records__stack > span:only-child > .woodev-records__text' );

		expect( clamp ).toMatch( /line-clamp: 2;/ );
		expect( clamp ).toMatch( /white-space: normal;/ );
	} );

	test( 'a line marked whole is never clipped, in the article column or in the name column (#2029)', () => {
		const whole = block( scss, '.woodev-records__col .woodev-records__stack .woodev-records__text.is-full {' );

		expect( whole ).toMatch( /white-space: normal;/ );
		expect( whole ).toMatch( /overflow: visible;/ );
		expect( whole ).toMatch( /line-clamp: none;/ );
	} );

	test( 'only the products table\'s article widens, and only in a card of 1100px and more', () => {
		const wide = block( scss, '@container woodev-records-table (min-width: 1100px)' );

		expect( scss ).toContain( 'container: woodev-records-table / inline-size;' );
		expect( block( wide, '.woodev-records__col-sku' ) ).toMatch( /max-width: 24ch;\s*width: 24ch;/ );
		expect( wide ).not.toContain( 'offer_id' );
	} );

	test( 'a price and a stock are 12ch', () => {
		const numbers = block( scss, '.woodev-records__col-price,\n\t.woodev-records__col-stock {' );

		expect( numbers ).toMatch( /width: 12ch;/ );
	} );

	test( 'a price stays on one line, and wraps (at « / », PHP writes no-break spaces inside a price) only in a 784px card, and only on «Товары сайта» (#2274)', () => {
		expect( block( scss, '.woodev-records__col-order,' ) ).toMatch( /white-space: nowrap;/ );
		const start = scss.indexOf( '.woodev-records__col-order,' );

		expect( scss.slice( start, scss.indexOf( '{', start ) ) ).toContain( '.woodev-records__col-price' );

		const narrow = block( scss, '@container woodev-records-table (max-width: 850px)' );

		expect( block( narrow, '.woocommerce-table__table:has( .woodev-records__col-sku ) .woodev-records__col-price {' ) ).toMatch( /white-space: normal;/ );
		expect( narrow ).not.toMatch( /^\s*\.woodev-records__col-price \{/m );
	} );

	test( 'the name column has a 10ch floor and no width', () => {
		const name = block( scss, '.woodev-records__col-name {\n\t\tmin-width' );

		expect( name ).toMatch( /min-width: 10ch;/ );
		expect( name ).not.toMatch( /(^|[^-])width: / );
	} );
} );

describe( 'what makes a column rigid may wrap (#1945, #1930)', () => {
	test( 'a long status wraps; only a short counted state (`is-short`, 16 characters or fewer) keeps one line (#1945, #1930, WB #64)', () => {
		const badge = block( scss, '\t.woodev-records__badge {' );

		expect( badge ).toMatch( /white-space: normal;/ );
		expect( block( scss, '&.is-short {' ) ).toMatch( /white-space: nowrap;/ );
		expect( block( scss, '&.is-long {' ) ).toMatch( /white-space: normal;/ );
		// The delivery page's 2.5em badge stays 2.5em tall on one line.
		expect( badge ).toMatch( /min-height: 2\.5em;/ );
	} );

	test( 'a card of 850px or less: compacts padding, badges and icon buttons so shipments, orders and products fit 784px without clipping (#2256, #2266)', () => {
		const medium = block( scss, '@container woodev-records-table (max-width: 999px) {' );
		const narrow = block( scss, '@container woodev-records-table (max-width: 850px) {' );

		expect( medium ).toMatch( /col-shipping[\s\S]*min-width: 15ch;[\s\S]*padding-left: 6px;\s*padding-right: 6px;/ );
		expect( narrow ).toMatch( /padding-left: 3px;\s*padding-right: 3px;/ );
		expect( block( narrow, '.woodev-records__col-on_site ) .woodev-records__col-name {' ) ).toMatch( /min-width: 16ch;/ );
		const shipmentsName = block( narrow, '.woodev-records__col-shipping ) .woodev-records__col-name {' );
		expect( shipmentsName ).toMatch( /min-width: 16ch;/ );
		expect( shipmentsName ).toMatch( /overflow-wrap: break-word;/ );
		expect( block( narrow, '.woodev-records__col-shipping {' ) ).toMatch( /min-width: 0;\s*width: 9ch;/ );
		expect( block( narrow, '.woodev-records__col-status .woodev-records__badge.is-short,\n\t\t.woodev-records__col-missing .woodev-records__badge.is-short {' ) ).toMatch( /white-space: normal;/ );
		// Short counted state badges («Отправлен · 4», «Создан · 4») are NEVER unwrapped in col-state (WB #64).
		expect( narrow ).not.toMatch( /\.woodev-records__col-state\s+\.woodev-records__badge/ );
		expect( block( narrow, '.woodev-records__icon-button.components-button.has-icon {' ) ).toMatch( /width: 2\.05em;/ );
		// Container overrides must come AFTER the base icon-button rule so cascade order lets them win.
		expect( scss.indexOf( '@container woodev-records-table (max-width: 850px)' ) ).toBeGreaterThan(
			scss.indexOf( '\t.woodev-records__icon-button.components-button.has-icon {' )
		);
		// A wider card keeps the 20ch floor.
		expect( block( scss, '.woocommerce-table__table:has( .woodev-records__col-on_site ) .woodev-records__col-name {' ) ).toMatch( /min-width: 20ch;/ );
	} );

	test( 'account buttons sit on the left when the filter toolbar has no leading filters, and empty state CTA keeps vertical spacing (#2266)', () => {
		expect( scss ).toMatch( /\.woodev-records__toolbar > \.woodev-records__account-actions:not\( :first-child \) \{\s*margin-left: auto;/ );
		expect( scss ).toMatch( /\.woodev-records__toolbar > \.woodev-records__account-actions:not\( :first-child \) \+ \.woodev-records__data-status \{\s*margin-left: 0;/ );
		const emptyState = block( scss, '&__state.is-empty {' );
		expect( emptyState ).toMatch( /> p \+ \.components-button,\s*> p \+ \.woodev-records__account-actions \{\s*margin-top: 16px;/ );
	} );

	test( 'the date column is 10ch and not nowrap (the date and its time are the nowrap halves)', () => {
		const nowrap = block( scss, '.woodev-records__col-order,' );

		expect( nowrap ).toMatch( /white-space: nowrap/ );
		expect( scss.slice( 0, scss.indexOf( '.woodev-records__col-order {' ) ) ).not.toContain( 'woodev-records__col-date' );
		expect( block( scss, '.woodev-records__col-date {' ) ).toMatch( /width: 10ch;/ );
	} );

	test( 'the buyer breaks anywhere, like the delivery page\'s text columns', () => {
		expect( block( scss, '.woodev-records__col-customer {' ) ).toMatch( /overflow-wrap: anywhere;/ );
	} );

	test( 'a right-aligned sortable heading pads nothing around its button (WooCommerce pads 24px a side)', () => {
		const numeric = block( scss, '.woocommerce-table__header.is-sortable:not( .is-left-aligned ) .components-button {' );

		expect( numeric ).toMatch( /padding-left: 0;/ );
		expect( numeric ).toMatch( /padding-right: 0;/ );
	} );
} );

describe( 'the scroll bar of a table wider than its card (#1930)', () => {
	test( 'the always-drawn bar is the webkit one, and the standard properties are only for browsers without it', () => {
		const table = block( scss, '.woocommerce-table__table {\n\t\t// WooCommerce\'s edge fade' );
		const fallback = block( table, '@supports not selector( ::-webkit-scrollbar )' );

		expect( table ).toContain( '&::-webkit-scrollbar {' );
		expect( fallback ).toMatch( /scrollbar-color:/ );
		// Anywhere outside the fallback `scrollbar-color` turns the webkit bar off (macOS then shows the overlay one, hidden).
		expect( table.replace( fallback, '' ) ).not.toMatch( /scrollbar-(color|width)/ );
	} );
} );

describe( 'the mappings page', () => {
	test( 'keeps a 13ch floor for the name link («сопоставление» in one line)', () => {
		const mappings = fs.readFileSync(
			path.join( __dirname, '../../src/marketplace-admin/views/mappings/style.scss' ),
			'utf8'
		);
		const name = block( mappings, '.woodev-records .woodev-records__col-name {' );

		expect( name ).toMatch( /min-width: 13ch;/ );
	} );
} );

describe( 'the records table footer', () => {
	test( 'a table of one page hides the whole card footer: size control, arrows and count', () => {
		const hidden = block( scss, '&__no-footer .components-card__footer {' );

		expect( hidden ).toMatch( /display:\s*none/ );
	} );
} );

describe( 'the busy-row bar (#1937)', () => {
	test( 'sits above the pinned cells (sticky, z-index 2), or it would start after them', () => {
		const shared = fs.readFileSync( path.join( __dirname, '../../src/components/_row-busy.scss' ), 'utf8' );
		const pinned = Number( /\.woodev-records__col-name \{[^}]*?\}/.test( scss ) && /position: sticky;\s*z-index: (\d+)/.exec( scss )[ 1 ] );
		const bar = Number( /^\s*z-index: (\d+);/m.exec( shared )[ 1 ] );

		expect( bar ).toBeGreaterThan( pinned );
	} );
} );

describe( 'the busy-row veil (operator, 23.11.2026)', () => {
	const shared = fs.readFileSync( path.join( __dirname, '../../src/components/_row-busy.scss' ), 'utf8' );
	const veil = block( shared, '@mixin veil(' );

	test( 'covers the whole row except the bar\'s 2px, above the pinned cells, centred both ways', () => {
		expect( veil ).toMatch( /position:\s*absolute/ );
		expect( veil ).toMatch( /inset:\s*0 0 2px/ );
		expect( veil ).toMatch( /display:\s*flex/ );
		expect( veil ).toMatch( /align-items:\s*center/ );
		expect( veil ).toMatch( /justify-content:\s*center/ );
		expect( Number( /^\s*z-index:\s*(\d+);/m.exec( veil )[ 1 ] ) ).toBeGreaterThan( 2 );
	} );

	test( 'adds nothing to the table\'s layout and leaves the row\'s links clickable', () => {
		expect( veil ).toMatch( /pointer-events:\s*none/ );
		expect( veil ).not.toMatch( /min-width|width:/ );
	} );

	test( 'the records table uses the bottom bar and name-cell label without a veil over the columns (#2266 D8)', () => {
		const orders = fs.readFileSync( path.join( __dirname, '../../src/shipping-orders-page/style.scss' ), 'utf8' );

		expect( scss ).not.toMatch( /row-busy\.veil/ );
		expect( scss ).toContain( '&__row-busy-label' );
		expect( orders ).not.toMatch( /veil/ );
	} );

	test( 'a disabled primary button in a dialog footer renders muted instead of solid accent blue (#2266 D3)', () => {
		const dialogCss = fs.readFileSync(
			path.join( __dirname, '../../woodev/marketplace/assets/css/admin/woodev-dialog.css' ),
			'utf8'
		);
		const disabledRule = block( dialogCss, '.woodev-dialog__footer .components-button.is-primary:disabled:not(.is-busy)' );

		expect( disabledRule ).toMatch( /background:\s*#f6f7f7/ );
		expect( disabledRule ).toMatch( /color:\s*#50575e/ );
	} );

	test( 'a busy row\'s screen-reader-only sentences do not free the 1% actions column', () => {
		const selector = scss.slice( scss.indexOf( '.woocommerce-table__table:has(' ), scss.indexOf( '.woodev-records__col-actions {', scss.indexOf( '.woocommerce-table__table:has(' ) ) );

		expect( selector ).toMatch( /\.woodev-records__activity:not\( \.screen-reader-text \)/ );
		expect( block( scss, '.woodev-records__col-actions .woodev-records__reason' ) ).not.toMatch( /min-width/ );
	} );
} );

describe( 'the text of a busy or locked row in the actions column (#1937)', () => {
	const rule = block( scss, '.woodev-records__col-actions .woodev-records__reason' );

	test( 'wraps on a line of its own and adds nothing to the column minimum, so the table is never wider than without it', () => {
		expect( rule ).toMatch( /white-space:\s*normal/ );
		expect( rule ).toMatch( /overflow-wrap:\s*anywhere/ );
		expect( rule ).toMatch( /flex:\s*0 0 100%/ );
		expect( rule ).toMatch( /max-width:\s*12rem/ );
		// A floor would widen the column past the card (#1937: 813px idle, 940px busy in a 784px card).
		expect( rule ).not.toMatch( /min-width/ );
		// #2240: the rest of the line is the text's margin, so it never stands beside the buttons as if it were another column.
		expect( rule ).toMatch( /margin-right:\s*max\(\s*0px,\s*calc\(\s*100% - 12rem\s*\)\s*\)/ );
		expect( block( scss, '.woodev-records__failure' ) ).toMatch( /white-space:\s*nowrap[\s\S]*text-overflow:\s*ellipsis/ );
	} );

	test( 'only a table that shows such text frees the 1% actions column; a table without it keeps its layout', () => {
		expect( block( scss, '.woodev-records__col-actions {' ) ).toMatch( /width:\s*1%/ );

		const freed = block( scss, '.woocommerce-table__table:has(' );

		expect( freed ).toMatch( /width:\s*auto/ );
	} );

	test( 'the inline styles do not set a flex-basis of their own (it would beat the stylesheet)', () => {
		const inline = fs.readFileSync( path.join( __dirname, '../../src/admin-records/styles.ts' ), 'utf8' );
		const activity = fs.readFileSync( path.join( __dirname, '../../src/admin-records/activity/styles.ts' ), 'utf8' );

		expect( inline ).not.toMatch( /flexBasis/ );
		expect( activity ).not.toMatch( /flexBasis/ );
	} );
} );
