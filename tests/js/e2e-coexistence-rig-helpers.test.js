/**
 * The pure parts of the rig e2e helpers (`tests/e2e/coexistence/`), which CI never runs against a rig (#1823).
 */

const { checkoutHasBeenQuiet } = require( '../e2e/coexistence/checkout-quiet' );
const { withoutSelfMovingOptions } = require( '../e2e/coexistence/snapshot-noise' );

describe( 'rig snapshot', () => {
	it( 'drops the runtime counters that move by themselves', () => {
		const snapshot = {
			'option:woodev_wc_russian_post_gate_ctr_quota': '1',
			'option:woodev_wc_russian_post_gate_ctr_widget_quota': '1',
			'option:woodev_wc_russian_post_gate_tile_index': '1',
			'option:woodev_range_rate_calls_dadata_geocode_2026-11-16': '1',
			'option:woodev_ozon_delivery_catalogue_sync': '1',
			'option:woodev_ozon-seller_postings_polled': '1',
			'option:woodev_shipping_analytics_version': '1',
		};

		expect( withoutSelfMovingOptions( snapshot ) ).toEqual( {} );
	} );

	it( 'keeps the configuration', () => {
		const snapshot = {
			'option:woodev_range_rate_city_mode': 'yes',
			'option:woocommerce_russian_post_settings': 'a:0:{}',
			'option:woodev_location_field_mode_region': 'typeahead',
			'zone-method:47': '{}',
			'active-plugins': '[]',
		};

		expect( withoutSelfMovingOptions( snapshot ) ).toEqual( snapshot );
	} );
} );

describe( 'checkout quiet wait', () => {
	const options = { key: 'quietSince', quietMs: 800 };
	let now;

	const overlay = () => document.body.insertAdjacentHTML( 'beforeend', '<div class="blockOverlay"></div>' );

	beforeEach( () => {
		now = 1000;
		document.body.innerHTML = '';
		delete window.quietSince;
		jest.spyOn( window.performance, 'now' ).mockImplementation( () => now );
	} );

	afterEach( () => jest.restoreAllMocks() );

	it( 'passes only after the whole quiet beat', () => {
		expect( checkoutHasBeenQuiet( options ) ).toBe( false );
		now += 799;
		expect( checkoutHasBeenQuiet( options ) ).toBe( false );
		now += 1;
		expect( checkoutHasBeenQuiet( options ) ).toBe( true );
	} );

	it( 'starts over when an overlay appears after the first look', () => {
		checkoutHasBeenQuiet( options );
		overlay();
		now += 400;
		expect( checkoutHasBeenQuiet( options ) ).toBe( false );
		document.body.innerHTML = '';
		now += 5000;
		expect( checkoutHasBeenQuiet( options ) ).toBe( false );
		now += 800;
		expect( checkoutHasBeenQuiet( options ) ).toBe( true );
	} );
} );
