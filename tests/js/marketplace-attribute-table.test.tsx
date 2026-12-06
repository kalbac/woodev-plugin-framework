/**
 * The attribute table of a mapping: a required row is marked, and a long list is searched by name.
 *
 * @see src/marketplace-admin/views/mappings/attribute-table.tsx
 */

import '@testing-library/jest-dom';
import { fireEvent, render, screen } from '@testing-library/react';
import { AttributeTable } from '../../src/marketplace-admin/views/mappings/attribute-table';
import type { AttributeRow } from '../../src/marketplace-admin/views/mappings/types';

const MESSAGES = {
	columnAttribute: 'Характеристика',
	columnSource: 'Откуда брать',
	columnValue: 'Значение',
	required: 'обязательная',
	attributeFilter: 'Найти характеристику по названию',
	noResults: 'Ничего не найдено',
	sourceNone: 'Не заполнять',
	sourceFixed: 'Одно значение',
	sourceAttribute: 'Атрибут товара',
	sourceMeta: 'Произвольное поле',
	sourceField: 'Поле карточки',
};

function rows( count: number ): AttributeRow[] {
	return Array.from( { length: count }, ( _, index ) => ( {
		id: String( index + 1 ),
		name: index === 0 ? 'Бренд' : `Характеристика ${ index + 1 }`,
		required: index === 0,
		type: 'string',
		dictionary: false,
		multi: false,
		unit: null,
		source: { source: '', value: '', key: '', dictionary_value_id: '' },
	} ) ) as AttributeRow[];
}

function table( list: AttributeRow[] ) {
	return render(
		<AttributeTable api={ {} as never } messages={ MESSAGES } categoryKey="c" productFields={ [] } wcAttributes={ [] } rows={ list } onChange={ jest.fn() } />
	);
}

describe( 'the attribute table', () => {
	test( 'marks a required row with an asterisk and says «обязательная» to a screen reader', () => {
		table( rows( 3 ) );

		expect( screen.getByText( '*' ) ).toBeInTheDocument();
		expect( screen.getByText( /обязательная/ ) ).toHaveClass( 'screen-reader-text' );
	} );

	test( 'a short list has no search', () => {
		table( rows( 10 ) );

		expect( screen.queryByRole( 'searchbox' ) ).not.toBeInTheDocument();
	} );

	test( 'a list of more than ten rows is searched by name and a miss says so', () => {
		table( rows( 12 ) );
		const search = screen.getByRole( 'searchbox', { name: MESSAGES.attributeFilter } );

		fireEvent.change( search, { target: { value: 'бренд' } } );
		expect( screen.getByText( 'Бренд' ) ).toBeInTheDocument();
		expect( screen.queryByText( 'Характеристика 5' ) ).not.toBeInTheDocument();

		fireEvent.change( search, { target: { value: 'нет такой' } } );
		expect( screen.getByText( MESSAGES.noResults ) ).toBeInTheDocument();

		fireEvent.change( search, { target: { value: '' } } );
		expect( screen.getByText( 'Характеристика 5' ) ).toBeInTheDocument();
	} );
} );
