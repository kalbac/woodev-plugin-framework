/**
 * The local autoload page. Like Delivery Orders, the history uses WooCommerce's
 * TableCard and the shared records pager in its footer.
 *
 * @package woodev-plugin-framework
 */

import './style.scss';
import apiFetch from '@wordpress/api-fetch';
import { Card, CardBody, CardHeader, SelectControl } from '@wordpress/components';
import { createPortal, useEffect, useRef, useState } from '@wordpress/element';
import { addFilter } from '@wordpress/hooks';
import { Pager, useFooterSlot } from '../../../admin-records/pager';
import { EmptyCard, ErrorState, LoadingState } from '../../../admin-records/states';
import { getNavigate, getTableCard } from '../../../admin-records/wc-runtime';
import { PAGE_VIEW_FILTER } from '../../page-view';
import type { ManifestPage, PageView, PageViewProps } from '../../types';

interface FetchRow {
	time: string;
	agent: string;
	code: number;
	bytes: number;
}

interface FeedState {
	account: string | null;
	accounts: { value: string; label: string }[];
	file: { url: string; built_at: string; error: string; frozen: boolean; fetches: FetchRow[] } | null;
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

function FileSummary( { data }: { data: FeedState } ) {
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
						{ file.url && <p><strong>{ m.address }</strong><br /><code className="woodev-feed__address">{ file.url }</code></p> }
						{ file.built_at && <p><strong>{ m.built }</strong><br />{ file.built_at }</p> }
						{ file.frozen && <p>{ m.frozen }</p> }
						{ file.error && <p><strong>{ m.buildError }</strong><br />{ file.error }</p> }
						{ closures.length > 0 && <p><strong>{ m.closures }</strong><br />{ closures.join( ', ' ) }</p> }
					</div>
					{ ( local.profile || local.schedule?.length || local.last_load || local.reconciliation?.length ) ? (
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
						</div>
					) : null }
				</div>
			</CardBody>
		</Card>
	);
}

/** Remounted on account changes so a delayed answer can never paint the previous account's data. */
function FeedAccount( { owner, selected, query }: { owner: string; selected?: string; query: PageViewProps[ 'query' ] } ) {
	const [ result, setResult ] = useState< Result | null >( null );
	useEffect( () => {
		const controller = new AbortController();
		const path = `/woodev/v1/admin/marketplace/${ encodeURIComponent( owner ) }/feed`;
		const suffix = selected === undefined ? '' : `?account=${ encodeURIComponent( selected ) }`;
		apiFetch< FeedState >( { path: path + suffix, signal: controller.signal } ).then(
			( data ) => { if ( ! controller.signal.aborted ) setResult( { data } ); },
			( error: Error ) => { if ( ! controller.signal.aborted ) setResult( { error: error.message } ); }
		);
		return () => controller.abort();
	}, [ owner, selected ] );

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
			<FileSummary data={ data } />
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
