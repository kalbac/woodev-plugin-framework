import '@testing-library/jest-dom';
import { fireEvent, render, screen } from '@testing-library/react';
import App from '../../src/settings-page/app';
import { fetchSchema } from '../../src/settings-page/rest';

jest.mock( '../../src/settings-page/rest', () => ( {
	fetchSchema: jest.fn(),
	saveTab: jest.fn(),
} ) );

const settingsUrl = '/wp-admin/admin.php?page=wc-admin&path=%2Flistings-seller%2Fsettings';
const mappingTab = 'listings_seller-mapping-fields';
const mappingLabel = 'Поля сопоставления';

beforeEach( () => {
	fetchSchema.mockResolvedValue( {
		tabs: [
			{
				id: 'listings_seller-general',
				label: 'Общие',
				sections: [
					{
						id: 'general',
						label: 'Основные настройки',
						fields: {
							name: { id: 'name', type: 'text', label: 'Название', value: 'Магазин' },
						},
					},
				],
			},
			{
				id: mappingTab,
				label: mappingLabel,
				description: 'Настройте сопоставление категорий.',
				sections: [],
			},
		],
	} );
} );

afterEach( () => window.history.replaceState( {}, '', '/' ) );

test( 'opens a direct link to a settings tab with zero sections', async () => {
	window.history.replaceState( {}, '', `${ settingsUrl }&tab=${ mappingTab }` );
	render( <App bootstrap={ { placement: 'listings_seller' } } /> );

	expect( await screen.findByRole( 'tab', { name: mappingLabel, selected: true } ) ).toBeInTheDocument();
	expect( screen.getByText( 'Настройте сопоставление категорий.' ) ).toBeVisible();
	expect( screen.queryByRole( 'button', { name: 'Сохранить' } ) ).not.toBeInTheDocument();
} );

test( 'switches to an empty settings tab and back to the populated tab', async () => {
	window.history.replaceState( {}, '', settingsUrl );
	render( <App bootstrap={ { placement: 'listings_seller' } } /> );

	expect( await screen.findByRole( 'textbox' ) ).toHaveValue( 'Магазин' );

	fireEvent.click( screen.getByRole( 'tab', { name: mappingLabel } ) );
	expect( screen.getByRole( 'tab', { name: mappingLabel, selected: true } ) ).toBeInTheDocument();
	expect( screen.queryByRole( 'textbox' ) ).not.toBeInTheDocument();
	expect( new URLSearchParams( window.location.search ).get( 'tab' ) ).toBe( mappingTab );

	fireEvent.click( screen.getByRole( 'tab', { name: 'Общие' } ) );
	expect( screen.getByRole( 'textbox' ) ).toHaveValue( 'Магазин' );
	expect( new URLSearchParams( window.location.search ).get( 'section' ) ).toBe( 'general' );
} );
