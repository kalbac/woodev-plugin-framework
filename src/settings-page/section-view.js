/**
 * Renders one settings section's fields via the shared ControlField.
 *
 * The section title is shown by the sub-tab nav, so it is not repeated here.
 * Authored in JSX (automatic runtime — WP 6.6+).
 *
 * @package woodev-plugin-framework
 */

import CarrierBoxesTable from '../components/carrier-boxes-table';
import ControlField from '../components/control-field';
import ConnectionBlock from './connection-block';
import ToolsBlock, { ToolsRow } from './tools-block';
import FieldsTable from './fields-table';
import CopyField from './copy-field';
import GroupCard, { arrangeFields } from './group-card';
import { isFieldVisible } from '../components/validate';
import HelpLink from '../components/help-link';
import { runTool } from './rest';
import { RawHTML } from '@wordpress/element';

/**
 * Runs a field's own button; a successful answer that carries options replaces that field's list.
 *
 * @param {string}    providerId     the settings tab id.
 * @param {string}    settingId      the field the button sits beside.
 * @param {string}    toolId         the button's tool id.
 * @param {?Function} onFieldOptions receives ( settingId, options ).
 * @return {Promise<Object>} the tool result { success, message, options? }.
 */
export function runFieldAction( providerId, settingId, toolId, onFieldOptions ) {
	return runTool( providerId, toolId, {} ).then( ( result ) => {
		if ( result.success && result.options && onFieldOptions ) {
			onFieldOptions( settingId, result.options );
		}
		return result;
	} );
}

export default function SectionView( { providerId, section, tabFields, values, conditionValues, onFieldChange, onFieldRevert, onFieldOptions, showErrors, serverErrors, checking, onTested } ) {
	if ( ! section ) {
		return null;
	}

	if ( section.is_connection ) {
		return (
			<ConnectionBlock
				providerId={ providerId }
				section={ section }
				values={ values }
				conditionValues={ conditionValues || values }
				onFieldChange={ onFieldChange }
				onFieldRevert={ onFieldRevert }
				serverErrors={ serverErrors }
				checking={ checking }
				onTested={ onTested }
			/>
		);
	}

	if ( section.is_tools ) {
		return <ToolsBlock providerId={ providerId } section={ section } />;
	}

	const effectiveValues = conditionValues || Object.fromEntries(
		Object.entries( section.fields ).map( ( [ id, field ] ) => [ id, values[ id ] ?? field.value ] )
	);
	const groups = section.groups || [];
	const actions = section.actions || [];
	const groupedFieldIds = new Set( groups.flatMap( ( group ) => group.fields ) );
	const isVisible = ( settingId ) => isFieldVisible(
		section.fields[ settingId ],
		section.fields[ settingId ].box_preset ? effectiveValues : ( conditionValues || values ),
		tabFields || section.fields
	);
	// A preset belongs to its group's card when a group names it; an ungrouped preset stays in the shared
	// table below the fields, exactly as before.
	const visibleIds = Object.keys( section.fields ).filter( ( settingId ) =>
		( ! section.fields[ settingId ].box_preset || groupedFieldIds.has( settingId ) ) && isVisible( settingId )
	);
	const pickPresets = ( ids ) => Object.fromEntries(
		ids.filter( ( settingId ) => section.fields[ settingId ].box_preset ).map( ( settingId ) => [ settingId, section.fields[ settingId ] ] )
	);
	const visibleBoxFields = pickPresets( Object.keys( section.fields ).filter( ( settingId ) => ! groupedFieldIds.has( settingId ) && isVisible( settingId ) ) );
	const renderBoxTable = ( boxFields ) => (
		<CarrierBoxesTable fields={ boxFields } values={ values } onFieldChange={ onFieldChange } serverErrors={ serverErrors } />
	);

	const fieldSchema = ( settingId ) => {
		const field = section.fields[ settingId ];
		const schema = { ...field, serverError: ( serverErrors || {} )[ settingId ] };
		if ( field.action ) {
			schema.runAction = () => runFieldAction( providerId, settingId, field.action.id, onFieldOptions );
		}
		return schema;
	};

	const renderField = ( settingId ) => section.fields[ settingId ].box_preset ? null : (
		<ControlField
			key={ settingId }
			settingId={ settingId }
			schema={ fieldSchema( settingId ) }
			value={ values[ settingId ] ?? section.fields[ settingId ].value }
			conditionValues={ conditionValues || values }
			conditionFields={ tabFields || section.fields }
			providerMismatchBaseline={ tabFields && tabFields.active_provider && tabFields.active_provider.value }
			onChange={ ( next ) => onFieldChange( settingId, next ) }
			hasEdit={ Object.prototype.hasOwnProperty.call( values, settingId ) }
			onRevert={ () => onFieldRevert( settingId ) }
			showErrors={ showErrors }
		/>
	);

	// A group's actions are rendered inside its card; whatever no group took stays in the shared block below.
	const groupedActionIds = new Set( groups.flatMap( ( group ) => group.actions ) );
	const ungroupedActions = actions.filter( ( action ) => ! groupedActionIds.has( action.id ) );

	return (
		<div className="woodev-settings__section">
			{ section.copy_field && <CopyField field={ section.copy_field } /> }
			{ section.description && (
				<div className="woodev-settings__section-desc"><RawHTML>{ section.description }</RawHTML></div>
			) }
			<HelpLink help={ section.help } className="woodev-settings__section-help" />
			{ arrangeFields( visibleIds, groups ).map( ( item ) => {
				if ( 'field' === item.kind ) {
					return renderField( item.id );
				}
				const groupActions = actions.filter( ( action ) => item.group.actions.includes( action.id ) );
				if ( 0 === item.fieldIds.length && 0 === groupActions.length ) {
					return null; // every member is hidden by show_if — no empty card.
				}
				return (
					<GroupCard key={ `group:${ item.group.id }` } providerId={ providerId } group={ item.group } actions={ groupActions }>
						{ item.group.table ? (
							<FieldsTable
								providerId={ providerId }
								table={ item.group.table }
								fields={ section.fields }
								visibleFieldIds={ item.fieldIds }
								values={ values }
								conditionValues={ conditionValues || values }
								onFieldChange={ onFieldChange }
								onFieldRevert={ onFieldRevert }
								showErrors={ showErrors }
								serverErrors={ serverErrors }
							/>
						) : item.fieldIds.map( renderField ) }
						{ renderBoxTable( pickPresets( item.fieldIds ) ) }
					</GroupCard>
				);
			} ) }
			{ renderBoxTable( visibleBoxFields ) }
			{ /* Buttons under the fields (Settings_Section::with_actions()) — «Обновить статусы сейчас» and alike. */ }
			{ ungroupedActions.length > 0 && (
				'row' === section.actions_layout
					? <ToolsRow providerId={ providerId } tools={ ungroupedActions } advancedLabel={ section.advanced_actions_label } />
					: <ToolsBlock providerId={ providerId } section={ { tools: ungroupedActions } } />
			) }
		</div>
	);
}
