import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { runDueCron, testsCli } from './utils/debug-log';

// The main flow of Settings → Local Fonts (SPEC F1, F7, §12): fresh screen, Scan with progress, the three
// fixture families with their sources, then Remove all local fonts. The google-stub.php mu-plugin answers the
// Google hosts from tests/fixtures/google inside the site, so nothing leaves it.
const SCREEN = '/wp-admin/options-general.php?page=performant-local-fonts';

test.describe( 'Local Fonts screen', () => {
	test.describe.configure( { timeout: 180_000 } );

	test.beforeAll( () => {
		testsCli( 'mkdir -p wp-content/mu-plugins && cp wp-content/plugins/performant-local-fonts/tests/e2e/fixtures/google-stub.php wp-content/mu-plugins/perffonts-google-stub.php && wp option delete perffonts_scan' );
	} );

	test.afterAll( () => {
		testsCli( 'rm -f wp-content/mu-plugins/perffonts-google-stub.php; wp option delete perffonts_scan' );
	} );

	test( 'Scan finds the three families, Remove all returns to the empty state', async ( { page } ) => {
		await page.goto( SCREEN );
		await expect( page.getByText( 'Not scanned yet' ) ).toBeVisible();
		await expect( page.getByRole( 'button', { name: 'Scan', exact: true } ) ).toHaveCount( 1 );

		await page.getByRole( 'button', { name: 'Scan', exact: true } ).click();
		// A real site's visitors and WP-Cron run the batches; here the test runs the due ones so it doesn't wait on the spawn.
		const diagnose = async () => 'State: ' + testsCli( 'wp option get perffonts_scan --format=json' ).slice( 0, 2500 ) + ' PAGE: ' + ( await page.locator( '#wpbody-content' ).innerText() ).slice( 0, 800 );
		try {
			await expect
				.poll(
					async () => {
						runDueCron();
						return page.locator( '.perffonts-families' ).count();
					},
					{ timeout: 90_000, intervals: [ 3_000 ] }
				)
				.toBeGreaterThan( 0 );
		} catch ( error ) {
			throw new Error( await diagnose() + ' / ' + String( error ).slice( 0, 200 ) );
		}

		const table = page.locator( '.perffonts-families' );
		for ( const [ family, source ] of [ [ 'Inter', 'enqueue' ], [ 'Lora', 'link' ], [ 'Roboto Mono', 'import' ] ] ) {
			const row = table.locator( 'tr', { hasText: family } );
			await expect( row ).toContainText( source );
			await expect( row ).toContainText( 'Stored' );
		}

		page.once( 'dialog', ( dialog ) => dialog.accept() );
		await page.getByRole( 'button', { name: 'Remove all local fonts' } ).click();
		await expect( page.getByText( 'Not scanned yet' ) ).toBeVisible();
	} );
} );
