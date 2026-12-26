import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { FONT_FOLDER, familyHashes, isGoogleFontUrl, recordRequests, setUpFixtureSite, tearDownFixtureSite } from './utils/fonts';

// SPEC §6 rule 1, F4: after a Scan, the fixture theme's Inter, Lora and Roboto Mono load from the site, and
// the browser never asks a Google font host (it would be aborted and recorded here).
test.describe( 'No Google font requests', () => {
	test.describe.configure( { timeout: 180_000 } );
	const paths: Record< string, string > = {};

	test.beforeAll( async ( { requestUtils } ) => {
		setUpFixtureSite();
		const post = await requestUtils.createPost( { title: 'Fonts post', status: 'publish' } );
		const page = await requestUtils.createPage( { title: 'Fonts page', status: 'publish' } );
		paths[ 'home page' ] = '/';
		paths.post = new URL( post.link ).pathname + new URL( post.link ).search;
		paths.page = new URL( page.link ).pathname + new URL( page.link ).search;
	} );

	test.afterAll( async ( { requestUtils } ) => {
		await requestUtils.deleteAllPosts();
		await requestUtils.deleteAllPages();
		tearDownFixtureSite();
	} );

	for ( const name of [ 'home page', 'post', 'page' ] ) {
		test( `the ${ name } loads its fonts from the site`, async ( { page, baseURL } ) => {
			const requests = await recordRequests( page, new URL( baseURL as string ).host );
			const response = await page.goto( paths[ name ], { waitUntil: 'load' } );
			const html = await ( response as NonNullable< typeof response > ).text();

			expect( requests.filter( isGoogleFontUrl ) ).toEqual( [] );
			expect( html ).not.toMatch( /<link[^>]+rel=["'](?:preconnect|dns-prefetch)["'][^>]+fonts\.(?:googleapis|gstatic)\.com/ );
			expect( html ).not.toMatch( /<link[^>]+fonts\.(?:googleapis|gstatic)\.com[^>]+rel=["'](?:preconnect|dns-prefetch)["']/ );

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
