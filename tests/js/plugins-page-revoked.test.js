import '@testing-library/jest-dom';
import { render, screen } from '@testing-library/react';
import { createElement } from '@wordpress/element';
import apiFetch from '@wordpress/api-fetch';
import App from '../../src/plugins-page/app';

jest.mock( '@wordpress/api-fetch', () => jest.fn() );

const NOTICE = 'woodev.ru больше не принимает это подключение.';

const config = {
	accountEnabled: true,
	account: { connected: true, name: 'Jane', connectUrl: '#connect', url: 'https://woodev.ru' },
};

const reply = ( purchases ) => ( { path } ) =>
	Promise.resolve(
		'/woodev/v1/account/purchases' === path ? purchases : { products: [], categories: [] }
	);

describe( '«Плагины» page and a connection revoked on woodev.ru', () => {
	it( 'switches to «not connected» and says why', async () => {
		apiFetch.mockImplementation(
			reply( { purchases: [], purchased: [], revoked: true, message: NOTICE } )
		);

		render( createElement( App, { config } ) );

		expect( await screen.findByRole( 'alert' ) ).toHaveTextContent( NOTICE );
		expect( screen.getByRole( 'button', { name: /Подключить аккаунт/ } ) ).toBeInTheDocument();
		expect( screen.queryByRole( 'tab', { name: 'Мои покупки' } ) ).not.toBeInTheDocument();
	} );

	it( 'stays connected on an ordinary purchases reply', async () => {
		apiFetch.mockImplementation( reply( { purchases: [], purchased: [], stale: true } ) );

		render( createElement( App, { config } ) );

		expect( await screen.findByRole( 'tab', { name: 'Мои покупки' } ) ).toBeInTheDocument();
		expect( screen.queryByRole( 'alert' ) ).not.toBeInTheDocument();
	} );
} );
