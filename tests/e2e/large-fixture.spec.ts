import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { testsCli, wpCli } from './utils/debug-log';
import { LOGGED_OUT, isGoogleFontUrl, recordRequests, setUpFixtureTheme, tearDownFixtureSite } from './utils/fonts';

// QUALITY §9, SPEC §15.3: the large case is 10 families (the fixture theme's three and seven more) and two
// preloads. A Scan stores all 10, the screen lists all 10, and a page asks no Google host and prints both preloads.
const SCREEN = '/wp-admin/options-general.php?page=performant-local-fonts';
const FAMILIES = [ 'Inter', 'Lora', 'Roboto Mono', 'Open Sans', 'Roboto', 'Montserrat', 'Work Sans', 'Lato', 'Raleway', 'Nunito' ];

function storedFamilies(): string[] {
	const map = JSON.parse( wpCli( 'option get perffonts_map --format=json' ) || '{}' ) as Record< string, { families?: string[] } >;
	return [ ...new Set( Object.values( map ).flatMap( ( entry ) => entry.families ?? [] ) ) ].sort();
}

test.describe( 'Large fixture: 10 families', () => {
	test.describe.configure( { timeout: 240_000 } );

	test.beforeAll( () => {
		setUpFixtureTheme();
		testsCli( 'cp wp-content/plugins/performant-local-fonts/tests/e2e/fixtures/large-fixture.php wp-content/mu-plugins/perffonts-large-fixture.php' );
	} );

	test.afterAll( () => {
		testsCli( 'rm -f wp-content/mu-plugins/perffonts-large-fixture.php' );
		tearDownFixtureSite();
	} );

	test( 'a Scan stores all 10, the screen lists all 10, the front end asks no Google host', async ( { page, browser, baseURL } ) => {
		// WP-CLI runs every batch in order. A browser-started Scan plus a second runner of due cron events
		// raced here and lost a family; the screen's own Scan flow is covered by scan.spec.ts.
		const out = wpCli( 'local-fonts scan' );
		for ( const family of FAMILIES ) {
			expect( out ).toContain( family );
		}
		expect( storedFamilies() ).toEqual( [ ...FAMILIES ].sort() );

		await page.goto( SCREEN );
		await expect( page.locator( '.perffonts-families tbody tr' ).first() ).toBeVisible();
		const cells = await page.locator( '.perffonts-families tbody tr td:first-child' ).allInnerTexts();
		const listed = cells.flatMap( ( cell ) => cell.split( ',' ).map( ( name ) => name.trim() ) );
		expect( [ ...new Set( listed ) ].sort() ).toEqual( [ ...FAMILIES ].sort() );
		await expect( page.locator( '.perffonts-families tbody tr', { hasText: 'Stored' } ) ).toHaveCount( await page.locator( '.perffonts-families tbody tr' ).count() );

		// The owner chooses two files (SPEC F5): the regular face of Inter and of Nunito.
		const php =
			'$p = new Performant\\LocalFonts\\Serve\\Preload( new Performant\\LocalFonts\\Store\\FontStore() ); $ids = array(); ' +
			'foreach ( $p->options() as $o ) { if ( in_array( $o["family"], array( "Inter", "Nunito" ), true ) && "400" === $o["weight"] ) { $ids[] = $o["id"]; } } ' +
			'echo count( $ids ); $p->save( $ids );';
		expect( testsCli( `wp eval '${ php }'` ).trim() ).toBe( '2' );

		// A visitor: no login cookie.
		const context = await browser.newContext( { storageState: LOGGED_OUT } );
		const visitor = await context.newPage();
		const requests = await recordRequests( visitor, new URL( baseURL as string ).host );
		const response = await visitor.goto( '/', { waitUntil: 'load' } );
		const html = await ( response as NonNullable< typeof response > ).text();
		await context.close();

		expect( requests.filter( isGoogleFontUrl ) ).toEqual( [] );
		expect( html.match( /<link rel="preload"[^>]+as="font"/g ) ?? [] ).toHaveLength( 2 );
	} );
} );
