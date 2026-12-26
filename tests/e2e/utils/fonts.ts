import type { Page } from '@playwright/test';
import { testsCli, wpCli } from './debug-log';

// Setup for the browser specs that run on the perffonts-fixture theme (SPEC §12): the theme, the Google
// stand-in, a Scan, and a recorder of every browser request.
const THEME = 'perffonts-fixture';
const PLUGIN = 'wp-content/plugins/performant-local-fonts';
export const GOOGLE_HOSTS = [ 'fonts.googleapis.com', 'fonts.gstatic.com' ];
export const FONT_FOLDER = '/wp-content/uploads/performant-local-fonts/';

/** Activate the fixture theme, answer Google from tests/fixtures/google, and run a Scan. */
export function setUpFixtureSite(): void {
	testsCli(
		`mkdir -p wp-content/mu-plugins && cp -r ${ PLUGIN }/tests/fixtures/themes/${ THEME } wp-content/themes/ && cp ${ PLUGIN }/tests/e2e/fixtures/google-stub.php wp-content/mu-plugins/perffonts-google-stub.php && wp option delete perffonts_scan; wp theme activate ${ THEME }`
	);
	const out = wpCli( 'local-fonts scan' );
	if ( ! /Inter/.test( out ) || ! /Lora/.test( out ) || ! /Roboto Mono/.test( out ) ) {
		throw new Error( 'The Scan did not store the three fixture families: ' + out );
	}
}

/** Undo setUpFixtureSite(): clear the fonts, remove the stand-in and the copied theme, back to a default theme. */
export function tearDownFixtureSite(): void {
	testsCli(
		`wp plugin activate performant-local-fonts; wp local-fonts clear --yes; rm -f wp-content/mu-plugins/perffonts-google-stub.php; wp theme activate $(wp theme list --field=name --status=inactive | grep -v ${ THEME } | grep -m1 '^twenty'); rm -rf wp-content/themes/${ THEME }; wp option delete theme_mods_${ THEME }`
	);
}

/** Stored family name => the hash of its folder, from perffonts_map. */
export function familyHashes(): Record< string, string > {
	const map = JSON.parse( wpCli( 'option get perffonts_map --format=json' ) ) as Record< string, { families: string[] } >;
	const hashes: Record< string, string > = {};
	for ( const [ hash, entry ] of Object.entries( map ) ) {
		for ( const family of entry.families ) {
			hashes[ family ] = hash;
		}
	}
	return hashes;
}

/**
 * Record every URL the page requests, aborting any to a host other than the tests site, so no spec
 * touches the internet. Aborted requests are recorded too.
 */
export async function recordRequests( page: Page, siteHost: string ): Promise< string[] > {
	const urls: string[] = [];
	page.on( 'request', ( request ) => urls.push( request.url() ) );
	await page.context().route( '**/*', ( route ) => {
		const { host } = new URL( route.request().url() );
		return host === siteHost ? route.continue() : route.abort();
	} );
	return urls;
}

export function isGoogleFontUrl( url: string ): boolean {
	return GOOGLE_HOSTS.includes( new URL( url ).hostname );
}
