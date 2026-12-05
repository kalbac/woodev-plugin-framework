/**
 * A proxy or a bot filter may replace an answer with a body of its own (#1979, #2067). The orders page's entry registers
 * the shared middleware, so every request of its routes names the HTTP status of a replaced answer — checked through the
 * real `apiFetch`, which must still renew an expired nonce.
 *
 * @see src/shipping-orders-page/index.tsx
 * @see src/components/foreign-answer.ts
 */

import apiFetch from '@wordpress/api-fetch';
import '../../src/shipping-orders-page/index';
import {
	fetchActionFieldOptions,
	fetchOrderDocument,
	fetchOrders,
	performBulkOrderAction,
	performOrderAction,
	performToolbarRowAction,
	submitToolbarAction,
} from '../../src/shipping-orders-page/rest';

// The entry's other halves: the screens themselves, which need WooCommerce's own admin app.
jest.mock( '../../src/shipping-orders-page/page-tabs', () => () => null );
jest.mock( '../../src/shipping-orders-page/analytics/report-registration', () => ( {
	addDeliveryReport: ( reports: unknown ) => reports,
	REPORT_FILTER: 'woocommerce_admin_reports_list',
	REPORT_FILTER_NAMESPACE: 'woodev/delivery-report',
} ) );

const ORDERS_ROOT = 'https://x.test/wp-json/woodev/v1/shipping/orders';

/** A raw `Response` whose body is `body`, or is not JSON at all when `body` is omitted. */
function response( status: number, body?: unknown ) {
	return {
		ok: status >= 200 && status < 300,
		status,
		json: async () => {
			if ( undefined === body ) {
				throw new SyntaxError( 'Unexpected token <' );
			}

			return body;
		},
		text: async () => 'fresh-nonce',
	};
}

const fetchMock = jest.fn();

const requests: [ string, () => Promise< unknown > ][] = [
	[ 'fetchOrders', () => fetchOrders() ],
	[ 'performOrderAction', () => performOrderAction( 42, 'export' ) ],
	[ 'performBulkOrderAction', () => performBulkOrderAction( 'export', [ 42 ] ) ],
	[ 'fetchActionFieldOptions', () => fetchActionFieldOptions( 42, 'pick_interval', 'interval' ) ],
	[ 'submitToolbarAction', () => submitToolbarAction( 'call_courier', {} ) ],
	[ 'performToolbarRowAction', () => performToolbarRowAction( 'call_courier', 'intakes', 'uuid-1', 'cancel' ) ],
	[ 'fetchOrderDocument', () => fetchOrderDocument( 42, 'waybill' ) ],
];

beforeAll( () => {
	global.fetch = fetchMock as unknown as typeof fetch;
} );

beforeEach( () => {
	fetchMock.mockReset();
	window.woodevShippingOrders = { restRoot: ORDERS_ROOT, nonce: 'stale' } as typeof window.woodevShippingOrders;
} );

describe.each( requests )( '%s', ( name, run ) => {
	test( 'keeps the server’s own refusal', async () => {
		const refusal = { code: 'woodev_refused', message: 'СДЭК: пункт не принимает заказы.', data: { status: 422 } };
		fetchMock.mockResolvedValue( response( 422, refusal ) );

		await expect( run() ).rejects.toEqual( refusal );
	} );

	test( 'names the HTTP status of a replaced answer', async () => {
		fetchMock.mockResolvedValue( response( 502 ) );

		await expect( run() ).rejects.toMatchObject( { message: expect.stringContaining( 'HTTP 502' ) } );
	} );

	test( 'names the status of a page served with a 200', async () => {
		fetchMock.mockResolvedValue( { ...response( 200 ), headers: { get: () => 'text/html' } } );

		await expect( run() ).rejects.toMatchObject( { message: expect.stringContaining( 'HTTP 200' ) } );
	} );
} );

// Last: the nonce middleware stays registered on the shared `apiFetch`.
test( 'an expired nonce is renewed and the action repeated with the new one', async () => {
	const done = { row: { id: 42 }, message: 'Заказ выгружен.' };
	apiFetch.nonceEndpoint = 'https://x.test/nonce';
	apiFetch.nonceMiddleware = apiFetch.createNonceMiddleware( 'stale' );
	apiFetch.use( apiFetch.nonceMiddleware );
	fetchMock
		.mockResolvedValueOnce(
			response( 403, { code: 'rest_cookie_invalid_nonce', message: 'Проверка не пройдена', data: { status: 403 } } )
		)
		.mockResolvedValueOnce( response( 200 ) )
		.mockResolvedValueOnce( response( 200, done ) );

	await expect( performOrderAction( 42, 'export' ) ).resolves.toEqual( done );
	expect( fetchMock ).toHaveBeenCalledTimes( 3 );
	expect( fetchMock.mock.calls[ 2 ][ 1 ].headers ).toMatchObject( { 'X-WP-Nonce': 'fresh-nonce' } );
} );
