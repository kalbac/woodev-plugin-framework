/**
 * The input form of an action, drawn from the fields PHP declared: text, textarea, number, select, multi-select and
 * boolean. Options either come with the field or are read from the server's local source. A refused field shows the
 * server's sentence beside it and is marked invalid, so the merchant is told which input and why.
 *
 * @package woodev-plugin-framework
 */

import type { KeyboardEvent, ReactNode } from 'react';
import { Button, CheckboxControl, SelectControl, Spinner, TextControl, TextareaControl, ToggleControl } from '@wordpress/components';
import { useEffect, useRef, useState } from '@wordpress/element';
import type { TableHandle } from '../extensions';
import type { ActionField, Messages, Option } from '../types';
import { actionMessage, ACTION_MESSAGE_KEYS } from './messages';
import { STYLES } from './styles';
import { isHidden } from './use-action-flow';
import type { FieldValue } from './types';
import { useFieldOptions } from './use-field-options';

export interface FieldsFormProps {
	table: TableHandle;
	messages: Messages;
	action: string;
	rowId: string;
	fields: ActionField[];
	values: Record< string, FieldValue >;
	errors: Record< string, string >;
	disabled: boolean;
	onChange: ( fieldId: string, value: FieldValue ) => void;
}

interface FieldProps extends Omit< FieldsFormProps, 'fields' | 'values' | 'errors' > {
	field: ActionField;
	value: FieldValue | undefined;
	error: string;
}

/** The refusal is announced when it appears; the field's own help is plain description. */
function helpOf( field: ActionField, error: string ): ReactNode {
	if ( error !== '' ) {
		return <span role="alert">{ error }</span>;
	}

	return field.help === '' ? undefined : field.help;
}

/** Under a scanned code: how its keys behave, kept on screen beside the field's help or refusal. */
function scannedHelp( field: ActionField, error: string, messages: Messages ): ReactNode {
	return (
		<>
			<span style={ STYLES.helpLine }>{ helpOf( field, error ) }</span>
			<span style={ STYLES.helpLine }>{ actionMessage( messages, ACTION_MESSAGE_KEYS.scannedHint ) }</span>
		</>
	);
}

function asText( value: FieldValue | undefined ): string {
	return typeof value === 'string' ? value : '';
}

function asList( value: FieldValue | undefined ): string[] {
	return Array.isArray( value ) ? value : [];
}

function toggled( known: string[], option: string, on: boolean ): string[] {
	return on ? [ ...known.filter( ( item ) => item !== option ), option ] : known.filter( ( item ) => item !== option );
}

function SelectField( { field, value, error, disabled, messages, onChange, options }: FieldProps & { options: Option[] } ) {
	const placeholder = { value: '', label: actionMessage( messages, ACTION_MESSAGE_KEYS.choose ) };

	return (
		<SelectControl
			__next40pxDefaultSize
			__nextHasNoMarginBottom
			label={ field.label }
			value={ asText( value ) }
			options={ [ placeholder, ...options ] }
			disabled={ disabled }
			help={ helpOf( field, error ) }
			aria-invalid={ error !== '' }
			aria-required={ field.required }
			onChange={ ( next: string ) => onChange( field.id, next ) }
		/>
	);
}

function MultiField( { field, value, error, disabled, onChange, options }: FieldProps & { options: Option[] } ) {
	const chosen = asList( value );

	return (
		<fieldset style={ STYLES.fieldset } aria-invalid={ error !== '' } aria-required={ field.required }>
			<legend>{ field.label }</legend>
			{ options.map( ( option ) => (
				<CheckboxControl
					key={ option.value }
					__nextHasNoMarginBottom
					label={ option.label }
					checked={ chosen.includes( option.value ) }
					disabled={ disabled }
					onChange={ ( on: boolean ) => onChange( field.id, toggled( chosen, option.value, on ) ) }
				/>
			) ) }
			{ ( error !== '' || field.help !== '' ) && <p>{ helpOf( field, error ) }</p> }
		</fieldset>
	);
}

/** How long the merchant must stop typing before the server is asked. */
export const SEARCH_DELAY_MS = 300;

/** The text, as it stood when the merchant stopped typing for {@link SEARCH_DELAY_MS}. */
function useSettled( typed: string ): string {
	const [ settled, setSettled ] = useState( typed );

	useEffect( () => {
		const timer = setTimeout( () => setSettled( typed ), SEARCH_DELAY_MS );

		return () => clearTimeout( timer );
	}, [ typed ] );

	return settled;
}

/**
 * A select whose options the server filters by what the merchant types (a product of the shop, say). It is ONE control: a
 * search box that carries the field's label and placeholder, and the list of what the server returned right under it. It
 * behaves like a select: focusing or clicking the box opens the list, Esc / a click outside / leaving by Tab closes it, picking
 * an entry writes its label into the box and closes the list, and the box can be opened again to pick another entry directly
 * (the list then shows every option, not only the one the box names). Typing drops the pick and searches. The list is exactly
 * what the server returned, never filtered again here (a client-side filter would hide a match the server found by another
 * word of the query or by a field the label does not show). The chosen option is kept next to the listed ones, so the field
 * still names it after another search replaced the list.
 */
function SearchableField( props: FieldProps ) {
	const { table, messages, action, rowId, field, value, error, disabled, onChange } = props;
	// What the box shows, and what the server is asked for: a pick shows its label but searches for nothing.
	const [ shown, setShown ] = useState( '' );
	const [ typed, setTyped ] = useState( '' );
	const [ open, setOpen ] = useState( false );
	const root = useRef< HTMLFieldSetElement >( null );
	const search = useSettled( typed );
	const source = useFieldOptions( table, action, field.id, rowId, search );
	const [ chosen, setChosen ] = useState< Option | null >( null );
	const current = asText( value );

	useEffect( () => {
		if ( current === '' ) {
			setChosen( null );
		}
	}, [ current ] );

	// Closing without a pick puts the box back to what is really chosen: a half-typed word is not a value.
	const close = () => {
		setOpen( false );
		setTyped( '' );
		setShown( current === '' ? '' : chosen?.label ?? '' );
	};

	useEffect( () => {
		if ( ! open ) {
			return undefined;
		}
		const outside = ( event: MouseEvent ) => {
			if ( root.current && event.target instanceof Node && ! root.current.contains( event.target ) ) {
				close();
			}
		};
		document.addEventListener( 'mousedown', outside );

		return () => document.removeEventListener( 'mousedown', outside );
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [ open, current, chosen ] );

	const options = chosen && ! source.options.some( ( option ) => option.value === chosen.value ) ? [ chosen, ...source.options ] : source.options;
	// A disabled fieldset disables its form controls, not the list items inside it. While the action is busy the flow refuses
	// edits, so a pick made then would change the box but not the payload: the list is not drawn and a pick is ignored.
	const pick = ( option: Option ) => {
		if ( disabled ) {
			return;
		}

		setChosen( option );
		setShown( option.label );
		setTyped( '' );
		setOpen( false );
		onChange( field.id, option.value );
	};

	return (
		<fieldset
			ref={ root }
			disabled={ disabled }
			style={ STYLES.fieldset }
			className="woodev-records__searchable"
			onKeyDown={ ( event ) => {
				// The first Esc closes the list; only an Esc with the list shut reaches the dialog and closes that.
				if ( event.key === 'Escape' && open ) {
					event.stopPropagation();
					close();
				}
			} }
			onBlur={ ( event ) => {
				if ( open && event.relatedTarget instanceof Node && ! event.currentTarget.contains( event.relatedTarget ) ) {
					close();
				}
			} }
		>
			<TextControl
				__next40pxDefaultSize
				__nextHasNoMarginBottom
				type="search"
				label={ field.label }
				placeholder={ field.placeholder || actionMessage( messages, ACTION_MESSAGE_KEYS.choose ) }
				value={ shown }
				help={ helpOf( field, error ) }
				aria-invalid={ error !== '' }
				aria-required={ field.required }
				aria-expanded={ open }
				onFocus={ () => setOpen( true ) }
				onClick={ () => setOpen( true ) }
				onChange={ ( next: string ) => {
					setShown( next );
					setTyped( next );
					setOpen( true );
					if ( current !== '' ) {
						// The text no longer names the pick.
						onChange( field.id, '' );
					}
				} }
			/>
			{ open && ! disabled && options.length > 0 && (
				<ul role="listbox" aria-label={ field.label } className="woodev-records__listbox">
					{ options.map( ( option, index ) => (
						<li
							key={ `${ index }:${ option.value }` }
							role="option"
							tabIndex={ 0 }
							aria-selected={ option.value === current }
							onClick={ () => pick( option ) }
							onKeyDown={ ( event ) => {
								if ( event.key === 'Enter' || event.key === ' ' ) {
									event.preventDefault();
									pick( option );
								}
							} }
						>
							{ option.label }
						</li>
					) ) }
				</ul>
			) }
			{ open && ! disabled && source.status === 'ready' && options.length === 0 && actionMessage( messages, ACTION_MESSAGE_KEYS.optionsEmpty ) !== '' && (
				<p role="status" className="woodev-records__listbox-empty">
					{ actionMessage( messages, ACTION_MESSAGE_KEYS.optionsEmpty ) }
				</p>
			) }
			{ source.status === 'loading' && (
				<span role="status" aria-label={ actionMessage( messages, ACTION_MESSAGE_KEYS.optionsLoading ) }>
					<Spinner />
				</span>
			) }
			{ source.status === 'error' && (
				<p role="alert" className="woodev-records__field-error">
					{ source.message || actionMessage( messages, ACTION_MESSAGE_KEYS.optionsError ) }
				</p>
			) }
			{ source.hasMore && (
				<Button variant="link" disabled={ disabled } onClick={ source.loadMore }>
					{ actionMessage( messages, ACTION_MESSAGE_KEYS.optionsMore ) }
				</Button>
			) }
		</fieldset>
	);
}

/** Select and multi-select whose options the server lists, a page at a time. */
function SourceField( props: FieldProps ) {
	const { table, messages, action, rowId, field } = props;
	const source = useFieldOptions( table, action, field.id, rowId );
	const Control = field.type === 'multi_select' ? MultiField : SelectField;

	return (
		<div>
			<Control { ...props } options={ source.options } disabled={ props.disabled || source.status === 'loading' } />
			{ source.status === 'loading' && (
				<span role="status" aria-label={ actionMessage( messages, ACTION_MESSAGE_KEYS.optionsLoading ) }>
					<Spinner />
				</span>
			) }
			{ source.status === 'error' && (
				<p role="alert">{ source.message || actionMessage( messages, ACTION_MESSAGE_KEYS.optionsError ) }</p>
			) }
			{ source.hasMore && (
				<Button variant="link" disabled={ props.disabled } onClick={ source.loadMore }>
					{ actionMessage( messages, ACTION_MESSAGE_KEYS.optionsMore ) }
				</Button>
			) }
		</div>
	);
}

/**
 * The keys of a scanned code. Enter, which a scanner types after a code, does nothing here. Tab, which a mis-set scanner types
 * between the parts of a code, stays in the value, which the server then refuses, instead of moving the focus on to the
 * buttons. Shift+Tab still leaves the field.
 */
function scannedKeys( write: ( value: string ) => void ) {
	return ( event: KeyboardEvent< HTMLInputElement > ) => {
		if ( event.key === 'Enter' ) {
			event.preventDefault();
		} else if ( event.key === 'Tab' && ! ( event.shiftKey || event.ctrlKey || event.altKey || event.metaKey ) ) {
			const input = event.currentTarget;
			event.preventDefault();
			// Taken on the way down: the Modal's own Tab handler moves the focus before a bubbling React handler is asked.
			event.stopPropagation();
			input.setRangeText( '\t', input.selectionStart ?? input.value.length, input.selectionEnd ?? input.value.length, 'end' );
			write( input.value );
		}
	};
}

function Field( props: FieldProps ) {
	const { field, value, error, disabled, messages, onChange } = props;
	const common = {
		__next40pxDefaultSize: true,
		__nextHasNoMarginBottom: true,
		label: field.label,
		disabled,
		help: helpOf( field, error ),
		'aria-invalid': error !== '',
		'aria-required': field.required,
	};

	switch ( field.type ) {
		case 'textarea':
			return (
				<TextareaControl
					__nextHasNoMarginBottom
					label={ field.label }
					value={ asText( value ) }
					disabled={ disabled }
					help={ helpOf( field, error ) }
					aria-invalid={ error !== '' }
					aria-required={ field.required }
					onChange={ ( next: string ) => onChange( field.id, next ) }
				/>
			);
		case 'boolean':
			if ( field.toggle ) {
				return (
					<ToggleControl
						__nextHasNoMarginBottom
						label={ field.label }
						checked={ value === true }
						disabled={ disabled }
						help={ helpOf( field, error ) }
						onChange={ ( on: boolean ) => onChange( field.id, on ) }
					/>
				);
			}

			return (
				<CheckboxControl
					__nextHasNoMarginBottom
					label={ field.label }
					checked={ value === true }
					disabled={ disabled }
					help={ helpOf( field, error ) }
					onChange={ ( on: boolean ) => onChange( field.id, on ) }
				/>
			);
		case 'select':
		case 'multi_select':
			if ( field.options_source ) {
				return field.searchable === true && field.type === 'select' ? <SearchableField { ...props } /> : <SourceField { ...props } />;
			}

			return field.type === 'select' ? (
				<SelectField { ...props } options={ field.options } />
			) : (
				<MultiField { ...props } options={ field.options } />
			);
		case 'number':
			return (
				<TextControl
					{ ...common }
					type="number"
					inputMode="decimal"
					value={ asText( value ) }
					onChange={ ( next: string ) => onChange( field.id, next ) }
				/>
			);
		default:
			return (
				<TextControl
					{ ...common }
					help={ field.scanned_code ? scannedHelp( field, error, messages ) : common.help }
					value={ asText( value ) }
					onKeyDownCapture={ field.scanned_code ? scannedKeys( ( next ) => onChange( field.id, next ) ) : undefined }
					onChange={ ( next: string ) => onChange( field.id, next ) }
				/>
			);
	}
}

/**
 * A field whose long help is folded: the control is drawn without it and the sentence waits under «Подробнее». With no word
 * for the fold from PHP the help stays in its usual place. The fold sits outside the control, whose help is a paragraph.
 */
function Folded( props: FieldProps ) {
	const { field, messages } = props;
	const more = actionMessage( messages, ACTION_MESSAGE_KEYS.helpMore );

	if ( ! field.help_collapsed || field.help === '' || more === '' ) {
		return <Field { ...props } />;
	}

	return (
		<div>
			<Field { ...props } field={ { ...field, help: '' } } />
			<details className="woodev-records__help-more">
				<summary>{ more }</summary>
				<p>{ field.help }</p>
			</details>
		</div>
	);
}

/** A `hidden` field holds a value the server chose (the run an account-line button concerns); it is never drawn. */
export function FieldsForm( { fields, values, errors, ...rest }: FieldsFormProps ) {
	const drawn = fields.filter( ( field ) => field.type !== 'hidden' );

	if ( drawn.length === 0 ) {
		return null;
	}

	return (
		<div className="woodev-records__fields" style={ STYLES.form }>
			{ drawn.map( ( field ) => {
				if ( isHidden( field, values ) ) {
					// A switch-hidden field keeps its slot so flipping the switch does not jump; a conditional follow-up field (`visible_when`) simply hides.
					return field.visible_when !== undefined ? null : (
						<div key={ field.id } className="woodev-records__field-reserved" aria-hidden="true" />
					);
				}

				return <Folded key={ field.id } { ...rest } field={ field } value={ values[ field.id ] } error={ errors[ field.id ] ?? '' } />;
			} ) }
		</div>
	);
}
