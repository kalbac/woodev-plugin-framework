/**
 * Settings page root — provider folder-tabs over the aggregated schema, with
 * per-provider section sub-tabs and per-provider save.
 *
 * Rebuilt on the UI-kit (TabsNav + Card + FieldRow). Authored in JSX
 * (automatic runtime — WP 6.6+).
 *
 * @package woodev-plugin-framework
 */

import { useState, useEffect, useRef } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { dispatch, useSelect } from '@wordpress/data';
import { store as noticesStore } from '@wordpress/notices';
import { Button, Notice, Spinner, Card, CardBody, SnackbarList } from '@wordpress/components';
import { fetchSchema, saveTab, testConnection } from './rest';
import { setBootstrap } from './bootstrap';
import { validateFields, isFieldVisible, isFieldDisabled } from '../components/validate';
import { getProviderMismatchError } from '../components/location-picker-field';
import { ACTIVE_PROVIDER_SETTING_ID } from '../components/control-field';
import TabsNav from '../components/tabs-nav';
import SectionView from './section-view';
import AccountsView, { isAccountsTab } from './accounts-view';
import StackedView, { isStackedTab } from './stacked-view';
import TabDescription from './tab-description';

/**
 * Whether a staged value is still the one that was submitted (scalars by identity,
 * arrays/objects by content — a control may hand back an equal copy).
 *
 * @param {*} a staged value now.
 * @param {*} b value captured when Save was pressed.
 * @return {boolean} true when nothing changed since.
 */
function isSameValue( a, b ) {
	return a === b || JSON.stringify( a ) === JSON.stringify( b );
}

/**
 * Builds the REST save payload from staged edits, dropping any field whose current
 * schema says `disabled: true` — a disabled field is rendered read-only (D11) and
 * must never leave the browser on save, even if it is still staged as an edit from
 * before it became disabled (e.g. a store setting changed underneath it).
 *
 * @since 2.0.2
 * @param {Object} fields the tab's merged field schema map (settingId => schema slice).
 * @param {Object} edits  staged edits for this tab (settingId => value).
 * @return {Object} `edits` with any disabled-field keys removed.
 */
export function buildSavePayload( fields, edits, values, conditionFields = fields ) {
	const effective = values || Object.fromEntries( Object.entries( fields ).map( ( [ id, field ] ) => [ id, edits[ id ] ?? field.value ] ) );
	const payload = {};
	Object.keys( edits ).forEach( ( id ) => {
		if ( fields[ id ] && isFieldDisabled( fields[ id ], effective, conditionFields ) ) {
			return;
		}
		payload[ id ] = edits[ id ];
	} );
	return payload;
}

/**
 * Fields eligible for client-side validation: visible AND not disabled. A disabled
 * field is excluded from the save payload (see `buildSavePayload`), so a stale or
 * now-invalid value stored under it (e.g. `country_field: 'hide'` after the store
 * started shipping to several countries) must never block Save for the rest of the
 * tab (D11).
 *
 * @since 2.0.2
 * @param {Object} fields the tab's merged field schema map (settingId => schema slice).
 * @param {Object} values current effective values (settingId => value).
 * @return {Object} the subset of `fields` eligible for validation.
 */
export function validatableFields( fields, values, conditionFields = fields ) {
	const out = {};
	Object.keys( fields ).forEach( ( id ) => {
		if ( isFieldVisible( fields[ id ], values, conditionFields ) && ! isFieldDisabled( fields[ id ], values, conditionFields ) ) {
			out[ id ] = fields[ id ];
		}
	} );
	return out;
}

/**
 * Gets client-side provider-mismatch errors that are safe to use as a Save
 * disablement. A mismatch is only proven locally when the fixed record belongs
 * to the raw provider value that loaded with this form; otherwise the server's
 * provider fallback/filter resolution remains the authority and Save fails open.
 *
 * @since 2.0.2
 * @param {Object} fields current tab field schemas.
 * @param {Object} values current effective form values.
 * @return {Object} location-picker setting ids mapped to mismatch errors.
 */
export function getBlockingProviderMismatchErrors( fields, values ) {
	const errors = {};
	const visibleFields = validatableFields( fields, values );
	const persistedProviderId = ( fields[ ACTIVE_PROVIDER_SETTING_ID ] && fields[ ACTIVE_PROVIDER_SETTING_ID ].value ) || '';
	const providerId = values[ ACTIVE_PROVIDER_SETTING_ID ] || '';

	Object.keys( visibleFields ).forEach( ( id ) => {
		if ( 'location-picker' !== visibleFields[ id ].controlType ) {
			return;
		}
		const mismatch = getProviderMismatchError( values[ id ], providerId, persistedProviderId );
		if ( mismatch ) {
			errors[ id ] = mismatch;
		}
	} );

	return errors;
}

/**
 * Whether a proven fixed-locality/provider mismatch should disable Save now.
 *
 * @since 2.0.2
 * @param {Object} fields current tab field schemas.
 * @param {Object} values current effective form values.
 * @return {boolean} whether Save must be disabled before a REST request.
 */
export function hasBlockingProviderMismatch( fields, values ) {
	return Object.keys( getBlockingProviderMismatchErrors( fields, values ) ).length > 0;
}

/**
 * Whether a section shows «Сохранить»: only when it owns something to save. A tools block and a section made of
 * nothing but actions (a grouped «Подключить вебхуки» card, say) have no field, so the button would be dead weight.
 * A connection block keeps its button as before — its credential fields are saved through it, and a block with
 * none is unchanged by this rule.
 *
 * @since 2.0.2
 * @param {Object} section the section schema.
 * @return {boolean} whether the Save button renders.
 */
export function sectionHasSaveButton( section ) {
	if ( section.is_tools ) {
		return false;
	}

	return !! section.is_connection || Object.keys( section.fields || {} ).length > 0;
}

/**
 * The accounts a save has left with no stored connection status: the saved block's own account and any account the save added.
 * A switched-off account is not checked — it makes no requests.
 *
 * @since 2.1.28
 * @param {Object} before         the tab as it was when Save was pressed.
 * @param {Object} after          the tab read again after the save.
 * @param {string} savedSectionId the saved section.
 * @return {Object[]} the sections to check.
 */
export function accountsToCheck( before, after, savedSectionId ) {
	const known = new Set( ( before.sections || [] ).map( ( section ) => section.id ) );

	return ( after.sections || [] ).filter(
		( section ) =>
			!! section.card &&
			! section.card.new &&
			section.card.enabled &&
			section.supports_test &&
			! section.status &&
			( section.id === savedSectionId || ! known.has( section.id ) )
	);
}

/**
 * The tabs with one field's list of options replaced — the answer of a field's own button. Staged edits live beside the
 * schema, so they are untouched.
 *
 * @since 2.1.38
 * @param {Object[]} tabs      the tab schemas.
 * @param {string}   tabId     the tab the field belongs to.
 * @param {string}   settingId the field.
 * @param {Object[]} options   the new [{ value, label }] list.
 * @return {Object[]} new tabs; the input is not changed.
 */
export function withFieldOptions( tabs, tabId, settingId, options ) {
	const patchSection = ( section ) => {
		const field = ( section.fields || {} )[ settingId ];
		return field ? { ...section, fields: { ...section.fields, [ settingId ]: { ...field, options } } } : section;
	};

	return tabs.map( ( tab ) => ( tab.id === tabId ? { ...tab, sections: tab.sections.map( patchSection ) } : tab ) );
}

/**
 * The settings body.
 *
 * Mounted by `index.js` on Woodev → Настройки with no props. Embedded in a marketplace plugin's own page it receives
 * `bootstrap` ({@see ./embedded-view.js}): the `placement` (the plugin whose providers it lists), the REST root and the
 * nonce.
 *
 * @param {Object}  props
 * @param {?Object} props.bootstrap `{ placement, restRoot, nonce }` of the embedding page; null on the Woodev page.
 */
export default function App( { bootstrap = null } ) {
	const [ tabs, setTabs ] = useState( null );
	const [ loadError, setLoadError ] = useState( '' );
	const [ edits, setEdits ] = useState( {} ); // { providerId: { settingId: value } }
	const [ saving, setSaving ] = useState( '' );
	const [ saved, setSaved ] = useState( '' );
	const [ saveError, setSaveError ] = useState( '' );
	const [ showErrors, setShowErrors ] = useState( {} ); // { providerId: bool }
	const [ fieldErrors, setFieldErrors ] = useState( {} ); // { providerId: { settingId: message } }
	const [ errorRevealGen, setErrorRevealGen ] = useState( 0 );
	const [ noticeSection, setNoticeSection ] = useState( '' ); // section whose save the inline notices report (stacked tabs).
	const [ checking, setChecking ] = useState( [] ); // `tab:section` of every connection check a save has started and not heard from.
	// A body embedded in a marketplace plugin's own page gets `bootstrap`; the Woodev page (delivery and payment plugins) gets none.
	// The marketplace look (wider label column, visible switch explanations, a Save that reads as a button at rest) hangs on this.
	const isMarketplace = !! ( bootstrap && bootstrap.placement );

	// Native WP snackbar notices (created on save via the notices store).
	const snackbars = useSelect(
		( select ) => select( noticesStore ).getNotices().filter( ( n ) => 'snackbar' === n.type ),
		[]
	);

	// One snackbar per block (`tab:section`). Every save used to create a notice with a fresh generated id, so each one
	// stacked under the last. Now a save removes the snackbar its block's previous save left, then adds its own. The new
	// notice has a new id, so the snackbar remounts and its dismiss timer starts again; the close button and the timer
	// still remove it as before.
	const blockSnackbarIds = useRef( {} ); // { blockKey: id of the snackbar that block's last save left }
	const snackbarSeq = useRef( 0 );
	const showBlockSnackbar = ( blockKey, status, message ) => {
		const notices = dispatch( noticesStore );
		if ( blockSnackbarIds.current[ blockKey ] ) {
			notices.removeNotice( blockSnackbarIds.current[ blockKey ] );
		}
		const id = `woodev-settings-notice-${ ++snackbarSeq.current }`;
		blockSnackbarIds.current[ blockKey ] = id;
		notices[ 'error' === status ? 'createErrorNotice' : 'createSuccessNotice' ]( message, { type: 'snackbar', id } );
	};

	useEffect( () => {
		// The REST client reads its root, nonce and placement from one place; register the embedding page's before the
		// first request, and forget them when the body goes away.
		setBootstrap( bootstrap );
		fetchSchema()
			.then( ( res ) => setTabs( ( res && res.tabs ) || [] ) )
			.catch( () =>
				setLoadError( __( 'Не удалось загрузить настройки.', 'woodev-plugin-framework' ) )
			);

		return () => setBootstrap( null );
	}, [] ); // eslint-disable-line react-hooks/exhaustive-deps -- the embedding view remounts the body (key) when the bootstrap changes.

	useEffect( () => {
		if ( ! errorRevealGen ) {
			return;
		}
		const el = document.querySelector( '.woodev-settings .woodev-field--error' );
		if ( el ) {
			el.scrollIntoView( { behavior: 'smooth', block: 'center' } );
			const control = el.querySelector( 'input, textarea, button' );
			if ( control ) {
				control.focus( { preventScroll: true } );
			}
		}
	}, [ errorRevealGen ] );

	if ( loadError ) {
		return (
			<Notice status="error" isDismissible={ false }>
				{ loadError }
			</Notice>
		);
	}

	if ( null === tabs ) {
		return (
			<div className="woodev-settings__loading">
				<Spinner />
				<span>{ __( 'Загрузка…', 'woodev-plugin-framework' ) }</span>
			</div>
		);
	}

	if ( 0 === tabs.length ) {
		return (
			<Notice status="info" isDismissible={ false }>
				{ __( 'Нет доступных настроек.', 'woodev-plugin-framework' ) }
			</Notice>
		);
	}

	const onFieldChange = ( providerId, settingId, value ) => {
		setSaved( '' );
		setFieldErrors( ( prev ) => {
			const tabErrs = { ...( prev[ providerId ] || {} ) };
			delete tabErrs[ settingId ];
			return { ...prev, [ providerId ]: tabErrs };
		} );
		setEdits( ( prev ) => ( {
			...prev,
			[ providerId ]: { ...( prev[ providerId ] || {} ), [ settingId ]: value },
		} ) );
	};

	// Drops a single staged edit, restoring the field's untouched (persisted)
	// value — used to cancel a pending sensitive-secret wipe without touching the
	// rest of the tab's edits.
	const onFieldRevert = ( providerId, settingId ) => {
		setSaved( '' );
		setFieldErrors( ( prev ) => {
			const tabErrs = { ...( prev[ providerId ] || {} ) };
			delete tabErrs[ settingId ];
			return { ...prev, [ providerId ]: tabErrs };
		} );
		setEdits( ( prev ) => {
			const tabEdits = { ...( prev[ providerId ] || {} ) };
			delete tabEdits[ settingId ];
			return { ...prev, [ providerId ]: tabEdits };
		} );
	};

	// #515: `edits[providerId]` stays a flat, tab-wide map (see the
	// react-missing-key-state-bleed-across-tabs gotcha), but a save must only
	// touch the CURRENTLY OPEN section's own settings — a sibling section's
	// staged-but-unsaved edits must neither block/pass this section's
	// validation nor reach the REST payload, and must survive this save.
	const onSave = ( providerId, tab, section ) => {
		const providerEdits = edits[ providerId ] || {};
		const sectionFields = section.fields || {};
		const sectionFieldIds = Object.keys( sectionFields );

		const sectionEdits = {};
		sectionFieldIds.forEach( ( id ) => {
			if ( Object.prototype.hasOwnProperty.call( providerEdits, id ) ) {
				sectionEdits[ id ] = providerEdits[ id ];
			}
		} );

		const effectiveValues = {};
		const tabFieldSchemas = {};
		( tab.sections || [] ).forEach( ( s ) => {
			Object.entries( s.fields || {} ).forEach( ( [ id, field ] ) => {
				effectiveValues[ id ] = providerEdits[ id ] ?? field.value;
				if ( ! s.is_connection ) {
					tabFieldSchemas[ id ] = field;
				}
			} );
		} );
		let payload = buildSavePayload( sectionFields, sectionEdits, effectiveValues, tabFieldSchemas );

		// SP-2: a connection section's credential fields skip client-side field
		// validation and the provider-mismatch check entirely (unchanged from
		// before this fix) — the difference now is only that the SAVE ITSELF is
		// scoped to this one section rather than the whole tab.
		if ( ! section.is_connection ) {
			// Tab-wide effective values (excluding connection sections, same as
			// before) so a cross-section `show_if` still resolves correctly even
			// though only this section's fields are being validated/saved.
			const allFields = tabFieldSchemas;
			const merged = {};
			Object.keys( allFields ).forEach( ( id ) => {
				merged[ id ] = providerEdits[ id ] ?? allFields[ id ].value;
			} );

			const visibleFields = validatableFields( sectionFields, merged, allFields );

			const clientErrors = validateFields( visibleFields, merged, sectionEdits );

			// Issue #406: a FIXED default-locality record from a different provider
			// than the one THIS save visibly switched away from must block Save. The
			// exact server resolver can apply a fallback or public filter, so unknown
			// raw-id states deliberately fall through to its authoritative check.
			// `visibleFields` already excludes a `default_locality_record` hidden by
			// `show_if` (policy switched to `off` in this same save), so the rule
			// lifts itself the same way it does server-side.
			Object.assign( clientErrors, getBlockingProviderMismatchErrors( sectionFields, merged ) );

			if ( Object.keys( clientErrors ).length > 0 ) {
				setShowErrors( ( p ) => ( { ...p, [ providerId ]: true } ) );
				setFieldErrors( ( p ) => ( { ...p, [ providerId ]: {} } ) ); // clear stale server errors before revealing fresh client errors
				setErrorRevealGen( ( g ) => g + 1 );
				dispatch( noticesStore ).createErrorNotice(
					__( 'Проверьте правильность заполнения полей.', 'woodev-plugin-framework' ),
					{ type: 'snackbar', id: 'woodev-settings-validate' }
				);
				return; // block REST — reveal fresh client errors only
			}

			payload = buildSavePayload( sectionFields, sectionEdits, merged, allFields );
		}

		setSaving( providerId );
		setNoticeSection( section.id );
		setSaveError( '' );
		setSaved( '' );
		setFieldErrors( ( p ) => ( { ...p, [ providerId ]: {} } ) );

		saveTab( providerId, payload )
			.then( () => {
				setSaving( '' );
				setSaved( providerId );
				setShowErrors( ( p ) => ( { ...p, [ providerId ]: false } ) );

				// Also surface a native WP (snackbar) notice, not just the inline one.
				showBlockSnackbar(
					`${ providerId }:${ section.id }`,
					'success',
					__( 'Настройки сохранены.', 'woodev-plugin-framework' )
				);

				// Best-effort re-fetch so the UI reflects persisted (coerced) values.
				// A refresh failure must NOT be reported as a save failure. Clear only
				// THIS SECTION's local edits once the refresh lands — a sibling
				// section's still-pending edits must survive this save (#515).
				fetchSchema()
					.then( ( res ) => {
						if ( res && res.tabs ) {
							setTabs( res.tabs );
							const saved = res.tabs.find( ( other ) => other.id === providerId );
							if ( saved ) {
								checkAccounts( providerId, accountsToCheck( tab, saved, section.id ) );
							}
						}
						// #1326: drop only the values that were SUBMITTED. An edit typed
						// while the save/refetch was pending differs from the snapshot and
						// stays staged instead of being silently discarded.
						setEdits( ( prev ) => {
							const tabEdits = { ...( prev[ providerId ] || {} ) };
							Object.keys( sectionEdits ).forEach( ( id ) => {
								if ( Object.prototype.hasOwnProperty.call( tabEdits, id ) && isSameValue( tabEdits[ id ], sectionEdits[ id ] ) ) {
									delete tabEdits[ id ];
								}
							} );
							return { ...prev, [ providerId ]: tabEdits };
						} );
					} )
					.catch( () => {} );
			} )
			.catch( ( err ) => {
				setSaving( '' );
				const map = err && err.data && err.data.errors ? err.data.errors : null;
				if ( map ) {
					setFieldErrors( ( p ) => ( { ...p, [ providerId ]: map } ) );
					setShowErrors( ( p ) => ( { ...p, [ providerId ]: true } ) );
					setErrorRevealGen( ( g ) => g + 1 );
				}
				const message = ( err && err.message ) ||
					__( 'Не удалось сохранить настройки.', 'woodev-plugin-framework' );
				setSaveError( message );
				showBlockSnackbar( `${ providerId }:${ section.id }`, 'error', message );
			} );
	};

	// The cards changed on the server (an account is gone or being deleted, a connection was checked): read them again.
	const refreshTabs = () =>
		fetchSchema()
			.then( ( res ) => {
				if ( res && res.tabs ) {
					setTabs( res.tabs );
				}
			} )
			.catch( () => {} );

	// A saved account that nothing has checked yet is checked at once, so its card never says «not checked» after «Сохранить».
	// The check sends no values: the server tests what it has just stored, and stores what it hears.
	const checkAccounts = ( providerId, sections ) => {
		sections.forEach( ( section ) => {
			const key = `${ providerId }:${ section.id }`;
			setChecking( ( prev ) => [ ...prev, key ] );

			testConnection( providerId, section.id, {} )
				.catch( ( err ) =>
					showBlockSnackbar( `check:${ key }`, 'error', ( err && err.message ) || __( 'Ошибка проверки.', 'woodev-plugin-framework' ) )
				)
				.then( refreshTabs )
				.then( () => setChecking( ( prev ) => prev.filter( ( other ) => other !== key ) ) );
		} );
	};

	// An account card's on/off switch saves at once, on its own: the staged edits of the open forms are neither sent nor lost.
	// A staged value of this very field is dropped, because the click is the newer word. Rejects after saying why.
	const onToggleAccount = ( tab, section, enabled ) => {
		const field = section.card.enabled_field;

		onFieldRevert( tab.id, field );

		return saveTab( tab.id, { [ field ]: enabled } )
			.then( () => {
				showBlockSnackbar(
					`${ tab.id }:${ section.id }`,
					'success',
					enabled
						? __( 'Аккаунт включён.', 'woodev-plugin-framework' )
						: __( 'Аккаунт выключен.', 'woodev-plugin-framework' )
				);
				return fetchSchema();
			} )
			.then( ( res ) => {
				if ( res && res.tabs ) {
					setTabs( res.tabs );
					const switched = res.tabs.find( ( other ) => other.id === tab.id );
					if ( enabled && switched ) {
						checkAccounts( tab.id, accountsToCheck( tab, switched, section.id ) );
					}
				}
			} )
			.catch( ( err ) => {
				showBlockSnackbar(
					`${ tab.id }:${ section.id }`,
					'error',
					( err && err.message ) || __( 'Не удалось сохранить настройки.', 'woodev-plugin-framework' )
				);
				throw err;
			} );
	};

	// `heading` ({ title, subtitle }) comes only from a stacked tab: the title opens the card, as its first child.
	const renderSection = ( tab, sectionId, heading ) => {
		const section = tab.sections.find( ( s ) => s.id === sectionId ) || tab.sections[ 0 ];
		if ( ! section ) {
			return null;
		}

		const values = edits[ tab.id ] || {};
		// #515: Save must reflect edits of the OPEN SECTION only — a sibling
		// section's staged edits must not enable (or count towards) this button.
		const hasChanges = Object.keys( section.fields || {} ).some( ( id ) =>
			Object.prototype.hasOwnProperty.call( values, id )
		);

		// Provider-wide effective values so a field can react to a controller in
		// any section of this tab (live reactivity still only within the open section).
		const conditionValues = {};
		( tab.sections || [] ).forEach( ( s ) => {
			Object.keys( s.fields || {} ).forEach( ( id ) => {
				conditionValues[ id ] = values[ id ] ?? s.fields[ id ].value;
			} );
		} );

		const tabFields = {};
		( tab.sections || [] ).forEach( ( s ) => {
			Object.assign( tabFields, s.fields || {} );
		} );
		const hasProviderMismatch = hasBlockingProviderMismatch( tabFields, conditionValues );

		// Stacked sections each have a card: the inline result belongs to the one that was saved.
		const showNotices = ! isStackedTab( tab ) || noticeSection === section.id;
		// Every stacked section shares the tab's save state; only the section being saved spins.
		const isSavingThis = saving === tab.id && ( ! isStackedTab( tab ) || noticeSection === section.id );

		return (
			<Card className="woodev-settings__card">
				<CardBody>
					{ heading && (
						<h3 className="woodev-settings__card-title">
							{ heading.title }
							{ heading.subtitle && <span className="woodev-settings__card-subtitle">{ heading.subtitle }</span> }
						</h3>
					) }
					{ showNotices && saveError && '' === saving && (
						<Notice status="error" onRemove={ () => setSaveError( '' ) }>
							{ saveError }
						</Notice>
					) }
					{ showNotices && saved === tab.id && (
						<Notice
							status="success"
							isDismissible={ true }
							onRemove={ () => setSaved( '' ) }
						>
							{ __( 'Настройки сохранены.', 'woodev-plugin-framework' ) }
						</Notice>
					) }
					<SectionView
						key={ `${ tab.id }:${ section.id }` }
						providerId={ tab.id }
						section={ section }
						tabFields={ tabFields }
						values={ values }
						conditionValues={ conditionValues }
						onFieldChange={ ( settingId, value ) =>
							onFieldChange( tab.id, settingId, value )
						}
						onFieldRevert={ ( settingId ) =>
							onFieldRevert( tab.id, settingId )
						}
						onFieldOptions={ ( settingId, options ) =>
							setTabs( ( prev ) => withFieldOptions( prev, tab.id, settingId, options ) )
						}
						showErrors={ !! showErrors[ tab.id ] }
						serverErrors={ fieldErrors[ tab.id ] || {} }
						checking={ checking.includes( `${ tab.id }:${ section.id }` ) }
						onTested={ section.card ? refreshTabs : undefined }
					/>
					{ sectionHasSaveButton( section ) && (
						<div className="woodev-settings__actions">
							<Button
								// Marketplace screens: a button with nothing to save is the neutral secondary one (WordPress's faded blue
								// primary read as broken), and a grey line beside it says why it waits; it turns primary on the first change.
								variant={ isMarketplace && ! hasChanges && ! isSavingThis ? 'secondary' : 'primary' }
								className={ isMarketplace && ! hasChanges ? 'woodev-settings__save is-idle' : undefined }
								isBusy={ isSavingThis }
								disabled={ saving === tab.id || ! hasChanges || hasProviderMismatch }
								onClick={ () => onSave( tab.id, tab, section ) }
							>
								{ __( 'Сохранить', 'woodev-plugin-framework' ) }
							</Button>
							{ isMarketplace && ! hasChanges && saving !== tab.id && (
								<span className="woodev-settings__no-changes">{ __( 'Нет изменений', 'woodev-plugin-framework' ) }</span>
							) }
						</div>
					) }
				</CardBody>
			</Card>
		);
	};

	return (
		<div className={ 'woodev-settings' + ( isMarketplace ? ' woodev-settings--marketplace' : '' ) }>
			<TabsNav
				tabs={ tabs }
				renderSection={ ( tab, sectionId ) =>
					isAccountsTab( tab ) ? (
						<AccountsView
							tab={ tab }
							renderSection={ renderSection }
							onAccountsChanged={ refreshTabs }
							onToggleEnabled={ ( section, enabled ) => onToggleAccount( tab, section, enabled ) }
							checkingIds={ ( tab.sections || [] ).map( ( section ) => section.id ).filter( ( id ) => checking.includes( `${ tab.id }:${ id }` ) ) }
						/>
					) : isStackedTab( tab ) ? (
						<StackedView tab={ tab } renderSection={ renderSection } />
					) : (
						<>
							<TabDescription tab={ tab } />
							{ renderSection( tab, sectionId ) }
						</>
					)
				}
				onTabChange={ () => {
					setSaveError( '' );
					setSaved( '' );
				} }
			/>
			{ /* A marketplace page is a wc-admin page, which shows the notices store's snackbars itself: a list of ours would
			     show every one of them twice. */ }
			{ ! isMarketplace && (
				<SnackbarList
					className="woodev-settings__snackbars"
					notices={ snackbars }
					onRemove={ ( id ) => dispatch( noticesStore ).removeNotice( id ) }
				/>
			) }
		</div>
	);
}
