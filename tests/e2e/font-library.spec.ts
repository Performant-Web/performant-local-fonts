import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { testsCli, wpCli } from './utils/debug-log';
import {
	LOGGED_OUT,
	isGoogleFontUrl,
	recordRequests,
	setUpGoogleStub,
	tearDownGoogleStub,
} from './utils/fonts';

// SPEC §15.1: a font installed through WordPress's Font Library is stored on the site, so the front end must not
// ask Google for it, and the Scan must not copy it. The stand-in answers Google; the font is made by
// tests/e2e/fixtures/font-library.php as the Library's REST routes store it.
const FIXTURE = 'wp-content/plugins/performant-local-fonts/tests/e2e/fixtures/font-library.php';

test.describe( 'Font Library', () => {
	test.describe.configure( { timeout: 180_000 } );
	test.use( { storageState: LOGGED_OUT } );

	test.beforeAll( () => {
		setUpGoogleStub();
		testsCli( `wp eval-file ${ FIXTURE } install` );
	} );

	test.afterAll( () => {
		testsCli( `wp eval-file ${ FIXTURE } remove` );
		tearDownGoogleStub();
	} );

	test( 'a Font Library font is served from uploads and the browser asks no Google host', async ( { page, baseURL } ) => {
		const scan = wpCli( 'local-fonts scan' );
		const requests = await recordRequests( page, new URL( baseURL as string ).host );
		const response = await page.goto( '/', { waitUntil: 'load' } );
		const html = await ( response as NonNullable< typeof response > ).text();

		test.info().annotations.push( { type: 'what the Scan printed', description: scan.trim() || 'nothing' } );
		expect( html, 'the Library prints its @font-face' ).toContain( '/uploads/fonts/perffonts-library-test.woff2' );
		expect( requests.filter( isGoogleFontUrl ) ).toEqual( [] );
		// The Scan lists Google fonts only; a Library font is no row and no stored copy.
		expect( scan ).not.toMatch( /Library Test/ );
		expect( wpCli( 'local-fonts status' ) ).not.toMatch( /Library Test/ );
	} );
} );
