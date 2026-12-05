/**
 * The delivery step's pure state rules (#970, #710 D2 / D3 / O8): what the rates request is
 * built from, how a chosen tariff becomes the payload's `shipping_line`, how the editable price
 * relates to the carrier's own, and what a fresh answer does to a tariff that was already chosen.
 *
 * @see src/shipping-orders-page/order-wizard/delivery-state.ts
 */

import {
	applyRates,
	applyReprice,
	buildRatesRequest,
	buildRepriceRequest,
	chooseRate,
	chosenRateId,
	decodeEntities,
	findRate,
	isChosenRateGone,
	isCostOverridden,
	pickedPointId,
	pickupContext,
	ratesRequestKey,
	resetDeliveryCost,
	scalarMeta,
	setDeliveryCost,
	setPickupPoint,
} from '../../src/shipping-orders-page/order-wizard/delivery-state';
import { emptyWizardData, isDirty, newItem, prefillToData } from '../../src/shipping-orders-page/order-wizard/wizard-data';
import { buildPayload } from '../../src/shipping-orders-page/order-wizard/wizard-data';

const COURIER = { id: 'cdek_courier:3', method_id: 'cdek_courier', instance_id: 3, label: 'Курьер', cost: 250.5, delivery_time: '2-3 дня', description: '', is_pickup: false, meta: { tariff_code: 137, nested: { a: 1 }, flag: true } };
const PVZ = { id: 'cdek_pvz:5', method_id: 'cdek_pvz', instance_id: 5, label: 'ПВЗ', cost: 120, delivery_time: '', description: '', is_pickup: true, meta: {} };

const answer = ( ...rates ) => ( {
	destination: {},
	needs_shipping: true,
	weight: 3250,
	zone: { id: 1, name: 'Россия' },
	providers: [ { id: 'cdek', label: 'СДЭК', rates } ],
} );

/** Steps ①–③ done: one mug at 1000, delivering to Moscow. */
const filled = () => {
	const data = emptyWizardData( 'RU' );

	data.customer = { id: 5, create_account: false, label: 'Анна' };
	data.shipping = { ...data.shipping, country: 'RU', state: 'МОСКВА', city: 'Москва', postcode: '101000', address_1: 'ул Тверская 1', address_2: 'кв 5' };
	data.items = [ { ...newItem( { product_id: 12, name: 'Кружка', price: '1000' } ), quantity: '2' } ];

	return data;
};

describe( 'buildRatesRequest (D2)', () => {
	test( 'carries the lines at their EDITED price, the destination with WooCommerce codes, and the customer', () => {
		const data = filled();
		data.items[ 0 ].price = '900.50';

		expect( buildRatesRequest( data ) ).toEqual( {
			items: [ { product_id: 12, variation_id: 0, quantity: 2, price: 900.5 } ],
			// The calculator reads `address`, not `address_1` (`Admin_Rate_Calculator::normalize_destination()`).
			destination: { country: 'RU', state: 'МОСКВА', city: 'Москва', postcode: '101000', address: 'ул Тверская 1', address_2: 'кв 5' },
			customer_id: 5,
		} );
	} );

	test( 'carries the buyer phone of step ① as `destination.phone` (#1636)', () => {
		const data = filled();
		data.billing = { ...data.billing, phone: ' +7 (999) 123-45-67 ' };

		expect( buildRatesRequest( data ).destination ).toEqual( {
			country: 'RU',
			state: 'МОСКВА',
			city: 'Москва',
			postcode: '101000',
			address: 'ул Тверская 1',
			address_2: 'кв 5',
			phone: '+7 (999) 123-45-67',
		} );
	} );

	test( 'prefers the delivery phone, as the order payload does, and the repricing request keeps it', () => {
		const data = filled();
		data.billing = { ...data.billing, phone: '+79991234567' };
		data.shipping = { ...data.shipping, phone: '+79990000000' };

		expect( buildRatesRequest( data ).destination.phone ).toBe( '+79990000000' );
		expect( buildRepriceRequest( data ).destination.phone ).toBe( '+79990000000' );
	} );

	test( 'leaves the phone out when there is none, and the request is otherwise unchanged', () => {
		expect( buildRatesRequest( filled() ).destination ).not.toHaveProperty( 'phone' );
	} );

	test( 'hands over the settlement record the manager picked, whole, as `location`', () => {
		const record = { key: 'dadata:77', level: 'settlement', settlement: { name: 'Москва', type: 'г' } };
		const data = { ...filled(), settlementRecord: record };

		expect( buildRatesRequest( data ).location ).toBe( record );
	} );

	test( 'leaves `location` out when the city was typed by hand', () => {
		expect( buildRatesRequest( filled() ) ).not.toHaveProperty( 'location' );
	} );

	test( 'is null while it cannot ask: no country, or nothing in the order', () => {
		const noCountry = filled();
		noCountry.shipping.country = ' ';

		expect( buildRatesRequest( noCountry ) ).toBeNull();
		expect( buildRatesRequest( { ...filled(), items: [] } ) ).toBeNull();
	} );

	test( 'leaves a line with no usable price to the product\'s own, and drops a line that is not a product', () => {
		const data = filled();
		data.items = [
			{ ...data.items[ 0 ], price: '' },
			{ ...newItem( { product_id: 0, name: 'Пусто', price: '5' } ) },
		];

		expect( buildRatesRequest( data ).items ).toEqual( [ { product_id: 12, variation_id: 0, quantity: 2 } ] );
	} );

	test( 'the key changes only when the request does', () => {
		const a = ratesRequestKey( buildRatesRequest( filled() ) );
		const b = ratesRequestKey( buildRatesRequest( filled() ) );
		const moved = filled();
		moved.shipping.city = 'Тверь';

		expect( a ).toBe( b );
		expect( ratesRequestKey( buildRatesRequest( moved ) ) ).not.toBe( a );
		expect( ratesRequestKey( null ) ).toBe( '' );
	} );
} );

describe( 'scalarMeta', () => {
	test( 'keeps only what the payload accepts — scalars', () => {
		expect( scalarMeta( COURIER.meta ) ).toEqual( { tariff_code: 137, flag: true } );
		expect( scalarMeta( null ) ).toEqual( {} );
		expect( scalarMeta( 'x' ) ).toEqual( {} );
	} );
} );

describe( 'chooseRate (O8)', () => {
	test( 'writes the tariff as the payload wants it, at the carrier\'s own price', () => {
		const data = chooseRate( filled(), COURIER );

		expect( data.rest.shipping_line ).toEqual( {
			method_id: 'cdek_courier',
			instance_id: 3,
			rate_id: 'cdek_courier:3',
			label: 'Курьер',
			cost: '250.5',
			meta: { tariff_code: 137, flag: true },
		} );
		expect( data.rest.rate_cost ).toBe( '250.5' );
		expect( data.rest.rate_is_pickup ).toBe( false );
		expect( chosenRateId( data.rest ) ).toBe( 'cdek_courier:3' );
	} );

	test( 'a different tariff drops the point that belonged to the previous one', () => {
		let data = chooseRate( filled(), PVZ );
		data = setPickupPoint( data, { id: 'P-1' } );

		expect( pickedPointId( data.rest ) ).toBe( 'P-1' );
		expect( chooseRate( data, COURIER ).rest.pickup_point ).toBeNull();
	} );

	test( 'choosing the tariff that is already chosen changes nothing — a typed price survives a re-click', () => {
		const chosen = setDeliveryCost( chooseRate( filled(), COURIER ), '199' );

		expect( chooseRate( chosen, COURIER ) ).toBe( chosen );
	} );
} );

describe( 'the editable delivery price (O8)', () => {
	test( 'is «overridden» only while it differs from the carrier\'s own — compared as numbers', () => {
		const data = chooseRate( filled(), COURIER );

		expect( isCostOverridden( data.rest ) ).toBe( false );
		expect( isCostOverridden( setDeliveryCost( data, '250.50' ).rest ) ).toBe( false );
		expect( isCostOverridden( setDeliveryCost( data, '0' ).rest ) ).toBe( true );
		// An empty field is not a price the manager chose; the validator says so.
		expect( isCostOverridden( setDeliveryCost( data, '' ).rest ) ).toBe( false );
	} );

	test( 'the carrier\'s own price comes back with one action', () => {
		const typed = setDeliveryCost( chooseRate( filled(), COURIER ), '0' );

		expect( resetDeliveryCost( typed ).rest.shipping_line.cost ).toBe( '250.5' );
	} );

	test( 'setting a price with no tariff chosen is a no-op', () => {
		const data = filled();

		expect( setDeliveryCost( data, '10' ) ).toBe( data );
		expect( resetDeliveryCost( data ) ).toBe( data );
	} );

	test( 'the FINAL price is what the payload carries', () => {
		const data = setDeliveryCost( chooseRate( filled(), COURIER ), '0' );

		expect( buildPayload( data ).shipping_line.cost ).toBe( '0' );
	} );
} );

describe( 'applyRates — a fresh answer against a tariff already chosen', () => {
	test( 'nothing chosen: nothing to reconcile, the very same state comes back', () => {
		const data = filled();

		expect( applyRates( data, answer( COURIER ) ) ).toBe( data );
	} );

	test( 'the tariff is no longer offered: the line and its point are dropped, and the step can say why', () => {
		const chosen = setPickupPoint( chooseRate( filled(), PVZ ), { id: 'P-1' } );
		const fresh = answer( COURIER );

		expect( isChosenRateGone( chosen, fresh ) ).toBe( true );

		const data = applyRates( chosen, fresh );

		expect( data.rest.shipping_line ).toBeNull();
		expect( data.rest.pickup_point ).toBeNull();
		expect( data.rest.rate_cost ).toBe( '' );
		expect( data.rest.rate_is_pickup ).toBe( false );
	} );

	test( 'the tariff is still offered at the same price: the very same state comes back', () => {
		const chosen = chooseRate( filled(), COURIER );

		expect( isChosenRateGone( chosen, answer( COURIER ) ) ).toBe( false );
		expect( applyRates( chosen, answer( COURIER ) ) ).toBe( chosen );
	} );

	test( 'the carrier re-quoted: the price follows it — while the manager has not typed their own', () => {
		const chosen = chooseRate( filled(), COURIER );
		const data = applyRates( chosen, answer( { ...COURIER, cost: 300 } ) );

		expect( data.rest.shipping_line.cost ).toBe( '300' );
		expect( data.rest.rate_cost ).toBe( '300' );
	} );

	test( 'a price the manager typed is theirs: a re-quote never overwrites it, but the reference moves', () => {
		const typed = setDeliveryCost( chooseRate( filled(), COURIER ), '199' );
		const data = applyRates( typed, answer( { ...COURIER, cost: 300 } ) );

		expect( data.rest.shipping_line.cost ).toBe( '199' );
		expect( data.rest.rate_cost ).toBe( '300' );
		expect( isCostOverridden( data.rest ) ).toBe( true );
	} );

	test( 'an order loaded for edit keeps its saved price and gets the reference the first time the rates land', () => {
		const loaded = filled();
		loaded.rest = {
			...loaded.rest,
			shipping_line: { method_id: 'cdek_courier', instance_id: 3, rate_id: 'cdek_courier:3', label: 'Курьер', cost: '180', meta: {} },
			rate_cost: '',
		};

		const data = applyRates( loaded, answer( COURIER ) );

		expect( data.rest.shipping_line.cost ).toBe( '180' );
		expect( data.rest.rate_cost ).toBe( '250.5' );
		expect( isCostOverridden( data.rest ) ).toBe( true );
	} );

	test( 'the tariff\'s own label and meta follow the fresh answer', () => {
		const chosen = chooseRate( filled(), COURIER );
		const data = applyRates( chosen, answer( { ...COURIER, label: 'Курьер до двери', meta: { tariff_code: 138 } } ) );

		expect( data.rest.shipping_line.label ).toBe( 'Курьер до двери' );
		expect( data.rest.shipping_line.meta ).toEqual( { tariff_code: 138 } );
	} );

	test( 'a tariff that turned into a non-pickup one no longer carries a point', () => {
		const chosen = setPickupPoint( chooseRate( filled(), PVZ ), { id: 'P-1' } );
		const data = applyRates( chosen, answer( { ...PVZ, is_pickup: false } ) );

		expect( data.rest.pickup_point ).toBeNull();
		expect( data.rest.rate_is_pickup ).toBe( false );
	} );
} );

describe( 'buildRepriceRequest and applyReprice — the quote with the payment method (#1163)', () => {
	const chosenAt = ( cost, patch = {} ) => {
		const data = chooseRate( filled(), { ...COURIER, cost } );

		return { ...data, rest: { ...data.rest, ...patch } };
	};

	test( 'is the rates request plus the payment method; none chosen asks the plain quote', () => {
		const data = filled();

		expect( buildRepriceRequest( data ) ).toEqual( buildRatesRequest( data ) );
		expect( buildRepriceRequest( { ...data, rest: { ...data.rest, payment_method: 'cod' } } ) ).toEqual( { ...buildRatesRequest( data ), payment_method: 'cod' } );
		expect( buildRepriceRequest( { ...data, items: [], rest: { ...data.rest, payment_method: 'cod' } } ) ).toBeNull();
	} );

	test( 'a pickup tariff with a chosen point also sends its method and the point; a courier or no point sends neither', () => {
		const pvz = chooseRate( filled(), PVZ );
		const withPoint = setPickupPoint( { ...pvz, rest: { ...pvz.rest, payment_method: 'cod' } }, { id: 'market-second', name: 'ПВЗ', address: 'ул Тверская 1' } );

		expect( buildRepriceRequest( withPoint ) ).toEqual( { ...buildRatesRequest( withPoint ), payment_method: 'cod', method_id: 'cdek_pvz', pickup_point: 'market-second' } );
		// A different point is a different question.
		expect( ratesRequestKey( buildRepriceRequest( setPickupPoint( withPoint, { id: 'market-cod', name: 'ПВЗ', address: 'ул Тверская 1' } ) ) ) ).not.toBe( ratesRequestKey( buildRepriceRequest( withPoint ) ) );
		expect( buildRepriceRequest( { ...pvz, rest: { ...pvz.rest, payment_method: 'cod' } } ) ).toEqual( { ...buildRatesRequest( pvz ), payment_method: 'cod' } );

		const courier = chooseRate( filled(), COURIER );
		const courierWithStalePoint = { ...courier, rest: { ...courier.rest, payment_method: 'cod', pickup_point: { id: 'old' } } };

		expect( buildRepriceRequest( courierWithStalePoint ) ).toEqual( { ...buildRatesRequest( courier ), payment_method: 'cod' } );
	} );

	test( 'a moved carrier price follows the answer and is reported old → new', () => {
		const result = applyReprice( chosenAt( 350 ), answer( { ...COURIER, cost: 420 } ) );

		expect( result.outcome ).toBe( 'changed' );
		expect( [ result.from, result.to ] ).toEqual( [ 350, 420 ] );
		expect( result.data.rest.shipping_line.cost ).toBe( '420' );
		expect( result.data.rest.rate_cost ).toBe( '420' );
	} );

	test( 'the same price is `same` and keeps the very same state', () => {
		const data = chosenAt( 350 );
		const result = applyReprice( data, answer( { ...COURIER, cost: 350 } ) );

		expect( result.outcome ).toBe( 'same' );
		expect( result.data ).toBe( data );
	} );

	test( 'a price the manager typed stays theirs: nothing moved, nothing announced', () => {
		const typed = setDeliveryCost( chosenAt( 350 ), '300' );
		const result = applyReprice( typed, answer( { ...COURIER, cost: 420 } ) );

		expect( result.outcome ).toBe( 'same' );
		expect( result.data.rest.shipping_line.cost ).toBe( '300' );
	} );

	test( 'a typed price stays manual across successive quotes, even when one of them equals it (350 → typed 420 → COD 420 → online 350)', () => {
		const typed = setDeliveryCost( chosenAt( 350 ), '420' );
		const cod = applyReprice( typed, answer( { ...COURIER, cost: 420 } ) );

		expect( cod.outcome ).toBe( 'same' );
		expect( isCostOverridden( cod.data.rest ) ).toBe( true );

		const online = applyReprice( cod.data, answer( { ...COURIER, cost: 350 } ) );

		expect( online.outcome ).toBe( 'same' );
		expect( online.data.rest.shipping_line.cost ).toBe( '420' );
		expect( online.data.rest.rate_cost ).toBe( '350' );
		// The manager's own reset, and a different tariff, are what end the intent.
		expect( resetDeliveryCost( online.data ).rest.shipping_line.cost ).toBe( '350' );
		expect( isCostOverridden( resetDeliveryCost( online.data ).rest ) ).toBe( false );
		expect( isCostOverridden( chooseRate( online.data, { ...PVZ, cost: 420 } ).rest ) ).toBe( false );
	} );

	test( 'a typed price equal to the reference is not manual: the next quote moves it', () => {
		const typed = setDeliveryCost( chosenAt( 350 ), '350' );

		expect( applyReprice( typed, answer( { ...COURIER, cost: 420 } ) ).data.rest.shipping_line.cost ).toBe( '420' );
	} );

	test( 'a tariff the answer no longer offers is a failure that leaves the line alone', () => {
		const data = chosenAt( 350 );
		const result = applyReprice( data, answer( PVZ ) );

		expect( result.outcome ).toBe( 'failed' );
		expect( result.data ).toBe( data );
		expect( result.data.rest.shipping_line.cost ).toBe( '350' );
	} );
} );

describe( 'findRate', () => {
	test( 'finds a tariff across carriers, and reports its carrier', () => {
		const response = {
			...answer( COURIER ),
			providers: [ { id: 'cdek', label: 'СДЭК', rates: [ COURIER ] }, { id: 'yandex', label: 'Яндекс', rates: [ PVZ ] } ],
		};

		expect( findRate( response, 'cdek_pvz:5' ).group.id ).toBe( 'yandex' );
		expect( findRate( response, 'nope' ) ).toBeNull();
		expect( findRate( null, 'cdek_pvz:5' ) ).toBeNull();
		expect( findRate( response, '' ) ).toBeNull();
	} );
} );

describe( 'the pickup point and what the routes are told (D3)', () => {
	test( 'a chosen point keeps its id and, for display, its name and address', () => {
		const data = setPickupPoint( filled(), { id: 'P-1', name: 'ПВЗ 1', address: 'ул Тверская 1' } );

		expect( data.rest.pickup_point ).toEqual( { id: 'P-1', name: 'ПВЗ 1', address: 'ул Тверская 1' } );
		expect( pickedPointId( data.rest ) ).toBe( 'P-1' );
		expect( setPickupPoint( data, null ).rest.pickup_point ).toBeNull();
		expect( setPickupPoint( data, { id: '' } ).rest.pickup_point ).toBeNull();
	} );

	test( 'the routes get the weight in grams, the payment method once chosen, and the destination record', () => {
		const record = { key: 'dadata:77' };
		const data = { ...filled(), settlementRecord: record };
		data.rest = { ...data.rest, payment_method: 'cod' };

		expect( pickupContext( data, 3250 ) ).toEqual( { weight: 3250, payment_method: 'cod', location: record } );
	} );

	test( 'an unknown payment method and no record are left out — absent reads as absent server-side', () => {
		expect( pickupContext( filled(), 0 ) ).toEqual( { weight: 0 } );
	} );

	test( 'point fields arrive HTML-escaped and are decoded for React text', () => {
		expect( decodeEntities( 'ПВЗ &quot;Ромашка&quot; &amp; Ко' ) ).toBe( 'ПВЗ "Ромашка" & Ко' );
		expect( decodeEntities( 'plain' ) ).toBe( 'plain' );
		expect( decodeEntities( '' ) ).toBe( '' );
	} );
} );

describe( 'isDirty ignores what the wizard derives on its own', () => {
	test( 'opening ④ and letting it look the tariffs up is not «the manager typed something»', () => {
		const initial = filled();
		const looked = {
			...initial,
			settlementRecord: { key: 'dadata:77' },
			rest: { ...initial.rest, rate_cost: '250.5', rate_is_pickup: true, rates_pending: true },
		};

		expect( isDirty( initial, looked ) ).toBe( false );
	} );

	test( 'choosing a tariff is', () => {
		const initial = filled();

		expect( isDirty( initial, chooseRate( initial, COURIER ) ) ).toBe( true );
	} );
} );

describe( 'an order loaded for edit meets the rates (#972, O4)', () => {
	/** What `Order_Editor::build_prefill()` sends for a pickup order: the shipping item as WooCommerce saved it. */
	const prefill = ( patch = {} ) => ( {
		order: { id: 7, number: '7', status: 'processing', status_name: 'В обработке', is_paid: false, total: '1380.00', currency: 'RUB' },
		carrier: 'cdek',
		customer: { id: 5, create_account: false },
		billing: { first_name: 'Анна', last_name: 'Ким', email: 'anna@example.test', country: 'RU', city: 'Москва' },
		shipping: { country: 'RU', state: 'МОСКВА', city: 'Москва', address_1: 'ул Тверская 1' },
		items: [ { item_id: 11, product_id: 12, variation_id: 0, name: 'Кружка', quantity: 1, price: '1000.00' } ],
		shipping_line: {
			method_id: 'cdek_pvz',
			instance_id: 5,
			rate_id: 'cdek_pvz:5',
			label: 'ПВЗ (сохранено)',
			cost: '380',
			// WooCommerce adds its own «Items» meta to a shipping item; a fresh tariff does not carry it.
			meta: { Items: 'Кружка × 1', tariff_code: 136 },
		},
		pickup_point: { id: 'P-1', name: 'ПВЗ Центр', address: 'ул Арбат 3' },
		fields: {},
		carrier_fields: {},
		payment_method: 'cod',
		status: 'processing',
		requires_settlement_selection: true,
		...patch,
	} );

	test( 'the saved tariff, price and point are what the state opens with — the point marks it a pickup order before the rates answer', () => {
		const data = prefillToData( prefill() );

		expect( chosenRateId( data.rest ) ).toBe( 'cdek_pvz:5' );
		expect( data.rest.shipping_line.cost ).toBe( '380' );
		expect( pickedPointId( data.rest ) ).toBe( 'P-1' );
		expect( data.rest.rate_is_pickup ).toBe( true );
		expect( data.rest.rate_cost ).toBe( '' );
		expect( data.settlementSelectionRequired ).toBe( true );
	} );

	test( 'the first answer keeps the saved price and the saved point, and only fills in the reference', () => {
		const data = applyRates( prefillToData( prefill() ), answer( PVZ ) );

		expect( data.rest.shipping_line.cost ).toBe( '380' );
		expect( pickedPointId( data.rest ) ).toBe( 'P-1' );
		expect( data.rest.rate_cost ).toBe( '120' );
		expect( data.rest.rate_is_pickup ).toBe( true );
		expect( isCostOverridden( data.rest ) ).toBe( true );
	} );

	test( 'the tariff dropped out of the answer: the line and its point go, and the step says so (the manager picks again)', () => {
		const loaded = prefillToData( prefill() );
		const response = answer( COURIER );

		expect( isChosenRateGone( loaded, response ) ).toBe( true );

		const data = applyRates( loaded, response );

		expect( data.rest.shipping_line ).toBeNull();
		expect( data.rest.pickup_point ).toBeNull();
	} );

	test( 'the request the step asks is built from the prefilled order — at its saved price, to its saved address', () => {
		expect( buildRatesRequest( prefillToData( prefill() ) ) ).toEqual( {
			items: [ { product_id: 12, variation_id: 0, quantity: 1, price: 1000 } ],
			destination: { country: 'RU', state: 'МОСКВА', city: 'Москва', postcode: '', address: 'ул Тверская 1', address_2: '' },
			customer_id: 5,
		} );
	} );

	test( 'a saved order re-asks the tariffs with the order\'s own billing phone (#1636)', () => {
		const data = prefillToData( prefill( { billing: { first_name: 'Анна', email: 'anna@example.test', country: 'RU', city: 'Москва', phone: '+79991234567' } } ) );

		expect( buildRatesRequest( data ).destination.phone ).toBe( '+79991234567' );
	} );

	test( 'the edit request carries the newly picked settlement record', () => {
		const data = prefillToData( prefill() );
		const record = { key: 'dadata:77', level: 'settlement', settlement: { name: 'Москва', type: 'г' } };
		data.settlementRecord = record;

		expect( buildRatesRequest( data ).location ).toBe( record );
	} );

	test( 'the re-quote spells the same choice differently (label, meta) — that is not «the manager typed something»', () => {
		const loaded = prefillToData( prefill() );
		const requoted = applyRates( loaded, answer( { ...PVZ, meta: { tariff_code: 136 } } ) );

		expect( requoted.rest.shipping_line.label ).toBe( 'ПВЗ' );
		expect( requoted.rest.shipping_line.meta ).toEqual( { tariff_code: 136 } );
		expect( isDirty( loaded, requoted ) ).toBe( false );
	} );

	test( 'a price typed over, another tariff and another point ARE edits', () => {
		const loaded = prefillToData( prefill() );
		const requoted = applyRates( loaded, answer( PVZ, COURIER ) );

		expect( isDirty( loaded, setDeliveryCost( requoted, '400' ) ) ).toBe( true );
		expect( isDirty( loaded, chooseRate( requoted, COURIER ) ) ).toBe( true );
		expect( isDirty( loaded, setPickupPoint( requoted, { id: 'P-2' } ) ) ).toBe( true );
	} );
} );

describe( 'an order stored in another currency (#2209)', () => {
	const load = ( foreign ) =>
		prefillToData( {
			order: { id: 31, currency: 'USD', foreign },
			billing: {},
			shipping: { country: 'RU' },
			items: [ { item_id: 1, product_id: 12, variation_id: 0, name: 'Кружка', quantity: 1, price: '12.5' } ],
		} );

	test( 'names the order in the rates request, so the server can convert its prices', () => {
		expect( buildRatesRequest( load( { rate: 0.0125, symbol: '$' } ) ).order_id ).toBe( 31 );
		expect( buildRatesRequest( load( null ) ) ).not.toHaveProperty( 'order_id' );
	} );

	test( 'prices an added product in the order currency, and leaves it to the server without a rate', () => {
		const product = { product_id: 7, name: 'Чайник', price: '800' };

		expect( newItem( product, load( { rate: 0.0125, symbol: '$' } ).foreignOrder ).price ).toBe( '10' );
		expect( newItem( product, load( { rate: 0, symbol: '$' } ).foreignOrder ).price ).toBe( '' );
		expect( newItem( product ).price ).toBe( '800' );
	} );
} );
