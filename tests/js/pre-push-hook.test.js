/**
 * Tests for `.githooks/pre-push` (#2118): which checks a pushed range triggers.
 *
 * Each case builds a throwaway repository with a linked worktree, commits one change, and runs the
 * real hook with a stand-in `npm` that only records which scripts the hook asked for.
 *
 * @see .githooks/pre-push
 */

const { execFileSync, spawnSync } = require( 'node:child_process' );
const { chmodSync, existsSync, mkdirSync, mkdtempSync, readdirSync, readFileSync, rmSync, writeFileSync } = require( 'node:fs' );
const { tmpdir } = require( 'node:os' );
const path = require( 'node:path' );

const REPO = path.resolve( __dirname, '../..' );
const HOOK = path.join( REPO, '.githooks/pre-push' );

const FAKE_NPM = `#!/usr/bin/env sh
echo "$2" >> "$NPM_LOG"
[ "$2" = "$NPM_FAIL" ] && exit 1
if [ "$2" = build ] && [ -n "$NPM_BUILD_REWRITES" ]; then
	echo rebuilt >> "$NPM_BUILD_REWRITES"
fi
exit 0
`;

let sandbox;
let primary;
let linked;

function git( cwd, ...args ) {
	return execFileSync( 'git', [ '-c', 'user.name=t', '-c', 'user.email=t@example.com', '-c', 'core.hooksPath=/dev/null', '-c', 'commit.gpgsign=false', ...args ], {
		cwd,
		encoding: 'utf8',
		stdio: [ 'ignore', 'pipe', 'ignore' ],
	} ).trim();
}

function write( root, file, body ) {
	mkdirSync( path.dirname( path.join( root, file ) ), { recursive: true } );
	writeFileSync( path.join( root, file ), body );
}

/**
 * Commits a change to `file` in `checkout` and runs the hook on that one-commit range.
 */
function push( checkout, file, env = {} ) {
	const before = git( checkout, 'rev-parse', 'HEAD' );

	write( checkout, file, 'changed\n' );
	git( checkout, 'add', file );
	git( checkout, 'commit', '-qm', 'change' );

	const log = path.join( sandbox, 'npm.log' );
	writeFileSync( log, '' );

	const result = spawnSync( 'sh', [ HOOK ], {
		cwd: checkout,
		encoding: 'utf8',
		input: `refs/heads/x ${ git( checkout, 'rev-parse', 'HEAD' ) } refs/heads/x ${ before }\n`,
		env: { ...process.env, ...env, NPM_LOG: log, PATH: `${ path.join( sandbox, 'bin' ) }${ path.delimiter }${ process.env.PATH }` },
	} );

	return { code: result.status, out: result.stdout, ran: readFileSync( log, 'utf8' ).split( '\n' ).filter( Boolean ) };
}

beforeEach( () => {
	sandbox = mkdtempSync( path.join( tmpdir(), 'pre-push-' ) );
	primary = path.join( sandbox, 'primary' );
	linked = path.join( sandbox, 'linked' );

	write( sandbox, 'bin/npm', FAKE_NPM );
	chmodSync( path.join( sandbox, 'bin/npm' ), 0o755 );

	write( primary, 'woodev/assets/js/admin/thing.min.js', 'committed\n' );
	git( primary, 'init', '-q' );
	git( primary, 'add', '.' );
	git( primary, 'commit', '-qm', 'base' );
	git( primary, 'worktree', 'add', '-q', '-b', 'side', linked );
} );

afterEach( () => rmSync( sandbox, { recursive: true, force: true } ) );

describe( 'pre-push in a linked worktree', () => {
	test.each( [
		'woodev/assets/js/admin/thing.js',
		'woodev/assets/css/admin/thing.css',
		'woodev/payment-gateway/assets/js/frontend/thing.js',
		'woodev/assets/js/admin/thing.min.js',
	] )( 'checks the .min siblings after a change to %s, without building', ( file ) => {
		const { code, ran } = push( linked, file );

		expect( code ).toBe( 0 );
		expect( ran ).toContain( 'lint:min' );
		expect( ran ).not.toContain( 'build' );
	} );

	test( 'refuses the push when a .min sibling is stale', () => {
		const { code, out } = push( linked, 'woodev/assets/js/admin/thing.js', { NPM_FAIL: 'lint:min' } );

		expect( code ).toBe( 1 );
		expect( out ).toContain( 'gate(s) failed: lint:min' );
	} );

	test.each( [
		'woodev/shipping-method/assets/css/frontend/location.css',
		'woodev/marketplace/assets/css/admin/woodev-dialog.css',
		'woodev/shipping-method/checkout/blocks/shipping-pickup/block.json',
		'src/settings-page/app.js',
	] )( 'builds the bundles after a change to the bundle input %s', ( file ) => {
		expect( push( linked, file ).ran ).toContain( 'build' );
	} );

	test( 'neither builds nor checks .min files on a PHP-only change', () => {
		const { code, ran } = push( linked, 'woodev/class-thing.php' );

		expect( code ).toBe( 0 );
		expect( ran ).toEqual( [ 'lint:i18n', 'lint:i18n-sources', 'lint:mo', 'lint:js-i18n' ] );
	} );
} );

describe( 'pre-push in the primary checkout', () => {
	test( 'refuses the push when the build rewrites a committed .min file', () => {
		const { code, out } = push( primary, 'woodev/assets/js/admin/thing.js', {
			NPM_BUILD_REWRITES: 'woodev/assets/js/admin/thing.min.js',
		} );

		expect( code ).toBe( 1 );
		expect( out ).toContain( 'woodev/assets/js/admin/thing.min.js' );
	} );
} );

describe( 'the hook knows every woodev/ file that src/ bundles', () => {
	const IMPORT = /(?:\bfrom|\bimport|@import|@use|@forward|require\()\s*\(?\s*['"]((?:\.\.\/)+woodev\/[^'"]+)['"]/g;

	const sources = ( directory ) =>
		readdirSync( directory, { withFileTypes: true } ).flatMap( ( entry ) => {
			const full = path.join( directory, entry.name );
			return entry.isDirectory() ? sources( full ) : [ full ];
		} );

	/** A stylesheet import may omit the extension. */
	const resolveImport = ( target ) =>
		[ target, `${ target }.css`, `${ target }.scss` ].find( ( file ) => /\.\w+$/.test( file ) && existsSync( file ) );

	const imported = sources( path.join( REPO, 'src' ) ).flatMap( ( file ) =>
		[ ...readFileSync( file, 'utf8' ).matchAll( IMPORT ) ].map( ( match ) =>
			path.relative( REPO, resolveImport( path.resolve( path.dirname( file ), match[ 1 ] ) ) ).split( path.sep ).join( '/' )
		)
	);

	test( 'the list equals what src/ imports', () => {
		const listed = readFileSync( HOOK, 'utf8' ).match( /bundle_imports='([^']*)'/ )[ 1 ].trim().split( /\s+/ );

		expect( [ ...listed ].sort() ).toEqual( [ ...new Set( imported ) ].sort() );
	} );
} );
