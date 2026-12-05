/**
 * A button beside one field (`Settings_Section::with_field_actions()`, #1415): it runs the tool, a successful
 * answer carrying options replaces that field's list in place, and every unsaved edit survives.
 *
 * @see src/components/field-action.tsx
 * @see src/settings-page/section-view.js
 */

import '@testing-library/jest-dom';
import { render, screen, fireEvent, waitFor } from '@testing-library/react';
import App, { withFieldOptions } from '../../src/settings-page/app';
import { runTool, fetchSchema, saveTab } from '../../src/settings-page/rest';

jest.mock( '../../src/settings-page/rest', () => ( {
	runTool: jest.fn(),
	testConnection: jest.fn(),
	fetchSchema: jest.fn(),
	saveTab: jest.fn(),
} ) );

const refresh = ( extra: Record< string, unknown > = {} ) => ( {
	id: 'refresh', name: 'Список', desc: 'Загрузит заново.', button: 'Обновить список', disabled: false, status_text: '', ...extra,
} );

const tab = ( action = refresh() ) => ( {
	id: 'post',
	label: 'Почта',
	sections: [
		{
			id: 'export',
			label: 'Отправка',
			description: '',
			fields: {
				point: {
					type: 'string', name: 'Пункт приёма', controlType: 'select', value: '101000',
					options: [ { value: '101000', label: 'Старый пункт' } ], action,
				},
				note: { type: 'string', name: 'Заметка', controlType: 'text', value: '' },
			},
		},
	],
} );

const renderApp = async ( action = refresh() ) => {
	( fetchSchema as jest.Mock ).mockResolvedValue( { tabs: [ tab( action ) ] } );
	render( <App /> );
	await screen.findByRole( 'button', { name: 'Обновить список' } );
};

const button = () => screen.getByRole( 'button', { name: 'Обновить список' } );
const openList = () => fireEvent.click( screen.getByRole( 'button', { name: /пункт/i, expanded: false } ) );

describe( 'a field action', () => {
	beforeEach( () => {
		jest.clearAllMocks();
	} );

	it( 'runs the tool and puts the new options into the list without a reload, keeping unsaved edits', async () => {
		( runTool as jest.Mock ).mockResolvedValue( {
			success: true,
			message: 'Загружено: 2',
			options: [ { value: '101000', label: 'Старый пункт' }, { value: '190000', label: 'Новый пункт' } ],
		} );
		await renderApp();
		fireEvent.change( screen.getByRole( 'textbox' ), { target: { value: 'не сохранено' } } );

		fireEvent.click( button() );

		await screen.findByText( 'Загружено: 2' );
		expect( runTool ).toHaveBeenCalledWith( 'post', 'refresh', {} );
		expect( screen.getByRole( 'textbox' ) ).toHaveValue( 'не сохранено' );
		expect( fetchSchema ).toHaveBeenCalledTimes( 1 );
		expect( saveTab ).not.toHaveBeenCalled();
		openList();
		expect( await screen.findByRole( 'option', { name: 'Новый пункт' } ) ).toBeInTheDocument();
	} );

	it( 'keeps the old list and says why after a failed run, even when the answer carries options', async () => {
		( runTool as jest.Mock ).mockResolvedValue( { success: false, message: 'Служба не ответила.', options: [] } );
		await renderApp();

		fireEvent.click( button() );

		await screen.findByText( 'Служба не ответила.' );
		openList();
		expect( await screen.findByRole( 'option', { name: 'Старый пункт' } ) ).toBeInTheDocument();
	} );

	it( 'reports a rejected request and frees the button', async () => {
		( runTool as jest.Mock ).mockRejectedValue( new Error( 'Нет связи.' ) );
		await renderApp();

		fireEvent.click( button() );

		await screen.findByText( 'Нет связи.' );
		await waitFor( () => expect( button() ).toBeEnabled() );
	} );

	it( 'is disabled with the tool\'s reason shown', async () => {
		await renderApp( refresh( { disabled: true, status_text: 'Сначала сохраните ключи.' } ) );

		expect( button() ).toBeDisabled();
		expect( screen.getByText( 'Сначала сохраните ключи.' ) ).toBeInTheDocument();
	} );
} );

describe( 'withFieldOptions', () => {
	it( 'replaces only that field\'s options in that tab and leaves the input alone', () => {
		const tabs = [ tab(), { ...tab(), id: 'other' } ];

		const out = withFieldOptions( tabs, 'post', 'point', [ { value: '1', label: 'Один' } ] );

		expect( out[ 0 ].sections[ 0 ].fields.point.options ).toEqual( [ { value: '1', label: 'Один' } ] );
		expect( out[ 0 ].sections[ 0 ].fields.note ).toBe( tabs[ 0 ].sections[ 0 ].fields.note );
		expect( out[ 1 ] ).toBe( tabs[ 1 ] );
		expect( tabs[ 0 ].sections[ 0 ].fields.point.options ).toEqual( [ { value: '101000', label: 'Старый пункт' } ] );
	} );
} );
