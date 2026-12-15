import type { AttributeRow, FieldGroup } from './types';

type Match = boolean | undefined;

/** Match what the mapping already determines. Product-dependent source values stay unknown in the editor. */
export function conditionalRows( rows: AttributeRow[] ): AttributeRow[] {
	const byId = new Map( rows.map( ( row ) => [ row.id, row ] ) );
	const visibility = new Map< string, Match >();
	const visiting = new Set< string >();

	function matches( group: FieldGroup ): Match {
		const all = group.operator === 'and';
		let unknown = false;
		for ( const pair of group.pairs ) {
			const row = byId.get( pair.field );
			const shown = visible( pair.field );
			if ( row && shown !== false && ( shown === undefined || ! [ '', 'fixed' ].includes( row.source.source ) ) ) {
				unknown = true;
				continue;
			}
			const value = shown && row?.source.source === 'fixed' ? row.source.value.trim() : '';
			const matched = pair.operator === 'filled' ? value !== '' :
				pair.operator === 'empty' ? value === '' :
					value !== '' && ( pair.values ?? [] ).includes( value );
			if ( matched !== all ) {
				return matched;
			}
		}
		return unknown ? undefined : all;
	}

	function visible( id: string ): Match {
		if ( visibility.has( id ) || visiting.has( id ) ) {
			return visibility.get( id );
		}
		visiting.add( id );
		const rules = byId.get( id )?.rules;
		const hidden = rules?.hidden ? matches( rules.hidden ) : false;
		const shown = rules?.visible ? matches( rules.visible ) : true;
		const result = hidden === true || shown === false ? false :
			hidden === undefined || shown === undefined ? undefined : true;
		visiting.delete( id );
		visibility.set( id, result );
		return result;
	}

	return rows.filter( ( row ) => visible( row.id ) !== false ).map( ( row ) => {
		if ( ! row.rules ) {
			return row;
		}
		const { required } = row.rules;
		return { ...row, required: visible( row.id ) === true && ( row.required || ( !! required && matches( required ) === true ) ) };
	} );
}
