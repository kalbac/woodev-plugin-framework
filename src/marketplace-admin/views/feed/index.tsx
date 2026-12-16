/**
 * The local autoload page. Like Delivery Orders, the history uses WooCommerce's
 * TableCard and the shared records pager in its footer.
 *
 * @package woodev-plugin-framework
 */

import './style.scss';
import apiFetch from '@wordpress/api-fetch';
import { Button, Card, CardBody, CardHeader, Notice, SelectControl } from '@wordpress/components';
import { createPortal, useEffect, useRef, useState } from '@wordpress/element';
import { addFilter } from '@wordpress/hooks';
import { Pager, useFooterSlot } from '../../../admin-records/pager';
import { EmptyCard, ErrorState, LoadingState } from '../../../admin-records/states';
import { getNavigate, getTableCard } from '../../../admin-records/wc-runtime';
import CopyField from '../../../settings-page/copy-field';
import { WoodevDialog } from '../../../components/woodev-dialog';
import { PAGE_VIEW_FILTER } from '../../page-view';
import type { ManifestPage, PageView, PageViewProps } from '../../types';

interface FetchRow {
	time: string;
	agent: string;
	code: number;
	bytes: number;
}

interface HeldFile {
	candidate_id: string;
	previous_count: number;
	candidate_count: number;
	removed: number;
}

interface Confirmation {
	action: 'release' | 'load-now';
	revision: string;
	title: string;
	prompt: string;
	hold?: HeldFile;
}

interface FeedState {
	canRelease: boolean;
	releaseDisabled: boolean;
	loadNow?: string | null;
	account: string | null;
	accounts: { value: string; label: string }[];
	file: { url: string; built_at: string; error: string; frozen: boolean; hold: HeldFile | null; fetches: FetchRow[] } | null;
	local: {
		profile?: string;
		schedule?: string[];
		last_load?: string;
		reconciliation?: { article: string; status: string }[];
	};
	closures: string[];
	messages: Record< string, string >;
}

type Result = { data: FeedState } | { error: string };
const PAGE_SIZES = [ 10, 25 ];

function Downloads( { data, query }: { data: FeedState; query: PageViewProps[ 'query' ] } ) {
	const m = data.messages;
	const fetches = data.file?.fetches ?? [];
	const host = useRef< HTMLDivElement >( null );
	const footer = useFooterSlot( host );
	const TableCard = getTableCard();
	const size = Number( query.per_page ) === 25 ? 25 : 10;
	const page = Math.max( 1, Math.min( parseInt( query.paged, 10 ) || 1, Math.ceil( fetches.length / size ) ) );
	const keys = [ 'time', 'agent', 'code', 'bytes' ] as const;
	const changePage = ( next: number ) => getNavigate()?.( { paged: String( next ) } );
	const changeSize = ( next: string | number ) => getNavigate()?.( { per_page: String( next ), paged: undefined } );

	if ( fetches.length === 0 ) {
		return <EmptyCard title={ m.downloads } actions={ null } text={ m.noDownloads } />;
	}

	if ( ! TableCard ) {
		return null;
	}

	return (
		<div ref={ host }>
			<TableCard
				className="woodev-records__table"
				title={ m.downloads }
				headers={ keys.map( ( key ) => ( { key, label: m[ key ], isNumeric: key === 'code' || key === 'bytes' } ) ) }
				rows={ fetches.slice( ( page - 1 ) * size, page * size ).map( ( row ) =>
					keys.map( ( key ) => ( { display: row[ key ], value: row[ key ] } ) )
				) }
				rowKey={ ( _row, index ) => String( ( page - 1 ) * size + index ) }
				rowHeader={ 0 }
				isLoading={ false }
				rowsPerPage={ size }
				totalRows={ fetches.length }
				query={ { paged: String( page ), per_page: size } }
				showMenu={ false }
				onSort={ () => undefined }
				onPageChange={ changePage }
				onQueryChange={ ( param ) => param === 'per_page' ? changeSize : () => undefined }
			/>
			{ footer && createPortal(
				<Pager
					page={ page }
					perPage={ size }
					total={ fetches.length }
					sizes={ PAGE_SIZES }
					sizeLabel={ m.perPage }
					messages={ m }
					onPage={ changePage }
					onPerPage={ changeSize }
				/>,
				footer
			) }
		</div>
	);
}

function HoldCounts( { hold, messages: m }: { hold: HeldFile; messages: FeedState[ 'messages' ] } ) {
	return (
		<dl className="woodev-feed__counts">
			<dt>{ m.previous }</dt><dd>{ hold.previous_count }</dd>
			<dt>{ m.candidate }</dt><dd>{ hold.candidate_count }</dd>
			<dt>{ m.removed }</dt><dd>{ hold.removed }</dd>
		</dl>
	);
}

function FileSummary( { data, onConfirm }: { data: FeedState; onConfirm: ( confirmation: Confirmation ) => void } ) {
	const { file, local, closures, messages: m } = data;
	if ( ! file ) {
		return null;
	}

	return (
		<Card>
			<CardHeader><h2 className="woodev-records__empty-title">{ m.file }</h2></CardHeader>
			<CardBody>
				<div className="woodev-feed__summary">
					<div>
						<p><strong>{ file.built_at ? m.published : m.unpublished }</strong></p>
						{ file.url && <CopyField field={ { label: m.address, value: file.url } } /> }
						{ file.built_at && <p><strong>{ m.built }</strong><br />{ file.built_at }</p> }
						{ file.frozen && <p>{ m.frozen }</p> }
						{ file.error && <p><strong>{ m.buildError }</strong><br />{ file.error }</p> }
						{ file.hold && (
							<div>
								<strong>{ m.held }</strong>
								<HoldCounts hold={ file.hold } messages={ m } />
								{ data.canRelease && (
									<Button
										variant="secondary"
										disabled={ data.releaseDisabled }
										accessibleWhenDisabled
										title={ data.releaseDisabled ? m.actionDisabled : undefined }
										onClick={ () => file.hold && onConfirm( { action: 'release', revision: file.hold.candidate_id, title: m.release, prompt: m.releasePrompt, hold: file.hold } ) }
									>
										{ m.release }
									</Button>
								) }
							</div>
						) }
						{ closures.length > 0 && <p><strong>{ m.closures }</strong><br />{ closures.join( ', ' ) }</p> }
					</div>
					{ ( local.profile || local.schedule?.length || local.last_load || local.reconciliation?.length || data.loadNow !== undefined ) ? (
						<div>
							{ local.profile && <p><strong>{ m.profile }</strong><br />{ local.profile }</p> }
							{ Boolean( local.schedule?.length ) && <div><strong>{ m.schedule }</strong><ul>{ local.schedule?.map( ( slot, index ) => <li key={ index }>{ slot }</li> ) }</ul></div> }
							{ local.last_load && <p><strong>{ m.lastLoad }</strong><br />{ local.last_load }</p> }
							{ Boolean( local.reconciliation?.length ) && (
								<div>
									<strong>{ m.reconciliation }</strong>
									<ul>{ local.reconciliation?.map( ( { article, status }, index ) => <li key={ index }>{ article } · { status }</li> ) }</ul>
								</div>
							) }
							{ data.loadNow !== undefined && (
								<p>
									<Button
										variant="secondary"
										disabled={ ! data.loadNow }
										accessibleWhenDisabled
										title={ data.loadNow ? undefined : m.actionDisabled }
										onClick={ () => data.loadNow && onConfirm( { action: 'load-now', revision: data.loadNow, title: m.loadNow, prompt: m.loadPrompt } ) }
									>
										{ m.loadNow }
									</Button>
								</p>
							) }
						</div>
					) : null }
				</div>
			</CardBody>
		</Card>
	);
}

function ConfirmAction( { data, confirmation, path, close, refresh }: {
	data: FeedState;
	confirmation: Confirmation;
	path: string;
	close: () => void;
	refresh: ( feedback?: string ) => void;
} ) {
	const busy = useRef( false );
	const [ pending, setPending ] = useState( false );
	const [ error, setError ] = useState< string | null >( null );
	const confirm = async () => {
		if ( busy.current || error !== null ) {
			return;
		}
		busy.current = true;
		setPending( true );
		try {
			await apiFetch( {
				path: `${ path }/actions/${ confirmation.action }`,
				method: 'POST',
				data: { account: data.account, revision: confirmation.revision, confirmed: true },
			} );
			refresh( confirmation.action === 'release' ? data.messages.released : data.messages.loadAccepted );
		} catch ( failure ) {
			setError( ( failure as Error ).message || data.messages.actionDisabled );
		} finally {
			busy.current = false;
			setPending( false );
		}
	};

	const dismiss = () => error === null ? close() : refresh();
	return (
		<WoodevDialog
			title={ confirmation.title }
			onRequestClose={ dismiss }
			dismissible={ ! pending }
			footer={ <>
				<Button variant="secondary" disabled={ pending } onClick={ dismiss }>{ data.messages.cancel }</Button>
				<Button variant="primary" isBusy={ pending } disabled={ pending || error !== null } onClick={ confirm }>{ data.messages.confirm }</Button>
			</> }
		>
			<p><strong>{ data.accounts.find( ( account ) => account.value === data.account )?.label }</strong></p>
			<p>{ confirmation.prompt }</p>
			{ confirmation.hold && <HoldCounts hold={ confirmation.hold } messages={ data.messages } /> }
			{ error && <Notice status="error" isDismissible={ false }>{ error }</Notice> }
		</WoodevDialog>
	);
}

/** Remounted on account changes so a delayed answer can never paint the previous account's data. */
function FeedAccount( { owner, selected, query }: { owner: string; selected?: string; query: PageViewProps[ 'query' ] } ) {
	const [ result, setResult ] = useState< Result | null >( null );
	const [ confirmation, setConfirmation ] = useState< Confirmation | null >( null );
	const [ refresh, setRefresh ] = useState( 0 );
	const [ feedback, setFeedback ] = useState< string | null >( null );
	const path = `/woodev/v1/admin/marketplace/${ encodeURIComponent( owner ) }/feed`;
	useEffect( () => {
		const controller = new AbortController();
		const suffix = selected === undefined ? '' : `?account=${ encodeURIComponent( selected ) }`;
		apiFetch< FeedState >( { path: path + suffix, signal: controller.signal } ).then(
			( data ) => { if ( ! controller.signal.aborted ) setResult( { data } ); },
			( error: Error ) => { if ( ! controller.signal.aborted ) setResult( { error: error.message } ); }
		);
		return () => controller.abort();
	}, [ path, selected, refresh ] );

	if ( ! result ) {
		return <LoadingState />;
	}

	if ( 'error' in result ) {
		return <ErrorState text={ result.error } retryLabel="" onRetry={ () => undefined } />;
	}

	const { data } = result;
	if ( ! data.account ) {
		return <Card><CardBody><p role="status">{ data.messages.noAccounts }</p></CardBody></Card>;
	}

	return (
		<div className="woodev-feed woodev-records">
			{ data.accounts.length > 1 && (
				<div className="woodev-records__toolbar woodev-feed__account">
					<SelectControl
						__next40pxDefaultSize
						__nextHasNoMarginBottom
						label={ data.messages.account }
						value={ data.account }
						options={ data.accounts }
						onChange={ ( account ) => getNavigate()?.( { account, paged: undefined } ) }
					/>
				</div>
			) }
			{ feedback && <Notice status="success" onRemove={ () => setFeedback( null ) }>{ feedback }</Notice> }
			<FileSummary data={ data } onConfirm={ setConfirmation } />
			{ confirmation && (
				<ConfirmAction
					data={ data }
					confirmation={ confirmation }
					path={ path }
					close={ () => setConfirmation( null ) }
					refresh={ ( message ) => {
						setFeedback( message ?? null );
						setConfirmation( null );
						setResult( null );
						setRefresh( ( value ) => value + 1 );
					} }
				/>
			) }
			<Downloads data={ data } query={ query } />
		</div>
	);
}

function FeedView( { menu, query }: PageViewProps ) {
	return <FeedAccount key={ JSON.stringify( [ menu.pluginId, query.account ] ) } owner={ menu.pluginId } selected={ query.account } query={ query } />;
}

addFilter( PAGE_VIEW_FILTER, 'woodev/marketplace-feed-view', ( view: PageView | null, page: ManifestPage ) =>
	page.kind === 'custom' && page.view === 'feed' ? FeedView : view
);
