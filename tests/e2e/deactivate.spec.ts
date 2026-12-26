import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { isGoogleFontUrl, recordRequests, setUpFixtureSite, tearDownFixtureSite } from './utils/fonts';
import { wpCli, testsCli } from './utils/debug-log';

// SPEC §6 rule 5: deactivating returns every page to its own Google font tags, and keeps the stored fonts.
test.describe( 'Deactivate', () => {
	test.describe.configure( { timeout: 180_000 } );

	test.beforeAll( () => setUpFixtureSite() );
	test.afterAll( () => tearDownFixtureSite() );

	test( 'the page loads its fonts as before and the stored fonts stay', async ( { page, baseURL } ) => {
		wpCli( 'plugin deactivate performant-local-fonts' );
		try {
			const requests = await recordRequests( page, new URL( baseURL as string ).host );
			const response = await page.goto( '/', { waitUntil: 'load' } );
			const html = await ( response as NonNullable< typeof response > ).text();

			expect( html ).toContain( 'fonts.googleapis.com/css2?family=Lora' );
			expect( html ).toContain( '@import url(https://fonts.googleapis.com/css2?family=Roboto+Mono)' );
			expect( html ).toContain( 'fonts.googleapis.com/css2?family=Inter' );
			expect( requests.some( isGoogleFontUrl ) ).toBe( true );

			expect( testsCli( 'test -d wp-content/uploads/performant-local-fonts && echo yes' ).trim() ).toBe( 'yes' );
			expect( JSON.parse( wpCli( 'option get perffonts_map --format=json' ) ) ).not.toEqual( {} );
		} finally {
			wpCli( 'plugin activate performant-local-fonts' );
		}
	} );
} );
