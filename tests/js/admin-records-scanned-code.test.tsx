/**
 * A scanned code in the dialog of a table action: what a barcode scanner types (the code, a Tab between its parts when it is
 * set wrong, Enter at the end) stays in the field and runs nothing.
 *
 * @see src/admin-records/actions/fields.tsx
 */

import '@testing-library/jest-dom';
import {
	act,
	createEvent,
	fireEvent,
	render,
	screen,
	within,
} from '@testing-library/react';
import apiFetch from '@wordpress/api-fetch';
import { useEffect } from '@wordpress/element';
import { ActionDialog } from '../../src/admin-records/actions/action-dialog';
import { useActionFlow } from '../../src/admin-records/actions/use-action-flow';
import type { TableHandle } from '../../src/admin-records/extensions';
import type {
	ActionDescriptor,
	ActionField,
} from '../../src/admin-records/types';
import { footerButton } from './dialog-parts';

jest.mock( '@wordpress/api-fetch' );

const fetchMock = apiFetch as unknown as jest.Mock;

const table = {
	api: { path: '/x' },
	context: { account_id: 'a1' },
	messages: {
		action_cancel: 'Отмена',
		action_preview: 'Показать',
		action_scanned_hint: 'Подсказка про клавиши',
	},
	rows: [],
	children: [],
	patchRows: () => {},
	reload: () => {},
} as unknown as TableHandle;

function action(
	overrides: Partial< ActionDescriptor >,
	field: Partial< ActionField >
): ActionDescriptor {
	return {
		id: 'marking',
		label: 'Код маркировки',
		tone: 'neutral',
		capability: '',
		effect: 'mutate',
		interaction: 'dialog',
		scope: 'selection',
		scope_sentence: '',
		confirm_label: 'Передать',
		skip_preview: true,
		fields: [
			{
				id: 'sgtin',
				label: 'Код',
				type: 'text',
				required: true,
				options: [],
				options_source: false,
				help: '',
				...field,
			},
		],
		...overrides,
	};
}

function Dialog( { opened, shown }: { opened: ActionDescriptor; shown: TableHandle } ) {
	const flow = useActionFlow();
	// eslint-disable-next-line react-hooks/exhaustive-deps
	useEffect( () => flow.begin( opened, [ 'r1' ], 'r1', shown ), [] );

	return <ActionDialog flow={ flow } table={ shown } />;
}

async function open( opened: ActionDescriptor, messages: Record< string, string > = {} ) {
	const shown = { ...table, messages: { ...table.messages, ...messages } };
	render( <Dialog opened={ opened } shown={ shown } /> );
	const dialog = await screen.findByRole( 'dialog' );

	return {
		dialog,
		input: within( dialog ).getByRole( 'textbox' ) as HTMLInputElement,
	};
}

// jsdom runs no default action of a key: this one does what a browser does for Tab and for Enter on a button.
async function press(
	dialog: HTMLElement,
	key: string,
	options: { shiftKey?: boolean } = {}
) {
	const target = document.activeElement as HTMLElement;
	const event = createEvent.keyDown( target, { key, ...options } );

	await act( async () => {
		if ( ! fireEvent( target, event ) ) {
			return;
		}
		if ( key === 'Tab' ) {
			const order = Array.from(
				dialog.querySelectorAll< HTMLElement >( 'input, button' )
			);
			order[
				( order.indexOf( target ) +
					( options.shiftKey ? order.length - 1 : 1 ) ) %
					order.length
			].focus();
		} else if ( key === 'Enter' && target.tagName === 'BUTTON' ) {
			fireEvent.click( target );
		}
	} );
}

function type( text: string ) {
	const input = document.activeElement as HTMLInputElement;

	if ( input.tagName === 'INPUT' ) {
		const next =
			input.value.slice( 0, input.selectionStart ?? 0 ) +
			text +
			input.value.slice( input.selectionEnd ?? 0 );
		fireEvent.change( input, { target: { value: next } } );
	}
}

async function scan( dialog: HTMLElement, input: HTMLInputElement ) {
	act( () => input.focus() );
	type( '0104' );
	await press( dialog, 'Tab' );
	type( '91AA' );
	await press( dialog, 'Tab' );
	type( '92BB' );
	await press( dialog, 'Enter' );
}

beforeEach( () => {
	fetchMock.mockReset();
	fetchMock.mockReturnValue( new Promise( () => {} ) );
} );

describe( 'scanned code in an action dialog', () => {
	test.each( [ true, false ] )(
		'a scanner typing Tab and Enter sends nothing (skip_preview %s)',
		async ( skip ) => {
			const { dialog, input } = await open(
				action( { skip_preview: skip }, { scanned_code: true } )
			);

			await scan( dialog, input );

			expect( input ).toHaveFocus();
			expect( input ).toHaveValue( '0104\t91AA\t92BB' );
			expect( fetchMock ).not.toHaveBeenCalled();
		}
	);

	test( 'a code field shows the keyboard hint and is described by it', async () => {
		const { dialog, input } = await open(
			action( {}, { scanned_code: true, help: 'Код с упаковки' } )
		);

		expect( within( dialog ).getByText( 'Подсказка про клавиши' ) ).toBeVisible();
		expect( input ).toHaveAccessibleDescription(
			'Код с упаковки Подсказка про клавиши'
		);
	} );

	test( 'a long help declared as folded waits under «Подробнее», the keyboard hint stays on screen (#2240)', async () => {
		const { dialog, input } = await open(
			action( {}, { scanned_code: true, help: 'Длинная инструкция про сканер', help_collapsed: true } ),
			{ action_help_more: 'Подробнее' }
		);
		const fold = within( dialog ).getByText( 'Подробнее' ).closest( 'details' ) as HTMLDetailsElement;

		expect( fold.open ).toBe( false );
		expect( fold ).toHaveTextContent( 'Длинная инструкция про сканер' );
		expect( within( dialog ).getAllByText( 'Длинная инструкция про сканер' ) ).toHaveLength( 1 );
		expect( input ).toHaveAccessibleDescription( 'Подсказка про клавиши' );
	} );

	test( 'without a word for the fold the help stays where it was', async () => {
		const { dialog } = await open(
			action( {}, { help: 'Длинная инструкция', help_collapsed: true } )
		);

		expect( dialog.querySelector( 'details' ) ).toBeNull();
		expect( within( dialog ).getByText( 'Длинная инструкция' ) ).toBeVisible();
	} );

	test( 'Shift+Tab leaves the field, Enter on confirm is cancelled and a click sends the code as typed', async () => {
		const { dialog, input } = await open(
			action( {}, { scanned_code: true } )
		);

		act( () => input.focus() );
		await press( dialog, 'Tab', { shiftKey: true } );
		expect( input ).not.toHaveFocus();

		act( () => input.focus() );
		type( '0104\u001d91AA' );
		const confirm = footerButton( dialog, 'Передать' );
		act( () => confirm.focus() );
		await press( dialog, 'Enter' );
		expect( fetchMock ).not.toHaveBeenCalled();

		fireEvent.click( confirm );
		expect( fetchMock ).toHaveBeenCalledTimes( 1 );
		expect( fetchMock.mock.calls[ 0 ][ 0 ].data.payload ).toEqual( {
			sgtin: '0104\u001d91AA',
		} );
	} );

	test( 'an ordinary text field leaves Tab and Enter on confirm to the browser', async () => {
		const { dialog, input } = await open( action( {}, {} ) );

		expect( within( dialog ).queryByText( 'Подсказка про клавиши' ) ).toBeNull();
		act( () => input.focus() );
		type( 'note' );
		await press( dialog, 'Tab' );
		expect( input ).toHaveValue( 'note' );

		act( () => footerButton( dialog, 'Передать' ).focus() );
		await press( dialog, 'Enter' );
		expect( fetchMock ).toHaveBeenCalledTimes( 1 );
	} );
} );
