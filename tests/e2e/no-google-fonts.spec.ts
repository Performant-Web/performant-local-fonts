import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import type { Page } from '@playwright/test';
import { testsCli, wpCli } from './utils/debug-log';
import {
	FONT_FOLDER,
	addPinnedTheme,
	familyHashes,
	isGoogleFontUrl,
	pinnedThemes,
	recordRequests,
	removePinnedTheme,
	setUpFixtureSite,
	setUpGoogleStub,
	tearDownFixtureSite,
	tearDownGoogleStub,
} from './utils/fonts';

const PAGES = [ 'home page', 'post', 'page' ];

/** Load a page as the browser does, and check it asks no Google font host. Returns every URL it requested. */
async function loadWithoutGoogle( page: Page, baseURL: string, path: string ): Promise< string[] > {
	const requests = await recordRequests( page, new URL( baseURL ).host );
	const response = await page.goto( path, { waitUntil: 'load' } );
	const html = await ( response as NonNullable< typeof response > ).text();

	expect( requests.filter( isGoogleFontUrl ) ).toEqual( [] );
	expect( html ).not.toMatch( /<link[^>]+rel=["'](?:preconnect|dns-prefetch)["'][^>]+fonts\.(?:googleapis|gstatic)\.com/ );
	expect( html ).not.toMatch( /<link[^>]+fonts\.(?:googleapis|gstatic)\.com[^>]+rel=["'](?:preconnect|dns-prefetch)["']/ );
	return requests;
}

// SPEC §6 rule 1, F4, P2, P4, §11, §12: after a Scan, a page loads its fonts from the site, and the browser never
// asks a Google font host (it would be aborted and recorded here). Pages are a post and a page created here.
test.describe( 'No Google font requests', () => {
	test.describe.configure( { timeout: 180_000 } );
	const paths: Record< string, string > = {};

	test.beforeAll( async ( { requestUtils } ) => {
		const post = await requestUtils.createPost( { title: 'Fonts post', status: 'publish' } );
		const page = await requestUtils.createPage( { title: 'Fonts page', status: 'publish' } );
		paths[ 'home page' ] = '/';
		paths.post = new URL( post.link ).pathname + new URL( post.link ).search;
		paths.page = new URL( page.link ).pathname + new URL( page.link ).search;
	} );

	test.afterAll( async ( { requestUtils } ) => {
		await requestUtils.deleteAllPosts();
		await requestUtils.deleteAllPages();
	} );

	// The fixture theme's Inter, Lora and Roboto Mono, one per way of loading a Google font.
	test.describe( 'the fixture theme', () => {
		test.beforeAll( () => setUpFixtureSite() );
		test.afterAll( () => tearDownFixtureSite() );

		for ( const name of PAGES ) {
			test( `the ${ name } loads its fonts from the site`, async ( { page, baseURL } ) => {
				const requests = await loadWithoutGoogle( page, baseURL as string, paths[ name ] );
				const hashes = familyHashes();
				for ( const family of [ 'Inter', 'Lora', 'Roboto Mono' ] ) {
					expect( hashes[ family ], `${ family } is stored` ).toBeTruthy();
					// 'load' does not wait for the local stylesheets' requests to be sent, so poll for them.
					await expect
						.poll( () => requests.filter( ( url ) => url.includes( FONT_FOLDER + hashes[ family ] + '/' ) ).length )
						.toBeGreaterThan( 0 );
				}
			} );
		}
	} );

	// The popular wordpress.org themes of tests/e2e/themes.json, with Google answered by the stand-in.
	for ( const theme of pinnedThemes() ) {
		test.describe( `${ theme.slug } ${ theme.version }`, () => {
			let installed = false;

			test.beforeAll( () => {
				setUpGoogleStub();
				installed = addPinnedTheme( theme.slug );
				testsCli( 'wp local-fonts clear --yes' );
				const out = wpCli( 'local-fonts scan' );
				// Matches a result line from Cli\Command::line_for() (src/Cli/Command.php), shaped
				// "<families> [<type:where>] stored". Failed lines end "failed: <cause>" and copied-file lines end
				// "copied", so this passes only when at least one family is stored.
				if ( ! / stored$/m.test( out ) ) {
					throw new Error( `theme ${ theme.slug } loads no Google font: replace it in themes.json (${ out.trim() })` );
				}
			} );

			test.afterAll( () => {
				tearDownGoogleStub();
				removePinnedTheme( theme.slug, installed );
			} );

			for ( const name of PAGES ) {
				test( `the ${ name } loads its fonts from the site`, async ( { page, baseURL } ) => {
					const requests = await loadWithoutGoogle( page, baseURL as string, paths[ name ] );
					// 'load' does not wait for the local stylesheets' requests to be sent, so poll for them.
					await expect.poll( () => requests.filter( ( url ) => url.includes( FONT_FOLDER ) ).length ).toBeGreaterThan( 0 );
				} );
			}
		} );
	}
} );
