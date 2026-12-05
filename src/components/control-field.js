/**
 * UI-kit — single field control.
 *
 * Renders one Settings-API field by its declared control-type, falling back to
 * legacy value-type inference when controlType is null (so existing plugins keep
 * working). The field anatomy (label + tooltip + description + control) is laid
 * out by the shared FieldRow; layout orientation is decided by the surface.
 *
 * Classic createElement (works under the automatic JSX runtime too).
 *
 * @package woodev-plugin-framework
 */

import { createElement, useState, Fragment, RawHTML } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { validateField, isRequirable, isFieldDisabled } from './validate';
import {
	TextControl,
	TextareaControl,
	ToggleControl,
	RadioControl,
	RangeControl,
} from '@wordpress/components';
import FieldRow from './field-row';
import FieldAction from './field-action';
import FieldTip from './field-tip';
import HelpLink from './help-link';
import SelectField from './select-field';
import SearchSelectField from './search-select-field';
import BoxesTable from './boxes-table';
import RecordsTable from './records-table';
import LocationPickerField, { getProviderMismatchError } from './location-picker-field';
import WizardRichText from './richtext';

/**
 * Setting id of the Location provider select — mirrors
 * `Location_Provider_Registry::SETTING_ACTIVE_PROVIDER` (PHP) exactly. The
 * `location-picker` control reads this key out of `conditionValues` (issue
 * #380) to send the CURRENTLY SELECTED provider with its suggest requests,
 * rather than whatever the store has persisted. Exported so `app.js` can
 * apply the SAME cross-field mismatch check (issue #406) at Save time,
 * without a second, potentially-drifting copy of this id.
 *
 * @type {string}
 */
export const ACTIVE_PROVIDER_SETTING_ID = 'active_provider';

/**
 * Setting ids for the two location field-mode axes. These mirror
 * `Location_Provider_Registry` and keep the client-side display-only refresh
 * scoped to the paired controls that need it.
 *
 * @type {string}
 */

/**
 * Password input with a show/hide eye toggle.
 *
 * When `isSet` is true and the user has not typed anything, the input stays
 * empty with a "saved" placeholder (the stored secret never reaches the client);
 * typing a new value replaces it on save. The eye toggle appears only while
 * there is a typed value to reveal — revealing an empty masked field shows
 * nothing, so the toggle would be meaningless.
 *
 * @param {Object}   props          component props.
 * @param {string}   props.value    current value.
 * @param {Function} props.onChange change handler.
 * @param {boolean}  props.isSet    whether a secret is already stored.
 * @param {boolean}  [props.disabled] whether the control is disabled (D11).
 * @param {string}   [props.savedPlaceholder] placeholder shown while a secret is stored and nothing is typed.
 * @param {string}   [props.ariaLabel] accessible name of the input when no visible label is drawn (`schema.aria_label`).
 * @param {boolean}  [props.invalid] whether the field carries an error, announced as `aria-invalid`.
 * @return {Object} React element.
 */
function PasswordControl( { value, onChange, isSet, disabled, savedPlaceholder, ariaLabel, invalid } ) {
	const [ show, setShow ] = useState( false );
	const hasValue = '' !== ( value ?? '' );

	return createElement(
		'div',
		{ className: 'woodev-field__password' },
		createElement( TextControl, {
			__nextHasNoMarginBottom: true,
			__next40pxDefaultSize: true,
			type: show && hasValue ? 'text' : 'password',
			value: value ?? '',
			placeholder: isSet && ! hasValue ? ( savedPlaceholder || '•••••• сохранено — введите новое для замены' ) : '',
			disabled,
			onChange,
			'aria-label': ariaLabel || undefined,
			'aria-invalid': !! invalid,
		} ),
		hasValue &&
			createElement(
				'button',
				{
					type: 'button',
					className: 'woodev-field__password-toggle',
					onClick: () => setShow( ( s ) => ! s ),
					'aria-label': show
						? __( 'Hide password', 'woodev-plugin-framework' )
						: __( 'Show password', 'woodev-plugin-framework' ),
					'aria-pressed': show,
				},
				createElement(
					'svg',
					{ width: 18, height: 18, viewBox: '0 0 24 24', fill: 'none', 'aria-hidden': true },
					show
						? createElement( 'path', {
							d: 'M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7-10-7-10-7zm10 3a3 3 0 100-6 3 3 0 000 6zM3 3l18 18',
							stroke: 'currentColor',
							strokeWidth: 2,
							strokeLinecap: 'round',
						} )
						: createElement( 'path', {
							d: 'M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7-10-7-10-7zm10 3a3 3 0 100-6 3 3 0 000 6z',
							stroke: 'currentColor',
							strokeWidth: 2,
							strokeLinecap: 'round',
						} )
				)
			)
	);
}

/**
 * Colour picker with an explicit "no colour" state.
 *
 * A native `<input type="color">` cannot be empty — it paints black for '' and has no way
 * back once a colour is picked. For an OPTIONAL field whose empty value means "inherit a
 * default" (e.g. the pickup map accent, issue #379) that is a trap: the merchant would see
 * black and could never undo an override. So an optional control says what empty means and
 * offers «Сбросить» while a colour is set. A required field keeps the bare picker.
 *
 * @param {Object}   props            component props.
 * @param {string}   props.value      current value ('' = no colour).
 * @param {boolean}  props.optional   whether an empty value is allowed.
 * @param {Function} props.onChange   change handler.
 * @param {boolean}  [props.disabled] whether the control is disabled (D11).
 * @return {Object} React element.
 */
function ColorControl( { value, optional, onChange, disabled } ) {
	const hasValue = '' !== ( value ?? '' );

	return createElement(
		'div',
		{ className: 'woodev-field__color' },
		createElement( TextControl, {
			__nextHasNoMarginBottom: true,
			__next40pxDefaultSize: true,
			type: 'color',
			value: value ?? '',
			disabled,
			onChange,
		} ),
		optional && ! hasValue &&
			createElement(
				'span',
				{ className: 'woodev-field__color-note' },
				__( 'Не задан — используется цвет по умолчанию', 'woodev-plugin-framework' )
			),
		optional && hasValue &&
			createElement(
				'button',
				{
					type: 'button',
					className: 'woodev-field__color-reset',
					disabled,
					onClick: () => onChange( '' ),
				},
				__( 'Сбросить', 'woodev-plugin-framework' )
			)
	);
}

/**
 * Sensitive-secret control: a masked PasswordControl plus an explicit
 * "clear stored secret" (disconnect) affordance.
 *
 * A stored secret (`isSet`) never reaches the browser, so an empty input is
 * ambiguous — "untouched" vs "about to be wiped". This makes the wipe explicit:
 * «Очистить сохранённое» stages an empty edit (`onChange('')`), after which the
 * field shows a pending-clear notice with «Отменить». «Отменить» calls
 * `onRevert` to drop that single staged edit, restoring the untouched masked
 * state (the stored secret is preserved). The wipe persists on Save — the empty
 * value reaches the server, which deletes the stored option. The affordance
 * shows only when a secret is stored, the field is not being replaced (no typed
 * value), and the parent wired an `onRevert` (the wizard, which has no per-field
 * edit model, passes none → unchanged there).
 *
 * @param {Object}   props            component props.
 * @param {string}   props.value      current value.
 * @param {Function} props.onChange   change handler.
 * @param {boolean}  props.isSet      whether a secret is already stored.
 * @param {boolean}  props.hasEdit    whether an explicit edit is staged for this field.
 * @param {Function} [props.onRevert] drops the staged edit (enables the clear affordance).
 * @param {boolean}  [props.disabled] whether the control is disabled (D11).
 * @param {string}   [props.savedPlaceholder] shorter placeholder for a tight cell (`schema.saved_placeholder`).
 * @param {string}   [props.clearLabel] shorter clear link text for a tight cell (`schema.clear_label`).
 * @param {string}   [props.ariaLabel] accessible name of the input when no visible label is drawn (`schema.aria_label`).
 * @param {boolean}  [props.invalid] whether the field carries an error, announced as `aria-invalid`.
 * @return {Object} React element.
 */
function SecretControl( { value, onChange, isSet, hasEdit, onRevert, disabled, savedPlaceholder, clearLabel, ariaLabel, invalid } ) {
	const hasValue = '' !== ( value ?? '' );
	const canClear = isSet && 'function' === typeof onRevert;

	// Pending clear: an explicit empty edit staged against a stored secret. Even
	// here D11 holds — a disabled field must not offer a one-click destructive
	// action, so «Отменить» is rendered but inert while disabled.
	if ( canClear && hasEdit && ! hasValue ) {
		return createElement(
			'div',
			{ className: 'woodev-field__secret-clear' },
			createElement(
				'span',
				{ className: 'woodev-field__secret-clear-note', role: 'status' },
				'Сохранённый секрет будет удалён при сохранении.'
			),
			createElement(
				'button',
				{
					type: 'button',
					className: 'woodev-field__secret-cancel',
					disabled,
					onClick: onRevert,
				},
				'Отменить'
			)
		);
	}

	return createElement(
		Fragment,
		null,
		createElement( PasswordControl, { value, onChange, isSet, disabled, savedPlaceholder, ariaLabel, invalid } ),
		canClear && ! hasValue &&
			createElement(
				'button',
				{
					type: 'button',
					className: 'woodev-field__secret-clear-link',
					disabled,
					onClick: () => onChange( '' ),
				},
				clearLabel || 'Очистить сохранённое'
			)
	);
}

/**
 * Normalizes a schema's options ({key:label} object OR array) into a list of
 * { value, label } pairs.
 *
 * For a flat array ( `set_options( [ 'red', 'green' ] )` ), the option's own string is
 * BOTH the value and the label — there is no separate machine key, that is the whole
 * point of the shorthand. The submitted value must therefore be the string itself, not
 * its position in the array: an index is meaningless once options are reordered, and
 * `Woodev_Setting::get_validation_error()` (PHP) now validates a flat list strictly
 * against its values, not its keys (issue #387 — the two sides used to disagree, and
 * the index silently passed the server's enum check via numeric-string coercion).
 *
 * @param {Object|Array} options raw options from the schema.
 * @return {Array} normalized [{ value, label }] list.
 */
function normalizeOptions( options ) {
	if ( ! options ) {
		return [];
	}

	if ( Array.isArray( options ) ) {
		return options.map( ( option ) => ( option && 'object' === typeof option
			? { value: option.value, label: option.label }
			: { value: option, label: option } ) );
	}

	return Object.entries( options ).map( ( [ value, label ] ) => ( { value, label } ) );
}

/**
 * Resolves which control to render from controlType, then legacy inference.
 *
 * @param {Object} schema field schema slice.
 * @return {string} resolved control kind.
 */
export function resolveControl( schema ) {
	if ( schema.controlType ) {
		return schema.controlType;
	}

	if ( 'boolean' === schema.type ) {
		return 'toggle';
	}

	if ( schema.is_multi ) {
		return 'multiselect';
	}

	if ( schema.options && Object.keys( schema.options ).length ) {
		return 'select';
	}

	return 'text';
}

/**
 * Wraps a control with the shared field anatomy (label + tooltip + description +
 * disabled reason + error). `description` and `disabledReason` are both passed
 * through unconditionally — legitimate at once, rendered as separate notes by
 * `FieldRow` — the disabled reason only actually renders while `schema.disabled`.
 *
 * @param {Object}      schema  field schema slice.
 * @param {Object}      control rendered control element.
 * @param {string|null} error   validation error message, if any.
 * @return {Object} React element.
 */
function withAnatomy( schema, control, error ) {
	return createElement(
		FieldRow,
		{
			label: schema.name,
			required: schema.required && isRequirable( resolveControl( schema ) ),
			tooltip: schema.tooltip,
			description: schema.description,
			help: schema.help,
			disabledReason: schema.disabled ? schema.disabled_reason : null,
			disabled: !! schema.disabled,
			error,
		},
		withAction( schema, control )
	);
}

/**
 * Puts the field's own button beside its control (`schema.action`), when the surface can run it (`schema.runAction`).
 *
 * @param {Object} schema  field schema slice.
 * @param {Object} control rendered control element.
 * @return {Object} React element.
 */
function withAction( schema, control ) {
	if ( ! schema.action || ! schema.runAction ) {
		return control;
	}

	return createElement( FieldAction, { action: schema.action, run: schema.runAction, disabled: !! schema.disabled }, control );
}

/**
 * Field control component.
 *
 * Implements blur-first / live-clear validation (SP-3): an error is shown only
 * after the field has been blurred, or when the parent forces reveal via
 * `showErrors` (e.g. on Save). Once an error is visible it is re-evaluated on
 * every input change and cleared live as soon as the value becomes valid.
 * A server-supplied `schema.serverError` always takes precedence.
 *
 * Toggle, checkbox, and range controls are non-requirable and carry no error UI.
 *
 * @param {Object}   props              component props.
 * @param {Object}   props.schema       field schema slice.
 * @param {*}        props.value        current value.
 * @param {Function} props.onChange     change handler.
 * @param {boolean}  props.showErrors   when true, reveal errors without waiting for blur.
 * @param {boolean}  [props.hasEdit]    whether an explicit edit is staged (sensitive clear).
 * @param {Function} [props.onRevert]   drops a staged edit (enables the sensitive clear affordance).
 * @param {string}   [props.settingId] field id in the current section.
 * @param {Object}   [props.conditionValues] tab-wide effective values (settingId => value),
 *                                            the same map `show_if` visibility is computed
 *                                            from (App's own `conditionValues`) — reused here
 *                                            (issue #380) so a control can react to a SIBLING
 *                                            field's live, unsaved value; currently only the
 *                                            `location-picker` control reads it.
 * @param {string}   [props.providerMismatchBaseline] raw provider value loaded with the form;
 *                                                    makes mismatches that may be server-side
 *                                                    substitutions fail open.
 * @return {Object} React element.
 * @since 2.0.2
 */
export default function ControlField( { schema, value, onChange, showErrors, hasEdit, onRevert, conditionValues, conditionFields, settingId, providerMismatchBaseline } ) {
	// Must be called unconditionally before any early return (React hook rules).
	const [ touched, setTouched ] = useState( false );

	// A wp-config-backed secret is read-only and never editable here.
	if ( schema.constant_managed ) {
		return withAnatomy(
			schema,
			createElement(
				'div',
				{ className: 'woodev-field__constant' },
				createElement( 'code', null, schema.constant_name ),
				createElement(
					'span',
					{ className: 'woodev-field__constant-note' },
					' — задано в wp-config.php'
				)
			)
		);
	}

	// D11: a disabled control is rendered read-only (native `disabled`), never hidden or
	// silently ignoring input — its reason already reached us as `schema.disabled_reason`
	// (withAnatomy renders it separately from `schema.description`).
	// Computed before the sensitive branch below so SecretControl gets it too.
	const disabled = isFieldDisabled( schema, conditionValues || {}, conditionFields || {} );
	schema = { ...schema, disabled };

	// A sensitive value is masked: empty input + "saved" placeholder; typing a new
	// value replaces it on save (an untouched empty field is never sent). A stored
	// secret can also be explicitly wiped via SecretControl's clear affordance.
	if ( schema.sensitive ) {
		return withAnatomy(
			schema,
			createElement( SecretControl, {
				value: value ?? '',
				isSet: !! schema.is_set,
				savedPlaceholder: schema.saved_placeholder,
				clearLabel: schema.clear_label,
				ariaLabel: schema.aria_label,
				hasEdit,
				onRevert,
				onChange,
				disabled,
				invalid: !! schema.serverError,
			} ),
			// The server's refusal of a secret (a token it will not accept) is said under it; the client rules are not run here.
			schema.serverError
		);
	}

	const control = resolveControl( schema );

	// Blur-first: show error only after touch or when parent forces reveal on Save.
	// serverError (set by parent after REST rejection) always takes precedence.
	//
	// The `location-picker` mismatch check (issue #406) is layered onto the
	// SAME blur-first gate as validateField() itself — it is a save-blocking
	// error, not the picker's own ALWAYS-VISIBLE internal "STALE-RECORD
	// WARNING" (`location-picker-field.js`'s own `providerMismatch`, already
	// shown regardless of touch — showing this error unconditionally too
	// would just duplicate that banner).
	const error = schema.serverError || ( ( touched || showErrors )
		? ( validateField( schema, value, hasEdit )
			|| ( 'location-picker' === control
				? getProviderMismatchError( value ?? schema.value ?? '', ( conditionValues && conditionValues[ ACTIVE_PROVIDER_SETTING_ID ] ) || '', providerMismatchBaseline )
				: null ) )
		: null );
	const onBlur = () => setTouched( true );

	const suffix = schema.suffix || schema.unit || '';

	switch ( control ) {
		case 'toggle':
		case 'checkbox':
			// Toggle rows carry their own label/description meta beside the pill
			// (they don't go through withAnatomy/FieldRow) — the tooltip icon and
			// the disabled-reason note are reproduced here via the shared FieldTip
			// so a boolean setting gets the same affordances as any other control.
			return createElement(
				'div',
				{ className: 'woodev-field__toggle-row' + ( disabled ? ' is-disabled' : '' ) },
				createElement(
					'div',
					{ className: 'woodev-field__toggle-meta' },
					createElement(
						'div',
						{ className: 'woodev-field__toggle-label' },
						schema.name,
						createElement( FieldTip, { text: schema.tooltip } )
					),
					// RawHTML, matching FieldRow's own `description` rendering (issue #373) —
					// `schema.description` is always a hardcoded, developer-authored `__()`
					// string, never user data; see field-row.js's docblock for the full
					// justification. Without this, an `<a>` link in a boolean field's
					// description would render as escaped literal text.
					schema.description &&
						createElement(
							'div',
							{ className: 'woodev-field__toggle-desc' },
							createElement( RawHTML, null, schema.description )
						),
					createElement( HelpLink, { help: schema.help } ),
					// A line that belongs to the ON state alone (`description_on`): shown only while the toggle is on,
					// so it is said once under the toggle instead of under every field the toggle affects.
					value && schema.description_on &&
						createElement(
							'div',
							{ className: 'woodev-field__toggle-desc woodev-field__toggle-desc--on' },
							createElement( RawHTML, null, schema.description_on )
						),
					disabled && schema.disabled_reason &&
						createElement( 'div', { className: 'woodev-field__disabled-reason' }, schema.disabled_reason )
				),
				createElement( ToggleControl, {
					__nextHasNoMarginBottom: true,
					checked: !! value,
					disabled,
					onChange,
				} )
			);

		case 'boxes-table':
			return createElement( 'div', { className: 'woodev-boxes-field' }, withAnatomy( schema, createElement( BoxesTable, {
				value: value ?? schema.value ?? '', onChange, disabled,
				dimensionFactor: schema.dimension_factor, weightFactor: schema.weight_factor,
			} ), error ) );

		case 'records-table':
			// The consumer's server-side row check comes back as `schema.serverError`, shown under the table.
			// The wrapper lets the settings page give the table the card's width instead of the 425px control column.
			return createElement( 'div', { className: 'woodev-records-field' }, withAnatomy( schema, createElement( RecordsTable, {
				value: value ?? schema.value ?? '', onChange: ( next ) => { setTouched( true ); onChange( next ); }, disabled,
				columns: schema.columns || [], name: settingId || 'records', country: schema.country || '',
				addLabel: schema.add_label, emptyText: schema.empty_text,
			} ), error ) );

		case 'search-select':
			return withAnatomy( schema, createElement( SearchSelectField, {
				value: value ?? schema.value ?? '', savedValue: schema.value, valueLabel: schema.value_label,
				searchUrl: schema.search_url, nonce: ( window.woodevSettings || {} ).nonce, disabled,
				onChange: ( next ) => { setTouched( true ); onChange( next ); },
			} ), error );

		case 'select':
			// WC-style dropdown with search (zam.6): trigger button + popover list.
			return withAnatomy(
				schema,
				createElement( SelectField, {
					value: value ?? schema.value ?? '',
					options: normalizeOptions( schema.options ),
					disabled,
					onChange: ( next ) => { setTouched( true ); onChange( next ?? '' ); },
				} ),
				error
			);

		case 'location-picker':
			// Admin default-locality picker (#376): debounced async search over
			// the active Location_Provider, never the plain text/select fallback
			// resolveControl() would otherwise infer for a bare `string` setting.
			// `provider` (#380) is the LIVE, unsaved `active_provider` select
			// value (via `conditionValues` — the same tab-wide map `show_if`
			// visibility already reuses), not the persisted one `schema.country`
			// itself is resolved from — see LocationPickerField's own docblock
			// for why the picker must follow the select immediately rather than
			// only after Save.
			return withAnatomy(
				schema,
				createElement( LocationPickerField, {
					value: value ?? schema.value ?? '',
					country: schema.country || '',
					provider: ( conditionValues && conditionValues[ ACTIVE_PROVIDER_SETTING_ID ] ) || '',
					disabled,
					onChange: ( next ) => { setTouched( true ); onChange( next ?? '' ); },
				} ),
				error
			);

		case 'radio':
			// Self-contained: label + description above a bordered option-group.
			return withAnatomy(
				schema,
				createElement(
					'div',
					{ className: 'woodev-field__option-group' },
					createElement( RadioControl, {
						selected: value ?? schema.value ?? '',
						options: normalizeOptions( schema.options ),
						disabled,
						onChange: ( next ) => { setTouched( true ); onChange( next ); },
					} )
				),
				error
			);

		case 'range':
			return withAnatomy(
				schema,
				createElement(
					'div',
					{ className: 'woodev-field__range-row' },
					createElement( RangeControl, {
						__nextHasNoMarginBottom: true,
						__next40pxDefaultSize: true,
						value: Number( value ?? schema.value ?? 0 ),
						min: schema.min ?? 0,
						max: schema.max ?? 100,
						step: schema.step ?? 1,
						disabled,
						onChange,
					} ),
					suffix &&
						createElement( 'span', { className: 'woodev-field__suffix' }, suffix )
				)
			);

		case 'textarea':
			return withAnatomy(
				schema,
				createElement( TextareaControl, {
					__nextHasNoMarginBottom: true,
					__next40pxDefaultSize: true,
					value: value ?? '',
					rows: schema.rows ?? undefined,
					placeholder: schema.placeholder || '',
					disabled,
					onChange,
					onBlur,
				} ),
				error
			);

		case 'richtext':
			return withAnatomy(
				schema,
				createElement( WizardRichText, {
					value: value ?? '',
					disabled,
					onChange,
				} ),
				error
			);

		case 'multiselect': {
			// Same WC-style dropdown as select, but multiple values (zam.9).
			const raw = value ?? schema.value;
			const current = Array.isArray( raw ) ? raw : ( raw ? [ raw ] : [] );

			return withAnatomy(
				schema,
				createElement( SelectField, {
					value: current,
					options: normalizeOptions( schema.options ),
					multi: true,
					disabled,
					onChange: ( next ) => { setTouched( true ); onChange( next ); },
				} ),
				error
			);
		}

		case 'color':
			return withAnatomy(
				schema,
				createElement( ColorControl, {
					value: value ?? schema.value ?? '',
					optional: ! schema.required,
					disabled,
					onChange,
				} ),
				error
			);

		case 'password':
			return withAnatomy(
				schema,
				createElement( PasswordControl, { value, disabled, onChange, ariaLabel: schema.aria_label, invalid: !! error } ),
				error
			);

		case 'email':
		case 'url':
		case 'tel':
		case 'number':
		case 'date':
		case 'text':
		default: {
			const type = [ 'email', 'url', 'tel', 'number', 'date' ].includes( control ) ? control : 'text';
			// Opt-in per field (`native_bounds`): only then do min / max / step reach the DOM input, so the
			// browser itself refuses an out-of-range number. Every other number field renders as before.
			const nativeBounds = 'number' === control && true === schema.native_bounds
				? Object.fromEntries(
					[ 'min', 'max', 'step' ]
						.filter( ( key ) => schema[ key ] !== undefined && schema[ key ] !== null )
						.map( ( key ) => [ key, schema[ key ] ] )
				)
				: {};
			const input = createElement( TextControl, {
				...nativeBounds,
				__nextHasNoMarginBottom: true,
				__next40pxDefaultSize: true,
				type,
				value: value ?? '',
				placeholder: schema.placeholder || '',
				disabled,
				onChange,
				onBlur,
				'aria-invalid': !! error,
				// A caller that draws no visible label (the settings fields table) names the input here.
				'aria-label': schema.aria_label || undefined,
			} );

			return withAnatomy(
				schema,
				suffix
					? createElement(
						'div',
						{ className: 'woodev-field__input-row' },
						input,
						createElement( 'span', { className: 'woodev-field__suffix' }, suffix )
					)
					: input,
				error
			);
		}
	}
}
