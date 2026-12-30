/** @package woodev-plugin-framework */

import '@testing-library/jest-dom';
import { act, fireEvent, render, screen, within } from '@testing-library/react';
import apiFetch from '@wordpress/api-fetch';
import { buildAdminPages } from '../../src/marketplace-admin/pages';
import '../../src/marketplace-admin/views/feed';
import type { ManifestMenu, ManifestPage } from '../../src/marketplace-admin/types';

jest.mock( '@wordpress/api-fetch' );

const fetch = apiFetch as jest.Mock;
const base = '/woodev/v1/admin/marketplace/demo/feed';
const page: ManifestPage = { id: 'feed', title: 'Autoload', path: '/demo/feed', kind: 'custom', view: 'feed', tables: [], breadcrumbs: [], analytics: null };
const menu: ManifestMenu = { id: 'demo', title: 'Demo', pluginId: 'demo', domId: 'demo', pages: [ page ] };
const [ { container: Feed } ] = buildAdminPages( { menus: [ menu ] } );

function state( account = '101', denied = false ) {
	return {
		account,
		accounts: [ { value: '101', label: 'First shop' }, { value: '102', label: 'Second shop' } ],
		canRelease: true,
		releaseDisabled: denied,
		loadNow: denied ? null : `load-${ account }`,
		closures: [],
		file: { url: 'https://example.test/fixture', frozen: false, hold: { candidate_id: `candidate-${ account }`, previous_count: 100, candidate_count: 10, removed: 90 }, fetches: [] },
		local: { profile: 'Saved profile' },
		messages: {
			account: 'Account', file: 'Listings file', address: 'File address', unpublished: 'No build yet',
			held: 'Held file', release: 'Release', releasePrompt: 'Archive warning', previous: 'Previous', candidate: 'Candidate',
			removed: 'Removed', confirm: 'Confirm', cancel: 'Cancel', loadNow: 'Load now', loadPrompt: 'Load warning',
			downloads: 'Downloads', noDownloads: 'No downloads', actionDisabled: 'Unavailable',
			released: 'Released', loadAccepted: 'Load accepted',
		},
	};
}

function button( name: string ) {
	return screen.getByRole( 'button', { name } );
}

beforeEach( () => fetch.mockReset() );

test( 'shows the candidate and copy field while denied actions cannot open confirmation', async () => {
	fetch.mockResolvedValue( state( '101', true ) );
	render( <Feed query={ { account: '101' } } /> );

	await screen.findByText( 'Held file' );
	expect( screen.getByRole( 'textbox', { name: 'File address' } ) ).toHaveValue( 'https://example.test/fixture' );
	expect( button( 'Release' ) ).toHaveAttribute( 'aria-disabled', 'true' );
	expect( button( 'Load now' ) ).toHaveAttribute( 'aria-disabled', 'true' );
	fireEvent.click( button( 'Release' ) );
	fireEvent.click( button( 'Load now' ) );
	expect( screen.queryByRole( 'dialog' ) ).not.toBeInTheDocument();
	expect( fetch ).toHaveBeenCalledTimes( 1 );
} );

test( 'pins one confirmed candidate and refreshes the same account after refusal', async () => {
	let rejectPost!: ( reason: Error ) => void;
	fetch.mockResolvedValueOnce( state() )
		.mockImplementationOnce( () => new Promise( ( _resolve, reject ) => { rejectPost = reject; } ) )
		.mockResolvedValueOnce( state( '101', true ) );
	render( <Feed query={ { account: '101' } } /> );

	fireEvent.click( await screen.findByRole( 'button', { name: 'Release' } ) );
	const dialog = await screen.findByRole( 'dialog', { name: 'Release' } );
	expect( within( dialog ).getByText( 'First shop' ) ).toBeVisible();
	expect( within( dialog ).getByText( '90' ) ).toBeVisible();
	expect( fetch ).toHaveBeenCalledTimes( 1 );

	const confirm = button( 'Confirm' );
	act( () => { fireEvent.click( confirm ); fireEvent.click( confirm ); } );
	expect( fetch ).toHaveBeenCalledTimes( 2 );
	expect( fetch ).toHaveBeenLastCalledWith( { path: base + '/actions/release', method: 'POST', data: { account: '101', revision: 'candidate-101', confirmed: true } } );

	await act( async () => rejectPost( new Error( 'Candidate changed' ) ) );
	expect( within( dialog ).getAllByText( 'Candidate changed' )[ 0 ] ).toBeVisible();
	expect( button( 'Confirm' ) ).toBeDisabled();
	fireEvent.click( button( 'Cancel' ) );
	await screen.findByText( 'Held file' );
	expect( fetch ).toHaveBeenLastCalledWith( expect.objectContaining( { path: base + '?account=101' } ) );
	expect( button( 'Release' ) ).toHaveAttribute( 'aria-disabled', 'true' );
} );

test( 'an account change discards an open confirmation and submits the new account revision', async () => {
	fetch.mockResolvedValueOnce( state() ).mockResolvedValueOnce( state( '102' ) )
		.mockResolvedValueOnce( null ).mockResolvedValueOnce( state( '102', true ) );
	const { container, rerender } = render( <Feed query={ { account: '101' } } /> );
	fireEvent.click( await screen.findByRole( 'button', { name: 'Load now' } ) );
	expect( await screen.findByRole( 'dialog' ) ).toHaveTextContent( 'First shop' );

	rerender( <Feed query={ { account: '102' } } /> );
	fireEvent.click( await screen.findByRole( 'button', { name: 'Load now' } ) );
	expect( await screen.findByRole( 'dialog' ) ).toHaveTextContent( 'Second shop' );
	fireEvent.click( button( 'Confirm' ) );

	// WordPress repeats the notice text in a live region outside the render container.
	expect( await within( container ).findByText( 'Load accepted' ) ).toBeVisible();
	expect( fetch ).toHaveBeenNthCalledWith( 3, { path: base + '/actions/load-now', method: 'POST', data: { account: '102', revision: 'load-102', confirmed: true } } );
	expect( fetch ).toHaveBeenLastCalledWith( expect.objectContaining( { path: base + '?account=102' } ) );
} );

test( 'renders the current download page in the WooCommerce card and navigates through the shared pager', async () => {
	const navigate = jest.fn();
	const current = state();
	const wc = window as unknown as { wc?: unknown };
	wc.wc = {
		navigation: { updateQueryString: navigate },
		components: {
			TableCard: ( { title, rows }: import('../../src/admin-records/wc-runtime').TableCardProps ) => (
				<section aria-label={ title }>
					{ rows.map( ( row ) => <p key={ String( row[ 0 ].value ) }>{ row[ 0 ].display }</p> ) }
					<div className="components-card__footer" />
				</section>
			),
		},
	};
	try {
		fetch.mockResolvedValue( {
			...current,
			messages: { ...current.messages, page_next: 'Next page', page_prev: 'Previous page', perPage: 'Rows per page' },
			file: {
				...current.file,
				fetches: Array.from( { length: 11 }, ( _, index ) => ( { time: `Download ${ index + 1 }`, agent: 'Fixture', code: 200, bytes: 42 } ) ),
			},
		} );
		render( <Feed query={ { account: '101' } } /> );

		expect( await screen.findByText( 'Download 10' ) ).toBeVisible();
		expect( screen.queryByText( 'Download 11' ) ).not.toBeInTheDocument();
		fireEvent.click( await screen.findByRole( 'button', { name: 'Next page' } ) );
		expect( navigate ).toHaveBeenCalledWith( { paged: '2' } );
	} finally {
		delete wc.wc;
	}
} );
