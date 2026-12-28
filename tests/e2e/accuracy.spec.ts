import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { testsCli, wpCli } from './utils/debug-log';
import { setUpFixtureSite, tearDownFixtureSite } from './utils/fonts';

// QUALITY §9, accuracy (#120): every claim the Local Fonts screen, Copy diagnostics and `wp local-fonts status`
// make is compared with its source of truth: the font files on disk (shell stat), the perffonts_map,
// perffonts_scan and perffonts_host_log options (WP-CLI), and core's size_format() and wp_date() for formatting.
// Never the screen's own helpers. Families are matched by name, not by position.
const SCREEN = '/wp-admin/options-general.php?page=performant-local-fonts';
const FAMILIES = [ 'Inter', 'Lora', 'Roboto Mono' ];

// One known font host row: Served locally (not open, so the header stays the success state), seen 3 times.
const LOG_ROW = { host: 'fonts.gstatic.com', state: 'Served locally', source: 'html', page: '/', count: 3, first_seen: 1767000000, last_seen: 1767225600 };

type MapEntry = { families?: string[]; path?: string };

function option< T >( name: string ): T {
	return JSON.parse( wpCli( `option get ${ name } --format=json` ) || 'null' ) as T;
}

/** Core's size_format() of a byte count: the same words the screen must use. */
function sizeFormat( bytes: number ): string {
	return testsCli( `wp eval 'echo size_format( ${ Math.trunc( bytes ) } );'` ).trim();
}

/** Core's wp_date() of a timestamp, in the site's timezone. */
function wpDate( format: string, time: number ): string {
	return testsCli( `wp eval 'echo wp_date( "${ format }", ${ Math.trunc( time ) } );'` ).trim();
}

/** The store folder on disk, from core's upload dir. */
function storeFolder(): string {
	return testsCli( `wp eval 'echo wp_upload_dir()["basedir"];'` ).trim() + '/performant-local-fonts';
}

/** The woff2 byte sizes in a stored family's folder, from the shell's stat. */
function storedFileSizes( hash: string ): number[] {
	if ( ! /^[a-f0-9]+$/.test( hash ) ) {
		throw new Error( 'Unexpected map key: ' + hash );
	}
	const out = testsCli( `stat -c %s ${ storeFolder() }/${ hash }/*.woff2 2>/dev/null || true` );
	return out.split( '\n' ).filter( ( line ) => line.trim() ).map( Number );
}

/** Family name => what is on disk for it. */
function truth(): Record< string, { files: number; size: string } > {
	const map = option< Record< string, MapEntry > >( 'perffonts_map' ) ?? {};
	const out: Record< string, { files: number; size: string } > = {};
	for ( const [ hash, entry ] of Object.entries( map ) ) {
		if ( 'files' === hash ) {
			continue;
		}
		const sizes = storedFileSizes( hash );
		for ( const family of entry.families ?? [] ) {
			out[ family ] = { files: sizes.length, size: sizeFormat( sizes.reduce( ( a, b ) => a + b, 0 ) ) };
		}
	}
	return out;
}

test.describe( 'Accuracy: the screen, Copy diagnostics and WP-CLI status match the source of truth', () => {
	test.describe.configure( { timeout: 180_000 } );

	test.beforeAll( () => {
		setUpFixtureSite();
		testsCli( 'wp option delete perffonts_host_log' );
		testsCli( `wp option add perffonts_host_log '${ JSON.stringify( { [ `${ LOG_ROW.host }|${ LOG_ROW.state }|${ LOG_ROW.source }` ]: LOG_ROW } ) }' --format=json --autoload=no` );
	} );

	test.afterAll( () => {
		testsCli( 'wp option delete perffonts_host_log' );
		tearDownFixtureSite();
	} );

	test( 'every number and name on the screen, in diagnostics and in status is the stored one', async ( { page } ) => {
		const disk = truth();
		expect( Object.keys( disk ).sort() ).toEqual( FAMILIES );
		for ( const family of FAMILIES ) {
			expect( disk[ family ].files, `${ family } has font files on disk` ).toBeGreaterThan( 0 );
		}
		const map = option< Record< string, MapEntry > >( 'perffonts_map' );
		const mapEntries = Object.keys( map ).filter( ( key ) => 'files' !== key ).length;
		const copies = Object.keys( ( map as Record< string, unknown > ).files ?? {} ).length;
		const scan = option< { status: string; finished: number } >( 'perffonts_scan' );
		expect( scan.status ).toBe( 'done' );

		await page.goto( SCREEN );
		const rows = page.locator( '.perffonts-families tbody tr' );
		await expect( rows ).toHaveCount( FAMILIES.length );

		// Each family's state: "Stored: N files, size", the row matched by its name.
		for ( const family of FAMILIES ) {
			const row = rows.filter( { has: page.locator( 'td:first-child', { hasText: new RegExp( `^${ family }$` ) } ) } );
			await expect( row ).toHaveCount( 1 );
			await expect( row.locator( 'td' ).nth( 2 ) ).toHaveText( `Stored: ${ disk[ family ].files } files, ${ disk[ family ].size }` );
		}

		// The status header: no open host row and a finished Scan, so success since the Scan's finish time.
		await expect( page.locator( '.perffonts-status' ) ).toHaveText( `Fonts served locally; no Google font host seen since ${ wpDate( 'j M Y, H:i', scan.finished ) }` );

		// Font hosts seen: the one stored row, its count and last seen.
		const logRows = page.locator( '.perffonts-log tbody tr' );
		await expect( logRows ).toHaveCount( 1 );
		const cells = logRows.first().locator( 'td' );
		await expect( cells.nth( 0 ) ).toHaveText( LOG_ROW.host );
		await expect( cells.nth( 1 ) ).toHaveText( LOG_ROW.state );
		await expect( cells.nth( 4 ) ).toHaveText( String( LOG_ROW.count ) );
		await expect( cells.nth( 5 ) ).toHaveText( wpDate( 'j M Y, H:i', LOG_ROW.last_seen ) );

		// Copy diagnostics.
		const diagnostics = ( await page.locator( '#perffonts-diagnostics' ).inputValue() ).split( '\n' );
		expect( diagnostics ).toContain( `Map entries: ${ mapEntries }` );
		expect( diagnostics ).toContain( `Copied stylesheet files: ${ copies } (0 changed since the Scan)` );
		expect( diagnostics ).toContain( `Host log: ${ LOG_ROW.host }, ${ LOG_ROW.state }, ${ LOG_ROW.source }, ${ LOG_ROW.count }` );
		for ( const family of FAMILIES ) {
			expect( diagnostics ).toContain( `Scan result: ${ family }: stored` );
		}

		// wp local-fonts status: one row per family with its files and size, and the total.
		// WP-CLI's JSON table ends without a newline, so the lines after it start where "Total size: " does.
		const output = wpCli( 'local-fonts status --format=json' );
		const split = output.indexOf( 'Total size: ' );
		expect( split, output ).toBeGreaterThan( 0 );
		const status = output.slice( split ).split( '\n' );
		const listed = JSON.parse( output.slice( 0, split ) ) as { families: string; files: number; size: string }[];
		expect( listed.map( ( row ) => row.families ).sort() ).toEqual( FAMILIES );
		for ( const row of listed ) {
			expect( { files: Number( row.files ), size: row.size }, row.families ).toEqual( disk[ row.families ] );
		}
		// Total size counts every file in the store folder: fonts, style.css and stylesheet copies.
		const allBytes = testsCli( `find ${ storeFolder() } -type f -exec stat -c %s {} +` )
			.split( '\n' )
			.filter( ( line ) => line.trim() )
			.reduce( ( sum, line ) => sum + Number( line ), 0 );
		expect( status ).toContain( `Total size: ${ sizeFormat( allBytes ) }` );
		expect( status ).toContain( `Last Scan: ${ new Date( scan.finished * 1000 ).toISOString().slice( 0, 19 ).replace( 'T', ' ' ) } UTC` );
	} );
} );
