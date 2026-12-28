import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { testsCli, wpCli } from './utils/debug-log';
import {
	FONT_FOLDER,
	LOGGED_OUT,
	addPinnedPlugin,
	familyHashes,
	isGoogleFontUrl,
	recordRequests,
	removePinnedPlugin,
	setUpFixtureSite,
	setUpFixtureTheme,
	tearDownFixtureSite,
} from './utils/fonts';

// SPEC §11 (the cache plugins in the conflict set), §12 (a page cached before the Scan) and §15.5 (do they
// combine the inline @import before our buffer runs?), on the fixture theme. The plugins are pinned in
// tests/e2e/plugins.json. Pages are loaded as a visitor: both plugins leave logged-in pages alone.
const FAMILIES = [ 'Inter', 'Lora', 'Roboto Mono' ];

async function expectLocalFonts( requests: string[] ): Promise< void > {
	const hashes = familyHashes();
	for ( const family of FAMILIES ) {
		// 'load' does not wait for every stylesheet's requests to be sent, so poll for them.
		await expect
			.poll( () => requests.filter( ( url ) => url.includes( FONT_FOLDER + hashes[ family ] + '/' ) ).length, { message: family } )
			.toBeGreaterThan( 0 );
	}
}

function clearSuperCache(): void {
	wpCli( `eval 'wp_cache_clear_cache();'` );
}

test.describe( 'WP Super Cache', () => {
	test.describe.configure( { mode: 'serial', timeout: 180_000 } );
	test.use( { storageState: LOGGED_OUT } );
	let installed = false;

	test.beforeAll( () => {
		installed = addPinnedPlugin( 'wp-super-cache' );
		// Activation writes WP_CACHE and advanced-cache.php; these turn page caching on, as its settings screen does.
		wpCli( `eval 'wp_cache_enable(); wp_super_cache_enable();'` );
	} );

	test.afterAll( () => {
		clearSuperCache();
		removePinnedPlugin( 'wp-super-cache', installed );
		tearDownFixtureSite();
	} );

	test( 'a page cached before the Scan loads from the site once the cache is cleared', async ( { page, baseURL } ) => {
		testsCli( 'wp local-fonts clear --yes || true' );
		clearSuperCache();
		// The fixture theme without a Scan: the visitor's load is cached with Google's URLs in it (SPEC §12).
		setUpFixtureTheme();
		const all = await recordRequests( page, new URL( baseURL as string ).host );
		await page.goto( '/', { waitUntil: 'load' } );
		expect( wpCli( 'local-fonts scan' ) ).toMatch( /Roboto Mono/ );

		clearSuperCache();
		const before = all.length;
		await page.goto( '/', { waitUntil: 'load' } );
		const requests = all.slice( before );
		expect( requests.filter( isGoogleFontUrl ) ).toEqual( [] );
		await expectLocalFonts( requests );
	} );

	test( 'after a Scan, the page served from the cache loads its fonts from the site', async ( { page, baseURL } ) => {
		setUpFixtureSite();
		clearSuperCache();
		await page.goto( '/', { waitUntil: 'load' } );

		const requests = await recordRequests( page, new URL( baseURL as string ).host );
		const response = await page.goto( '/', { waitUntil: 'load' } );
		const html = await ( response as NonNullable< typeof response > ).text();

		// The dev and CI hosts have a port, so WP Super Cache keeps a WP-Cache file (not a supercache file),
		// and a page it serves from that file says so with "Vary: Accept-Encoding, Cookie".
		expect( testsCli( 'ls wp-content/cache/supercache/*/ 2>/dev/null || true' ), 'the first load was cached' ).toMatch( /wp-cache-\w+\.php/ );
		expect( ( response as NonNullable< typeof response > ).headers().vary ?? '', 'served from the cache' ).toMatch( /Cookie/ );
		expect( html ).not.toMatch( /fonts\.googleapis\.com/ );
		expect( requests.filter( isGoogleFontUrl ) ).toEqual( [] );
		await expectLocalFonts( requests );
	} );
} );

test.describe( 'LiteSpeed Cache, CSS combine and minify', () => {
	test.describe.configure( { timeout: 180_000 } );
	test.use( { storageState: LOGGED_OUT } );
	let installed = false;
	let scan = '';

	test.beforeAll( () => {
		installed = addPinnedPlugin( 'litespeed-cache' );
		// Its page optimisation runs without a LiteSpeed server: minify and combine CSS, inline styles included.
		for ( const option of [ 'optm-css_min', 'optm-css_comb', 'optm-css_comb_ext_inl' ] ) {
			wpCli( `litespeed-option set ${ option } 1` );
		}
		setUpFixtureTheme();
		scan = wpCli( 'local-fonts scan' );
	} );

	test.afterAll( () => {
		wpCli( 'litespeed-purge all' );
		removePinnedPlugin( 'litespeed-cache', installed );
		tearDownFixtureSite();
	} );

	test( 'the inline @import of Roboto Mono never reaches a Google font host', async ( { page, baseURL } ) => {
		const requests = await recordRequests( page, new URL( baseURL as string ).host );
		const combined: { url: string; body: string }[] = [];
		page.on( 'response', async ( response ) => {
			if ( /\/wp-content\/litespeed\/.+\.css/.test( response.url() ) ) {
				combined.push( { url: response.url(), body: await response.text().catch( () => '' ) } );
			}
		} );

		const response = await page.goto( '/', { waitUntil: 'load' } );
		const html = await ( response as NonNullable< typeof response > ).text();
		// The combined CSS response is what this test waits for; it is recorded once its body is read.
		await expect.poll( () => combined.length ).toBeGreaterThan( 0 );

		// SPEC §15.5: record where the tags ended up. Observed with LiteSpeed Cache 7.9.5: the Lora <link> and the
		// inline @import are gone from the page and from the combined file, so the Scan finds only the enqueued
		// Inter, whose handle we swap before LiteSpeed combines it.
		const bodies = combined.map( ( file ) => file.body ).join( '\n' );
		const inCombined = /fonts\.(?:googleapis|gstatic)\.com/.test( bodies );
		test.info().annotations.push(
			{ type: 'litespeed combined files', description: combined.map( ( file ) => file.url ).join( ', ' ) || 'none' },
			{ type: 'google URL in a combined file', description: String( inCombined ) },
			{ type: 'google URL in the page', description: String( /fonts\.(?:googleapis|gstatic)\.com/.test( html ) ) },
			{ type: 'families the Scan stored', description: scan.trim() }
		);

		expect( requests.filter( isGoogleFontUrl ) ).toEqual( [] );
		expect( combined.length, 'LiteSpeed combined the CSS' ).toBeGreaterThan( 0 );
		if ( inCombined ) {
			// Combined into a file our swap never sees: SPEC §7 Not doing, and the log says so.
			expect( wpCli( 'local-fonts status' ) ).toContain( 'Found in a stylesheet file: not replaced' );
		} else {
			expect( html ).not.toMatch( /fonts\.(?:googleapis|gstatic)\.com/ );
			expect( bodies ).toContain( FONT_FOLDER + familyHashes().Inter + '/' );
		}
	} );
} );

// SPEC §15.8: does a cache plugin's own minified copy of an enqueued file get past `style_loader_src`? LiteSpeed's
// CSS minify (no combine) rewrites the URLs of enqueued local stylesheets; the Google stylesheet is ours to swap.
test.describe( 'LiteSpeed Cache, CSS minify only', () => {
	test.describe.configure( { timeout: 180_000 } );
	test.use( { storageState: LOGGED_OUT } );
	let installed = false;
	let scan = '';

	test.beforeAll( () => {
		installed = addPinnedPlugin( 'litespeed-cache' );
		wpCli( 'litespeed-option set optm-css_min 1' );
		wpCli( 'litespeed-option set optm-css_comb 0' );
		setUpFixtureTheme();
		scan = wpCli( 'local-fonts scan' );
	} );

	test.afterAll( () => {
		wpCli( 'litespeed-option set optm-css_min 0' );
		wpCli( 'litespeed-purge all' );
		removePinnedPlugin( 'litespeed-cache', installed );
		tearDownFixtureSite();
	} );

	test( 'the enqueued Google stylesheet is swapped, and no Google host is asked', async ( { page, baseURL } ) => {
		const requests = await recordRequests( page, new URL( baseURL as string ).host );
		const response = await page.goto( '/', { waitUntil: 'load' } );
		const html = await ( response as NonNullable< typeof response > ).text();
		const minified = requests.filter( ( url ) => /\/wp-content\/litespeed\/.+\.css/.test( url ) );
		test.info().annotations.push(
			{ type: 'litespeed minified files', description: minified.join( ', ' ) || 'none' },
			{ type: 'families the Scan stored', description: scan.trim() }
		);

		expect( requests.filter( isGoogleFontUrl ) ).toEqual( [] );
		expect( html ).not.toMatch( /fonts\.(?:googleapis|gstatic)\.com/ );
		// Observed with LiteSpeed Cache 7.9.5: it minifies the theme's own CSS (litespeed/css/*.css) and leaves the
		// Google stylesheet to us, so the page asks for one of our local stylesheets (a font file is asked for only
		// when the minified theme CSS uses the family, which is not what this case checks).
		const local = Object.values( familyHashes() ).map( ( hash ) => FONT_FOLDER + hash + '/style.css' );
		expect( requests.filter( ( url ) => local.some( ( path ) => url.includes( path ) ) ).length, 'a local stylesheet' ).toBeGreaterThan( 0 );
	} );
} );
