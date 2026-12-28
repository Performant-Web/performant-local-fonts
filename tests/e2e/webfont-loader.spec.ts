import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { testsCli, wpCli } from './utils/debug-log';
import { LOGGED_OUT, recordRequests, setUpGoogleStub, tearDownGoogleStub } from './utils/fonts';

// SPEC F10, §6 rule 1, §12: Web Font Loader served locally. The google-stub.php mu-plugin prints the two fixture
// pages (an inline call, and an enqueued script file's call) while option perffonts_fixture_wfl is set.
const SCREEN = '/wp-admin/options-general.php?page=performant-local-fonts';
const PAGES = [ 'wfl-inline', 'wfl-enqueued' ];
const LOADER_HOSTS = [ 'fonts.googleapis.com', 'fonts.gstatic.com', 'ajax.googleapis.com' ];

test.describe( 'Web Font Loader, served locally', () => {
	test.describe.configure( { timeout: 240_000, mode: 'serial' } );

	test.beforeAll( () => {
		setUpGoogleStub();
		for ( const slug of PAGES ) {
			wpCli( `post create --post_type=page --post_status=publish --post_title=${ slug } --post_name=${ slug }` );
		}
		wpCli( 'local-fonts clear --yes' );
		wpCli( 'option update perffonts_fixture_wfl 1' );
	} );

	test.afterAll( () => {
		for ( const slug of PAGES ) {
			testsCli( `wp post delete $(wp post list --post_type=page --name=${ slug } --field=ID --post_status=any) --force` );
		}
		testsCli( 'wp option delete perffonts_fixture_wfl perffonts_fixture_wfl_unreadable' );
		testsCli( 'wp local-fonts clear --yes' );
		tearDownGoogleStub();
	} );

	test( 'after a Scan, both pages ask no Google host and the loader runs', async ( { browser, baseURL } ) => {
		const out = wpCli( 'local-fonts scan' );
		expect( out ).toContain( 'Open Sans' );
		expect( out ).toContain( 'Merriweather' );
		const siteHost = new URL( baseURL as string ).host;

		for ( const slug of PAGES ) {
			const visitor = await browser.newContext( { storageState: LOGGED_OUT } );
			const page = await visitor.newPage();
			const requests = await recordRequests( page, siteHost );
			await page.goto( `/${ slug }/`, { waitUntil: 'load' } );
			// The stored woff2 files are stand-ins (google-stub.php), so a browser can't decode them and Web Font Loader
			// ends at wf-inactive, not wf-active. What it reports is the proof the local loader and its wrapper ran: it
			// finished, and named the family with the variations the call asked for (SPEC F10).
			const html = page.locator( 'html' );
			await expect( html ).toHaveClass( /wf-(active|inactive)/, { timeout: 10_000 } );
			if ( slug === 'wfl-inline' ) {
				await expect( html ).toHaveClass( /wf-opensans-n4-/ );
				await expect( html ).toHaveClass( /wf-opensans-i7-/ );
			} else {
				await expect( html ).toHaveClass( /wf-merriweather-n4-/ );
			}

			expect( requests.filter( ( url ) => LOADER_HOSTS.includes( new URL( url ).hostname ) ), slug ).toEqual( [] );
			expect( requests.filter( ( url ) => /performant-local-fonts\/webfont\/webfont\.js\?.*ver=/.test( url ) ).length, slug ).toBeGreaterThan( 0 );
			if ( slug === 'wfl-inline' ) {
				expect( requests.some( ( url ) => url.includes( '/icons.css' ) ), 'icons.css still requested' ).toBe( true );
			} else {
				expect( requests.some( ( url ) => new URL( url ).hostname === 'use.typekit.net' ), 'typekit still requested' ).toBe( true );
			}
			await visitor.close();
		}
	} );

	test( 'a call the Scan cannot read leaves every page as it was', async ( { page, browser } ) => {
		wpCli( 'option update perffonts_fixture_wfl_unreadable 1' );
		wpCli( 'local-fonts scan' );
		const visitor = await browser.newContext( { storageState: LOGGED_OUT } );
		const html: Record< string, string > = {};
		for ( const slug of PAGES ) {
			html[ slug ] = await ( await visitor.request.get( `/${ slug }/` ) ).text();
		}

		wpCli( 'plugin deactivate performant-local-fonts' );
		try {
			for ( const slug of PAGES ) {
				const original = await ( await visitor.request.get( `/${ slug }/` ) ).text();
				expect( html[ slug ], slug ).toBe( original );
			}
		} finally {
			wpCli( 'plugin activate performant-local-fonts' );
			await visitor.close();
		}

		await page.goto( SCREEN );
		await expect( page.getByText( 'Web Font Loader: not replaced' ).first() ).toBeVisible();
	} );
} );
