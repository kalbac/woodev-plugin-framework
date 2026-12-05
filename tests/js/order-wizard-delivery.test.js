/**
 * Step ④ «Доставка» of the admin order wizard (#970, #710 D1 / D2 / D3, O8 / O10 / O12):
 * the tariffs from the rates route grouped by carrier, the editable delivery price, and the
 * pickup point chosen INSIDE the step — against a mocked `apiFetch` and a mocked picker session.
 *
 * The step is driven through a small harness that owns the wizard state the way the shell does,
 * so what is asserted is the state the step leaves behind (`shipping_line`, `pickup_point`) — the
 * very thing the payload is built from — and what the manager sees.
 *
 * @see src/shipping-orders-page/order-wizard/step-delivery.tsx
 */

import '@testing-library/jest-dom';
import { render, screen, fireEvent, waitFor, within, act } from '@testing-library/react';
import { createElement, useState } from '@wordpress/element';
import apiFetch from '@wordpress/api-fetch';
import StepDelivery from '../../src/shipping-orders-page/order-wizard/step-delivery';
import { validateDelivery } from '../../src/shipping-orders-page/order-wizard/validation';
import { emptyWizardData, newItem } from '../../src/shipping-orders-page/order-wizard/wizard-data';
import { createPickupSession } from '../../src/shipping-orders-page/order-wizard/pickup-session';

jest.mock( '@wordpress/api-fetch' );
jest.mock( '../../src/shipping-orders-page/order-wizard/pickup-session', () => ( {
	...jest.requireActual( '../../src/shipping-orders-page/order-wizard/pickup-session' ),
	createPickupSession: jest.fn(),
} ) );

const RATES_URL = 'https://example.test/wp-json/woodev/v1/shipping/orders/rates';

const COURIER = { id: 'cdek_courier:3', method_id: 'cdek_courier', instance_id: 3, label: 'Курьер', cost: 250.5, delivery_time: '2-3 дня', description: 'До двери', is_pickup: false, meta: { tariff_code: 137 } };
const PVZ = { id: 'cdek_pvz:5', method_id: 'cdek_pvz', instance_id: 5, label: 'Пункт выдачи СДЭК', cost: 120, delivery_time: '', description: '', is_pickup: true, meta: {} };

const response = ( providers, extra = {} ) => ( { destination: {}, needs_shipping: true, weight: 3250, zone: { id: 1, name: 'Россия' }, providers, ...extra } );
const CDEK = response( [ { id: 'cdek', label: 'СДЭК', rates: [ COURIER, PVZ ] }, { id: 'yandex', label: 'Яндекс Доставка', rates: [] } ] );

const PICKER_CONFIG = { provider: 'yandex', strategy: 'bulk', restRoot: 'https://example.test/wp-json/woodev/v1/shipping/orders/pickup/cdek/points', i18n: {}, mapConfig: {} };

/** Steps ①–③ done. */
const filled = () => {
	const data = emptyWizardData( 'RU' );

	data.customer = { id: 5, create_account: false, label: 'Анна' };
	data.shipping = { ...data.shipping, country: 'RU', state: 'МОСКВА', city: 'Москва', address_1: 'ул Тверская 1' };
	data.items = [ { ...newItem( { product_id: 12, name: 'Кружка', price: '1000' } ), quantity: '2' } ];

	return data;
};

let probe;

function Harness( { initial, errors = {}, mode = 'create' } ) {
	const [ data, setData ] = useState( initial );
	const [ open, setOpen ] = useState( true );

	probe.data = data;

	// The shell outlives the step: leaving ④ unmounts the step and nothing else.
	return createElement(
		'div',
		{ 'data-testid': 'shell' },
		createElement( 'button', { type: 'button', onClick: () => setOpen( false ) }, 'leave' ),
		open && createElement( StepDelivery, { data, setData: ( update ) => setData( update ), errors, mode, order: null, submit: jest.fn(), busy: false } )
	);
}

const mount = ( initial = filled(), errors = {}, mode = 'create' ) => render( createElement( Harness, { initial, errors, mode } ) );

/**
 * Queries scoped to the step itself: a `Notice` also speaks its text into a live region that
 * sits outside it, so a document-wide text query finds the same sentence twice.
 */
const step = () => within( document.querySelector( '.woodev-order-wizard__step' ) );

/** What the picker does on its own, outside React's event handlers. */
const pick = ( point ) => act( () => createPickupSession.mock.calls[ 0 ][ 0 ].onSelect( point ) );

/** A sentence of the step, waited for inside it (see {@link step}). */
const ready_or = ( text ) => waitFor( () => expect( step().getByText( text ) ).toBeInTheDocument() );

/** The tariffs are in: the courier row exists. */
const ready = () => screen.findByRole( 'radio', { name: /Курьер/ } );

const rateBodies = () => apiFetch.mock.calls.map( ( call ) => call[ 0 ] ).filter( ( request ) => request.url === RATES_URL );

beforeEach( () => {
	probe = { data: null };
	apiFetch.mockReset();
	apiFetch.mockResolvedValue( CDEK );
	createPickupSession.mockReset();
	createPickupSession.mockReturnValue( { setSelectedId: jest.fn(), destroy: jest.fn() } );

	window.woodevShippingOrders = {
		restRoot: 'https://example.test/wp-json/woodev/v1/shipping/orders',
		nonce: 'nonce-1',
		providers: [],
		wizard: { currency: { code: 'RUB', symbol: '₽' }, pickup: { cdek: PICKER_CONFIG } },
	};

	// The three storefront scripts the picker is assembled from; the session itself is mocked above.
	window.WoodevPickupDataSource = () => ( {} );
	window.WoodevPickupPanels = function () {};
	window.WoodevPickupGeo = { groupByPosition: () => [] };
	window.WoodevPickupMapProviders = { yandex: function () {} };
} );

afterEach( () => {
	delete window.woodevShippingOrders;
	delete window.WoodevPickupDataSource;
	delete window.WoodevPickupPanels;
	delete window.WoodevPickupGeo;
	delete window.WoodevPickupMapProviders;
} );

describe( 'the tariffs (D2, O12)', () => {
	test( 'asks the rates route on arrival with the package steps ①–③ built — the edited prices, the destination, the customer', async () => {
		mount();

		expect( screen.getByText( 'Считаем тарифы…' ) ).toBeInTheDocument();
		await ready();

		expect( rateBodies() ).toHaveLength( 1 );

		const [ request ] = rateBodies();

		expect( request.method ).toBe( 'POST' );
		expect( request.headers ).toEqual( { 'X-WP-Nonce': 'nonce-1' } );
		expect( request.data ).toEqual( {
			items: [ { product_id: 12, variation_id: 0, quantity: 2, price: 1000 } ],
			destination: { country: 'RU', state: 'МОСКВА', city: 'Москва', postcode: '', address: 'ул Тверская 1', address_2: '' },
			customer_id: 5,
		} );
	} );

	test( 'lists the tariffs grouped by carrier, with time, hint and price — and says so for a carrier with none', async () => {
		mount();
		await ready();

		expect( screen.getByText( 'СДЭК', { selector: 'legend' } ) ).toBeInTheDocument();
		expect( screen.getByText( 'Яндекс Доставка', { selector: 'legend' } ) ).toBeInTheDocument();
		expect( screen.getByText( '2-3 дня · До двери' ) ).toBeInTheDocument();
		expect( screen.getByText( '250,50 ₽' ) ).toBeInTheDocument();
		expect( screen.getByText( 'Для этого адреса и товаров тарифов нет.' ) ).toBeInTheDocument();
		// A pickup tariff is recognisable before it is chosen.
		expect( screen.getByRole( 'radio', { name: /Пункт выдачи СДЭК/ } ).closest( 'label' ) ).toHaveTextContent( 'Пункт выдачи' );
	} );

	test( 'shows why a carrier offers nothing, under its «no tariffs» line', async () => {
		const reason = 'Скрыт: «Доставка в пункт выдачи» — не указан телефон покупателя';
		apiFetch.mockResolvedValue( response( [ { id: 'cdek', label: 'СДЭК', rates: [], hidden_reasons: [ reason ] } ] ) );
		mount();

		expect( await screen.findByText( reason ) ).toBeInTheDocument();
		expect( screen.getByText( 'Для этого адреса и товаров тарифов нет.' ) ).toBeInTheDocument();
	} );

	test( 'nothing is chosen for the manager: no radio checked, no price yet, no pickup section', async () => {
		mount();
		await ready();

		expect( screen.getAllByRole( 'radio' ).some( ( radio ) => radio.checked ) ).toBe( false );
		expect( screen.queryByLabelText( 'Стоимость доставки' ) ).toBeNull();
		expect( screen.queryByText( 'Пункт выдачи', { selector: 'h4' } ) ).toBeNull();
		expect( probe.data.rest.shipping_line ).toBeNull();
	} );

	test( 'says so when no carrier offers anything for this package', async () => {
		apiFetch.mockResolvedValue( response( [ { id: 'cdek', label: 'СДЭК', rates: [] } ] ) );
		mount();

		await ready_or( 'Перевозчики не предложили тарифов. Проверьте адрес и товары на предыдущих шагах.' );
	} );

	test( 'says so when nothing in the order needs shipping', async () => {
		apiFetch.mockResolvedValue( response( [ { id: 'cdek', label: 'СДЭК', rates: [] } ], { needs_shipping: false } ) );
		mount();

		await ready_or( 'В заказе нет товаров, которым нужна доставка.' );
		expect( screen.queryByRole( 'radio' ) ).toBeNull();
	} );

	test( 'asks nothing while the package cannot be built, and tells the manager what is missing', () => {
		const data = filled();
		data.items = [];
		mount( data );

		expect( apiFetch ).not.toHaveBeenCalled();
		expect( step().getByText( 'Чтобы посчитать доставку, укажите на предыдущих шагах страну и товары.' ) ).toBeInTheDocument();
	} );

	test( 'a failed request shows the reason and «Повторить» asks again', async () => {
		apiFetch.mockRejectedValueOnce( { code: 'x', message: 'Товар №12 не найден.', data: { status: 422 } } );
		mount();

		expect( await waitFor( () => step().getByText( /Товар №12 не найден\./ ) ) ).toBeInTheDocument();

		fireEvent.click( screen.getByRole( 'button', { name: 'Повторить' } ) );

		await ready();
		expect( rateBodies() ).toHaveLength( 2 );
		expect( step().queryByText( /Товар №12 не найден\./ ) ).toBeNull();
	} );
} );

describe( 'choosing a tariff and its price (O8)', () => {
	test( 'choosing writes the payload\'s shipping_line at the carrier\'s own price, and shows the price field', async () => {
		mount();
		fireEvent.click( await ready() );

		expect( probe.data.rest.shipping_line ).toEqual( {
			method_id: 'cdek_courier',
			instance_id: 3,
			rate_id: 'cdek_courier:3',
			label: 'Курьер',
			cost: '250.5',
			meta: { tariff_code: 137 },
		} );
		expect( screen.getByLabelText( 'Стоимость доставки' ) ).toHaveValue( 250.5 );
		expect( screen.getByText( /Тариф перевозчика: 250,50 ₽\./ ) ).toBeInTheDocument();
		expect( screen.queryByText( 'Цена изменена.' ) ).toBeNull();
	} );

	test( 'the price is editable: the FINAL number is kept, and the carrier\'s own stays visible with a way back', async () => {
		mount();
		fireEvent.click( await ready() );

		fireEvent.change( screen.getByLabelText( 'Стоимость доставки' ), { target: { value: '0' } } );

		expect( probe.data.rest.shipping_line.cost ).toBe( '0' );
		expect( screen.getByText( 'Цена изменена.' ) ).toBeInTheDocument();
		expect( screen.getByText( /Тариф перевозчика: 250,50 ₽\./ ) ).toBeInTheDocument();

		fireEvent.click( screen.getByRole( 'button', { name: 'Вернуть цену тарифа' } ) );

		expect( probe.data.rest.shipping_line.cost ).toBe( '250.5' );
		expect( screen.getByLabelText( 'Стоимость доставки' ) ).toHaveValue( 250.5 );
		expect( screen.queryByText( 'Цена изменена.' ) ).toBeNull();
	} );

	test( 'a re-click on the chosen tariff keeps the price the manager typed', async () => {
		mount();
		const courier = await ready();

		fireEvent.click( courier );
		fireEvent.change( screen.getByLabelText( 'Стоимость доставки' ), { target: { value: '99' } } );
		fireEvent.click( courier );

		expect( probe.data.rest.shipping_line.cost ).toBe( '99' );
	} );

	test( 'a bad price is reported on the price field, in the server\'s words', async () => {
		mount( filled(), { 'shipping_line.cost': [ 'Стоимость доставки должна быть числом не меньше нуля.' ] } );
		fireEvent.click( await ready() );

		expect( screen.getByText( 'Стоимость доставки должна быть числом не меньше нуля.' ).closest( '.woodev-order-wizard__field' ) ).toContainElement( screen.getByLabelText( 'Стоимость доставки' ) );
	} );

	test( 'a tariff that is no longer offered is dropped with a notice — it never rides into the order silently', async () => {
		const stale = filled();
		stale.rest = {
			...stale.rest,
			shipping_line: { method_id: 'cdek_old', instance_id: 9, rate_id: 'cdek_old:9', label: 'Старый', cost: '80', meta: {} },
			rate_cost: '80',
		};
		mount( stale );

		await ready_or( 'Выбранный тариф больше не подходит для этого адреса и товаров — выберите другой.' );
		expect( probe.data.rest.shipping_line ).toBeNull();
		expect( screen.queryByLabelText( 'Стоимость доставки' ) ).toBeNull();
	} );

	test( 'an order loaded for edit shows its own tariff chosen, at its own saved price', async () => {
		const loaded = filled();
		loaded.rest = {
			...loaded.rest,
			shipping_line: { method_id: 'cdek_courier', instance_id: 3, rate_id: 'cdek_courier:3', label: 'Курьер', cost: '180', meta: {} },
		};
		mount( loaded );
		const courier = await ready();

		await waitFor( () => expect( courier ).toBeChecked() );
		expect( screen.getByLabelText( 'Стоимость доставки' ) ).toHaveValue( 180 );
		expect( screen.getByText( 'Цена изменена.' ) ).toBeInTheDocument();
		expect( screen.getByText( /Тариф перевозчика: 250,50 ₽\./ ) ).toBeInTheDocument();
	} );
} );

describe( 'while the tariffs are being asked (a stale choice must not pass)', () => {
	test( 'the step marks itself pending until the answer lands, and «Далее» is refused meanwhile', async () => {
		let answer;
		apiFetch.mockReturnValue( new Promise( ( resolve ) => ( answer = resolve ) ) );
		const stale = filled();
		stale.rest = { ...stale.rest, shipping_line: { method_id: 'cdek_courier', instance_id: 3, rate_id: 'cdek_courier:3', label: 'Курьер', cost: '250.5', meta: {} }, rate_cost: '250.5' };
		mount( stale );

		await waitFor( () => expect( probe.data.rest.rates_pending ).toBe( true ) );
		expect( validateDelivery( probe.data ) ).toEqual( { shipping_line: [ 'Дождитесь расчёта тарифов.' ] } );

		answer( CDEK );
		await ready();

		await waitFor( () => expect( probe.data.rest.rates_pending ).toBe( false ) );
		expect( validateDelivery( probe.data ) ).toEqual( {} );
	} );

	test( 'a failed request stops waiting: the manager decides with the line they have, or retries', async () => {
		apiFetch.mockRejectedValue( new Error( 'Failed to fetch' ) );
		const stale = filled();
		stale.rest = { ...stale.rest, shipping_line: { method_id: 'cdek_courier', instance_id: 3, rate_id: 'cdek_courier:3', label: 'Курьер', cost: '250.5', meta: {} }, rate_cost: '250.5' };
		mount( stale );

		await screen.findByRole( 'button', { name: 'Повторить' } );

		expect( probe.data.rest.rates_pending ).toBe( false );
	} );

	test( 'leaving the step mid-flight clears the marker, so it cannot stay stuck', async () => {
		apiFetch.mockReturnValue( new Promise( () => {} ) );
		mount();

		await waitFor( () => expect( probe.data.rest.rates_pending ).toBe( true ) );
		fireEvent.click( screen.getByRole( 'button', { name: 'leave' } ) );

		expect( probe.data.rest.rates_pending ).toBe( false );
	} );
} );

describe( 'the pickup point inside the step (D3, O10)', () => {
	const choosePvz = async () => fireEvent.click( await screen.findByRole( 'radio', { name: /Пункт выдачи СДЭК/ } ) );

	test( 'a courier tariff has no pickup section and starts no picker', async () => {
		mount();
		fireEvent.click( await ready() );

		expect( screen.queryByText( 'Пункт выдачи', { selector: 'h4' } ) ).toBeNull();
		expect( createPickupSession ).not.toHaveBeenCalled();
	} );

	test( 'a pickup tariff starts the picker in this step with the explicit context: weight, destination record, payment', async () => {
		const record = { key: 'dadata:77', level: 'settlement' };
		const data = { ...filled(), settlementRecord: record };
		data.rest = { ...data.rest, payment_method: 'cod' };
		mount( data );
		await choosePvz();

		expect( screen.getByText( 'Пункт выдачи', { selector: 'h4' } ) ).toBeInTheDocument();
		expect( screen.getByText( 'Пункт ещё не выбран — выберите его в списке или на карте.' ) ).toBeInTheDocument();

		await waitFor( () => expect( createPickupSession ).toHaveBeenCalledTimes( 1 ) );

		const options = createPickupSession.mock.calls[ 0 ][ 0 ];

		expect( options.config ).toBe( PICKER_CONFIG );
		expect( options.host ).toBeInstanceOf( HTMLElement );
		expect( options.nonce ).toBe( 'nonce-1' );
		expect( options.locality ).toBe( 'Москва' );
		expect( options.localityKey ).toBe( 'dadata:77' );
		// Read on every request by the data source; the WEIGHT comes from the rates answer, in grams.
		expect( options.context() ).toEqual( { weight: 3250, method_id: 'cdek_pvz', instance_id: 5, payment_method: 'cod', location: record } );
		expect( screen.getByText( 'Пункт выдачи', { selector: 'h4' } ).parentElement.querySelector( '.woodev-order-wizard__pickup-map' ) ).not.toBeNull();
	} );

	test( 'a point chosen in the picker becomes the order\'s pickup point and is shown decoded', async () => {
		mount();
		await choosePvz();
		await waitFor( () => expect( createPickupSession ).toHaveBeenCalled() );

		await pick( { id: 'P-1', name: 'ПВЗ &quot;Ромашка&quot;', address: 'ул Тверская 1' } );

		await waitFor( () => expect( probe.data.rest.pickup_point ).toEqual( { id: 'P-1', name: 'ПВЗ &quot;Ромашка&quot;', address: 'ул Тверская 1' } ) );
		expect( screen.getByText( 'ПВЗ "Ромашка" — ул Тверская 1' ) ).toBeInTheDocument();
		expect( screen.queryByText( 'Пункт ещё не выбран — выберите его в списке или на карте.' ) ).toBeNull();
		// The picker is NOT rebuilt by choosing a point in it.
		expect( createPickupSession ).toHaveBeenCalledTimes( 1 );
	} );

	test( 'an enabled store setting replaces the delivery address from the selected point, as checkout does', async () => {
		window.woodevShippingOrders.wizard.pickup.cdek = { ...PICKER_CONFIG, replaceAddress: { enabled: true, billingOnly: false } };
		mount();
		await choosePvz();
		await waitFor( () => expect( createPickupSession ).toHaveBeenCalled() );

		await pick( { id: 'P-1', address: 'ул. Пушкина, 1', locality: 'Жуковский', postal_code: '140180' } );

		await waitFor( () => expect( probe.data.shipping ).toMatchObject( {
			address_1: 'ул. Пушкина, 1',
			city: 'Жуковский',
			postcode: '140180',
		} ) );
	} );

	test( 'the delivery address line takes the point short address, not the full one with postcode, region and city (#1360)', async () => {
		window.woodevShippingOrders.wizard.pickup.cdek = { ...PICKER_CONFIG, replaceAddress: { enabled: true, billingOnly: false } };
		mount();
		await choosePvz();
		await waitFor( () => expect( createPickupSession ).toHaveBeenCalled() );

		await pick( {
			id: 'P-1',
			address: '140180, Московская обл., Жуковский, ул. Пушкина, 1',
			short_address: 'ул. Пушкина, 1',
			locality: 'Жуковский',
			postal_code: '140180',
		} );

		await waitFor( () => expect( probe.data.shipping ).toMatchObject( {
			address_1: 'ул. Пушкина, 1',
			city: 'Жуковский',
			postcode: '140180',
		} ) );
	} );

	test( 'the delivery address line falls back to the full address when the point has no usable short one (#1360)', async () => {
		window.woodevShippingOrders.wizard.pickup.cdek = { ...PICKER_CONFIG, replaceAddress: { enabled: true, billingOnly: false } };
		mount();
		await choosePvz();
		await waitFor( () => expect( createPickupSession ).toHaveBeenCalled() );

		await pick( { id: 'P-1', address: 'ул. Пушкина, 1', short_address: '  ', locality: 'Жуковский', postal_code: '140180' } );

		await waitFor( () => expect( probe.data.shipping ).toMatchObject( { address_1: 'ул. Пушкина, 1' } ) );
	} );

	test( 'decodes the selected point address, locality and postcode before the order carries them', async () => {
		window.woodevShippingOrders.wizard.pickup.cdek = { ...PICKER_CONFIG, replaceAddress: { enabled: true, billingOnly: false } };
		const data = filled();
		data.settlementKey = 'dadata:77';
		data.settlementRecord = { key: 'dadata:77', level: 'settlement' };
		mount( data );
		await choosePvz();
		await waitFor( () => expect( createPickupSession ).toHaveBeenCalled() );

		await pick( { id: 'P-1', address: 'ул. Ленина, 5 &quot;А&quot;', locality: 'Мира &amp; Ко', postal_code: '140&amp;180' } );

		await waitFor( () => expect( probe.data.shipping ).toMatchObject( {
			address_1: 'ул. Ленина, 5 "А"',
			city: 'Мира & Ко',
			postcode: '140&180',
		} ) );
		// The confirmed record survives the pick, as on the checkout (#339): the point may stand in a
		// neighbouring settlement, and the record still addresses the picker and step ⑤'s point check.
		expect( probe.data.settlementKey ).toBe( 'dadata:77' );
		expect( probe.data.settlementRecord ).toEqual( { key: 'dadata:77', level: 'settlement' } );
	} );

	test( 'clears an absent address or postcode but keeps the settled city when the point has no locality', async () => {
		window.woodevShippingOrders.wizard.pickup.cdek = { ...PICKER_CONFIG, replaceAddress: { enabled: true, billingOnly: false } };
		const data = filled();
		data.shipping = { ...data.shipping, address_1: 'ул Тверская 1', postcode: '125009' };
		data.settlementKey = 'dadata:77';
		data.settlementRecord = { key: 'dadata:77', level: 'settlement' };
		mount( data );
		await choosePvz();
		await waitFor( () => expect( createPickupSession ).toHaveBeenCalled() );

		await pick( { id: 'P-1' } );

		await waitFor( () => expect( probe.data.shipping ).toMatchObject( { address_1: '', city: 'Москва', postcode: '' } ) );
		expect( probe.data.settlementKey ).toBe( 'dadata:77' );
		expect( probe.data.settlementRecord ).toEqual( { key: 'dadata:77', level: 'settlement' } );
	} );

	test( 'a disabled replacement setting leaves the delivery address untouched', async () => {
		const data = filled();
		data.shipping = { ...data.shipping, address_1: 'ул Тверская 1', city: 'Москва', postcode: '125009' };
		mount( data );
		await choosePvz();
		await waitFor( () => expect( createPickupSession ).toHaveBeenCalled() );

		await pick( { id: 'P-1', address: 'ул. Пушкина, 1', locality: 'Жуковский', postal_code: '140180' } );

		expect( probe.data.shipping ).toMatchObject( { address_1: 'ул Тверская 1', city: 'Москва', postcode: '125009' } );
	} );

	test( 'an edit may replace its saved delivery address from a newly selected point', async () => {
		window.woodevShippingOrders.wizard.pickup.cdek = { ...PICKER_CONFIG, replaceAddress: { enabled: true, billingOnly: false } };
		const loaded = filled();
		loaded.rest = {
			...loaded.rest,
			shipping_line: { method_id: 'cdek_pvz', instance_id: 5, rate_id: 'cdek_pvz:5', label: 'Пункт выдачи СДЭК', cost: '120', meta: {} },
			pickup_point: { id: 'P-old', name: 'Старый пункт', address: 'ул Тверская 1' },
			rate_is_pickup: true,
			rate_cost: '',
		};
		mount( loaded, {}, 'edit' );
		await waitFor( () => expect( createPickupSession ).toHaveBeenCalled() );

		await pick( { id: 'P-1', address: 'ул. Пушкина, 1', locality: 'Жуковский', postal_code: '140180' } );

		await waitFor( () => expect( probe.data ).toMatchObject( {
			shipping: { address_1: 'ул. Пушкина, 1', city: 'Жуковский', postcode: '140180' },
			rest: { pickup_point: { id: 'P-1' }, shipping_line: { rate_id: 'cdek_pvz:5' } },
		} ) );
	} );

	test( 'a point changing city retains its tariff and selection instead of re-quoting itself away', async () => {
		window.woodevShippingOrders.wizard.pickup.cdek = { ...PICKER_CONFIG, replaceAddress: { enabled: true, billingOnly: false } };
		apiFetch.mockResolvedValueOnce( CDEK ).mockResolvedValueOnce( response( [ { id: 'cdek', label: 'СДЭК', rates: [ COURIER ] } ] ) );
		const data = filled();
		data.settlementKey = 'dadata:77';
		data.settlementRecord = { key: 'dadata:77', level: 'settlement' };
		mount( data );
		await choosePvz();
		await waitFor( () => expect( createPickupSession ).toHaveBeenCalledTimes( 1 ) );

		await pick( { id: 'P-1', address: 'Ленина, 2', locality: 'Жуковский', postal_code: '140181' } );

		await waitFor( () => expect( probe.data.shipping.city ).toBe( 'Жуковский' ) );
		expect( rateBodies() ).toHaveLength( 1 );
		expect( probe.data.rest.shipping_line ).toMatchObject( { rate_id: 'cdek_pvz:5' } );
		expect( probe.data.rest.pickup_point ).toMatchObject( { id: 'P-1' } );
		// The city really changes the map input, so the session is rebuilt onto the retained point.
		await waitFor( () => expect( createPickupSession ).toHaveBeenCalledTimes( 2 ) );
		expect( createPickupSession.mock.calls[ 1 ][ 0 ] ).toMatchObject( { locality: 'Жуковский', localityKey: 'dadata:77', selectedId: 'P-1' } );
	} );

	test( 'a new point replaces the prior point address, while switching back to courier keeps it', async () => {
		window.woodevShippingOrders.wizard.pickup.cdek = { ...PICKER_CONFIG, replaceAddress: { enabled: true, billingOnly: false } };
		mount();
		await choosePvz();
		await waitFor( () => expect( createPickupSession ).toHaveBeenCalled() );

		await pick( { id: 'P-1', address: 'Арбат, 1', locality: 'Москва', postal_code: '119019' } );
		await pick( { id: 'P-2', address: 'Ленина, 2', locality: 'Жуковский', postal_code: '140181' } );

		await waitFor( () => expect( probe.data.shipping ).toMatchObject( {
			address_1: 'Ленина, 2',
			city: 'Жуковский',
			postcode: '140181',
		} ) );

		fireEvent.click( screen.getByRole( 'radio', { name: /Курьер/ } ) );

		expect( probe.data.rest.pickup_point ).toBeNull();
		expect( probe.data.shipping ).toMatchObject( {
			address_1: 'Ленина, 2',
			city: 'Жуковский',
			postcode: '140181',
		} );
	} );

	test( 'falls back to a short address when the point has no full one', async () => {
		mount();
		await choosePvz();
		await waitFor( () => expect( createPickupSession ).toHaveBeenCalled() );

		await pick( { id: 'P-2', name: 'Постамат', short_address: 'Арбат 2' } );

		expect( await screen.findByText( 'Постамат — Арбат 2' ) ).toBeInTheDocument();
	} );

	test( 'switching to a courier tariff drops the point and takes the picker down', async () => {
		mount();
		await choosePvz();
		await waitFor( () => expect( createPickupSession ).toHaveBeenCalled() );
		const session = createPickupSession.mock.results[ 0 ].value;

		await pick( { id: 'P-1', name: 'ПВЗ 1' } );
		await waitFor( () => expect( probe.data.rest.pickup_point ).not.toBeNull() );

		fireEvent.click( screen.getByRole( 'radio', { name: /Курьер/ } ) );

		expect( probe.data.rest.pickup_point ).toBeNull();
		expect( screen.queryByText( 'Пункт выдачи', { selector: 'h4' } ) ).toBeNull();
		expect( session.destroy ).toHaveBeenCalled();
	} );

	test( 'a pickup tariff without a point is refused by «Далее», in the validator\'s words, on the point', async () => {
		mount();
		await choosePvz();
		await waitFor( () => expect( probe.data.rest.rates_pending ).toBe( false ) );

		expect( validateDelivery( probe.data ) ).toEqual( { 'pickup_point.id': [ 'Для этого тарифа выберите пункт выдачи.' ] } );

		await pick( { id: 'P-1' } );
		await waitFor( () => expect( probe.data.rest.pickup_point ).not.toBeNull() );

		expect( validateDelivery( probe.data ) ).toEqual( {} );
	} );

	test( 'the point\'s problems (unknown point, refused on save) show under the picker', async () => {
		mount( filled(), { 'pickup_point.id': [ 'Для этого тарифа выберите пункт выдачи.' ] } );
		await choosePvz();

		expect( await screen.findByText( 'Для этого тарифа выберите пункт выдачи.' ) ).toBeInTheDocument();
	} );

	test( 'no picker for this carrier: the point code is typed, and that is what the order carries', async () => {
		window.woodevShippingOrders.wizard.pickup = {};
		mount();
		await choosePvz();

		expect( screen.getByText( 'Карта пунктов выдачи для этого перевозчика недоступна — укажите код пункта вручную.' ) ).toBeInTheDocument();
		expect( createPickupSession ).not.toHaveBeenCalled();

		fireEvent.change( screen.getByLabelText( 'Код пункта выдачи' ), { target: { value: ' MSK-17 ' } } );

		expect( probe.data.rest.pickup_point ).toEqual( { id: 'MSK-17' } );
	} );

	test( 'a script that did not load falls back the same way instead of mounting an empty box', async () => {
		delete window.WoodevPickupPanels;
		mount();
		await choosePvz();

		expect( screen.getByLabelText( 'Код пункта выдачи' ) ).toBeInTheDocument();
		expect( createPickupSession ).not.toHaveBeenCalled();
	} );

	test( 'an order loaded for edit shows its saved point before the picker has said anything', async () => {
		const loaded = filled();
		loaded.rest = {
			...loaded.rest,
			shipping_line: { method_id: 'cdek_pvz', instance_id: 5, rate_id: 'cdek_pvz:5', label: 'Пункт выдачи СДЭК', cost: '120', meta: {} },
			pickup_point: { id: 'P-7', name: 'ПВЗ Арбат', address: 'ул Арбат 7' },
			rate_is_pickup: true,
			rate_cost: '',
		};
		mount( loaded );

		expect( await screen.findByText( 'ПВЗ Арбат — ул Арбат 7' ) ).toBeInTheDocument();
		await waitFor( () => expect( createPickupSession ).toHaveBeenCalled() );
		expect( createPickupSession.mock.calls[ 0 ][ 0 ].selectedId ).toBe( 'P-7' );
	} );
} );

describe( 'the carrier\'s own fields under the chosen tariff (D7, O13)', () => {
	const DECLARED_VALUE = { id: 'declared_value', type: 'float', name: 'Объявленная ценность', controlType: 'number', min: 0, required: false, value: null, tooltip: '', description: '', placeholder: '', options: [], is_multi: false };
	const PACKAGE_TYPE = { id: 'package_type', type: 'string', name: 'Упаковка', controlType: 'select', options: { box: 'Коробка', envelope: 'Конверт' }, required: true, value: 'box', tooltip: '', description: '', placeholder: '', is_multi: false };
	const CALL_BEFORE = { id: 'call_before', type: 'boolean', name: 'Позвонить перед доставкой', controlType: 'toggle', value: true, tooltip: '', description: '', placeholder: '', options: [], is_multi: false };

	const WITH_FIELDS = {
		...COURIER,
		order_fields: [ DECLARED_VALUE, PACKAGE_TYPE, CALL_BEFORE ],
	};
	const PVZ_WITH_FIELDS = { ...PVZ, order_fields: [ DECLARED_VALUE ] };
	const answerWith = ( ...rates ) => response( [ { id: 'cdek', label: 'СДЭК', rates } ] );

	const row = ( name ) => screen.getByText( name, { selector: '.woodev-field__label, .woodev-field__toggle-label' } ).closest( '.woodev-field, .woodev-field__toggle-row' );
	const CARRIER_SECTION = 'Данные для перевозчика';

	test( 'nothing is asked before a tariff is chosen, and a tariff whose carrier declares no fields asks for nothing', async () => {
		apiFetch.mockResolvedValue( answerWith( WITH_FIELDS, { ...PVZ, id: 'plain:1', method_id: 'plain', instance_id: 1, label: 'Без полей' } ) );
		mount();
		await ready();

		expect( screen.queryByText( CARRIER_SECTION ) ).toBeNull();

		fireEvent.click( screen.getByRole( 'radio', { name: /Без полей/ } ) );

		expect( screen.queryByText( CARRIER_SECTION ) ).toBeNull();
		expect( probe.data.rest.carrier_schema ).toEqual( [] );
	} );

	test( 'choosing a tariff draws its fields with the settings page\'s controls, each at its declared default', async () => {
		apiFetch.mockResolvedValue( answerWith( WITH_FIELDS ) );
		mount();
		fireEvent.click( await ready() );

		expect( screen.getByText( CARRIER_SECTION ) ).toBeInTheDocument();
		expect( within( row( 'Объявленная ценность' ) ).getByRole( 'spinbutton' ) ).toHaveValue( null );
		expect( within( row( 'Упаковка' ) ).getByText( 'Коробка' ) ).toBeInTheDocument();
		expect( within( row( 'Позвонить перед доставкой' ) ).getByRole( 'checkbox' ) ).toBeChecked();

		// Looking at them writes nothing: the server applies the same defaults to what the request leaves out.
		expect( probe.data.rest.carrier_fields ).toEqual( {} );
	} );

	test( 'what the manager types is held under the field\'s id, exactly as the payload sends it', async () => {
		apiFetch.mockResolvedValue( answerWith( WITH_FIELDS ) );
		mount();
		fireEvent.click( await ready() );

		fireEvent.change( within( row( 'Объявленная ценность' ) ).getByRole( 'spinbutton' ), { target: { value: '1500' } } );
		fireEvent.click( within( row( 'Позвонить перед доставкой' ) ).getByRole( 'checkbox' ) );

		expect( probe.data.rest.carrier_fields ).toEqual( { declared_value: '1500', call_before: false } );
		expect( within( row( 'Объявленная ценность' ) ).getByRole( 'spinbutton' ) ).toHaveValue( 1500 );
		expect( within( row( 'Позвонить перед доставкой' ) ).getByRole( 'checkbox' ) ).not.toBeChecked();
	} );

	test( 'another tariff swaps the fields for its own and forgets what was typed for the previous one', async () => {
		apiFetch.mockResolvedValue( answerWith( WITH_FIELDS, PVZ_WITH_FIELDS ) );
		mount();
		fireEvent.click( await ready() );
		fireEvent.change( within( row( 'Объявленная ценность' ) ).getByRole( 'spinbutton' ), { target: { value: '1500' } } );

		fireEvent.click( screen.getByRole( 'radio', { name: /Пункт выдачи СДЭК/ } ) );

		expect( screen.queryByText( 'Позвонить перед доставкой' ) ).toBeNull();
		expect( within( row( 'Объявленная ценность' ) ).getByRole( 'spinbutton' ) ).toHaveValue( null );
		expect( probe.data.rest.carrier_fields ).toEqual( {} );
	} );

	test( 'an order loaded for edit shows the values it saved once the tariffs have answered', async () => {
		apiFetch.mockResolvedValue( answerWith( WITH_FIELDS ) );

		const loaded = filled();
		loaded.rest = {
			...loaded.rest,
			shipping_line: { method_id: 'cdek_courier', instance_id: 3, rate_id: 'cdek_courier:3', label: 'Курьер', cost: '180', meta: {} },
			carrier_fields: { declared_value: 2500.5, call_before: false },
		};
		mount( loaded );
		await ready();

		await waitFor( () => expect( within( row( 'Объявленная ценность' ) ).getByRole( 'spinbutton' ) ).toHaveValue( 2500.5 ) );
		expect( within( row( 'Позвонить перед доставкой' ) ).getByRole( 'checkbox' ) ).not.toBeChecked();
		expect( probe.data.rest.carrier_fields ).toEqual( { declared_value: 2500.5, call_before: false } );
	} );

	test( '«Далее» is refused for a required field the manager emptied, and the problem shows on that field', async () => {
		apiFetch.mockResolvedValue( answerWith( { ...WITH_FIELDS, order_fields: [ { ...DECLARED_VALUE, required: true } ] } ) );

		const { rerender } = mount();
		fireEvent.click( await ready() );

		const errors = validateDelivery( probe.data );

		expect( errors ).toEqual( { 'carrier_fields.declared_value': [ 'Обязательное поле.' ] } );

		rerender( createElement( Harness, { initial: probe.data, errors } ) );

		expect( within( row( 'Объявленная ценность' ) ).getByText( 'Обязательное поле.' ) ).toBeInTheDocument();
	} );

	test( 'a problem only the server can see (a 422 on the field) shows on that field', async () => {
		apiFetch.mockResolvedValue( answerWith( WITH_FIELDS ) );
		mount( filled(), { 'carrier_fields.declared_value': [ 'Значение не меньше 0.' ] } );
		fireEvent.click( await ready() );

		expect( within( row( 'Объявленная ценность' ) ).getByText( 'Значение не меньше 0.' ) ).toBeInTheDocument();
	} );

	test( 'm1: a 422 on a carrier field nothing draws (no schema, e.g. the rates request failed on an edit) is still listed on ④', async () => {
		apiFetch.mockRejectedValue( { code: 'x', message: 'Сервис недоступен.', data: { status: 500 } } );

		const loaded = filled();
		loaded.rest = {
			...loaded.rest,
			shipping_line: { method_id: 'cdek_courier', instance_id: 3, rate_id: 'cdek_courier:3', label: 'Курьер', cost: '180', meta: {} },
			carrier_fields: { declared_value: -5 },
		};
		mount( loaded, { 'carrier_fields.declared_value': [ 'Значение не меньше 0.' ], 'fields.note': [ 'Слишком длинно.' ] } );

		expect( await step().findByText( 'Значение не меньше 0.' ) ).toBeInTheDocument();
		expect( step().getByText( 'Слишком длинно.' ) ).toBeInTheDocument();
	} );

	test( 'm1: a field that IS drawn shows its problem once — on its control, not again in the list', async () => {
		apiFetch.mockResolvedValue( answerWith( WITH_FIELDS ) );
		mount( filled(), { 'carrier_fields.declared_value': [ 'Значение не меньше 0.' ] } );
		fireEvent.click( await ready() );

		expect( screen.getAllByText( 'Значение не меньше 0.' ) ).toHaveLength( 1 );
	} );
} );
