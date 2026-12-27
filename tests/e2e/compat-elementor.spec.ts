import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { wpCli } from './utils/debug-log';
import { FONT_FOLDER, LOGGED_OUT, addPinnedPlugin, familyHashes, isGoogleFontUrl, recordRequests, removePinnedPlugin, setUpFixtureSite, tearDownFixtureSite } from './utils/fonts';

// SPEC §11: Elementor in the conflict set. A page built with Elementor whose heading takes Lora from
// Elementor's typography setting, so Elementor itself enqueues the Google stylesheet. Elementor's own
// "load Google Fonts locally" is off, so the font reaches our swap as a Google URL.
const HEADING = {
	id: 'perffonts1',
	elType: 'widget',
	widgetType: 'heading',
	settings: { title: 'Elementor heading', typography_typography: 'custom', typography_font_family: 'Lora' },
	elements: [],
};
const DATA = JSON.stringify( [ { id: 'perffonts0', elType: 'container', settings: {}, elements: [ HEADING ] } ] );

test.describe( 'Elementor', () => {
	test.describe.configure( { timeout: 180_000 } );
	test.use( { storageState: LOGGED_OUT } );
	let installed = false;
	let path = '';
	let id = '';

	test.beforeAll( () => {
		installed = addPinnedPlugin( 'elementor' );
		wpCli( 'option update elementor_google_font 1' );
		wpCli( 'option update elementor_local_google_fonts 0' );
		wpCli( 'option update elementor_experiment-e_local_google_fonts inactive' );
		id = wpCli( `post create --post_type=page --post_status=publish --post_title='Elementor page' --porcelain` ).trim();
		wpCli( `post meta update ${ id } _elementor_edit_mode builder` );
		wpCli( `post meta update ${ id } _elementor_version 3.0.0` );
		wpCli( `post meta update ${ id } _elementor_data '${ DATA }'` );
		const link = wpCli( `post list --post_type=page --p=${ id } --field=url` ).trim();
		path = new URL( link ).pathname + new URL( link ).search;
		// The newest page is one the Scan samples (SPEC F1), so it finds Elementor's font there.
		setUpFixtureSite();
	} );

	test.afterAll( () => {
		wpCli( `post delete ${ id } --force` );
		removePinnedPlugin( 'elementor', installed );
		tearDownFixtureSite();
	} );

	test( 'the Elementor page asks no Google font host', async ( { page, baseURL } ) => {
		const requests = await recordRequests( page, new URL( baseURL as string ).host );
		const response = await page.goto( path, { waitUntil: 'load' } );
		const html = await ( response as NonNullable< typeof response > ).text();
		await page.waitForLoadState( 'networkidle' );

		await expect( page.getByText( 'Elementor heading' ) ).toBeVisible();
		// Elementor enqueued its own stylesheet for Lora, and the swap points it at the site.
		expect( html ).toMatch( new RegExp( `<link[^>]+id='elementor-gf-lora-css'[^>]+${ FONT_FOLDER }` ) );
		expect( requests.filter( isGoogleFontUrl ) ).toEqual( [] );
		await expect
			.poll( () => requests.filter( ( url ) => url.includes( FONT_FOLDER + familyHashes().Lora + '/' ) ).length )
			.toBeGreaterThan( 0 );
	} );
} );
