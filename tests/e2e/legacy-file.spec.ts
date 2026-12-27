import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { runDueCron, testsCli } from './utils/debug-log';
import {
	FONT_FOLDER,
	LOGGED_OUT,
	familyHashes,
	isGoogleFontUrl,
	recordRequests,
	setUpFixtureTheme,
	tearDownFixtureSite,
} from './utils/fonts';

// SPEC F9, §6 rule 1, §12: a local stylesheet file with a Google @import (the fixture theme's legacy.css, enqueued
// by the google-stub.php mu-plugin when option perffonts_fixture_legacy is set). After a Scan, a logged-out visitor's
// page asks no Google font host, never asks for the original file, asks once for the stored copy, and loads Poppins
// from the site.
const SCREEN = '/wp-admin/options-general.php?page=performant-local-fonts';
const SITE_FOLDER = FONT_FOLDER + 'files/';

test.describe( 'Stylesheet file with a Google @import', () => {
	test.describe.configure( { timeout: 180_000 } );

	test.beforeAll( () => {
		setUpFixtureTheme();
		testsCli( 'wp local-fonts clear --yes; wp option update perffonts_fixture_legacy 1' );
	} );

	test.afterAll( () => {
		testsCli( 'wp option delete perffonts_fixture_legacy' );
		tearDownFixtureSite();
	} );

	test( 'after a Scan, the visitor gets the copy and no Google request', async ( { page, browser, baseURL } ) => {
		await page.goto( SCREEN );
		await page.getByRole( 'button', { name: 'Scan', exact: true } ).click();
		await expect
			.poll(
				async () => {
					runDueCron();
					return page.locator( '.perffonts-families' ).count();
				},
				{ timeout: 90_000, intervals: [ 3_000 ] }
			)
			.toBeGreaterThan( 0 );

		const hashes = familyHashes();
		expect( hashes.Poppins, 'Poppins is stored' ).toBeTruthy();

		const visitor = await browser.newContext( { storageState: LOGGED_OUT } );
		const visitorPage = await visitor.newPage();
		const siteHost = new URL( baseURL as string ).host;
		const requests = await recordRequests( visitorPage, siteHost );
		await visitorPage.goto( '/', { waitUntil: 'load' } );

		// 'load' does not wait for the local stylesheets' requests to be sent, so poll for them.
		await expect.poll( () => requests.filter( ( url ) => url.includes( SITE_FOLDER ) ).length ).toBe( 1 );
		// A browser fetches a web font only when the page uses it, and the home page doesn't use Poppins: ask for the
		// face the way a page would, once its stylesheet has arrived, so the woff2 is requested.
		// The stored woff2 is a stand-in (google-stub.php), so the load may fail to decode; the request is what counts.
		await expect.poll( () => visitorPage.evaluate( () => [ ...document.fonts ].some( ( face ) => face.family.includes( 'Poppins' ) ) ) ).toBe( true );
		await visitorPage.evaluate( () => document.fonts.load( '400 16px Poppins' ).catch( () => undefined ) );
		await expect.poll( () => requests.filter( ( url ) => url.includes( FONT_FOLDER + hashes.Poppins + '/' ) && url.endsWith( '.woff2' ) ).length ).toBeGreaterThan( 0 );

		expect( requests.filter( isGoogleFontUrl ) ).toEqual( [] );
		// The original file is the plugin's fixture; the copy under uploads is also named legacy.css, so match the path.
		expect( requests.filter( ( url ) => new URL( url ).pathname.includes( '/perffonts-fixture/legacy.css' ) ) ).toEqual( [] );

		await visitor.close();
	} );
} );
