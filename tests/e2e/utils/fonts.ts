import { readFileSync } from 'node:fs';
import path from 'node:path';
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
	setUpFixtureTheme();
	const out = wpCli( 'local-fonts scan' );
	if ( ! /Inter/.test( out ) || ! /Lora/.test( out ) || ! /Roboto Mono/.test( out ) ) {
		throw new Error( 'The Scan did not store the three fixture families: ' + out );
	}
}

/** The fixture theme and the Google stand-in, with no Scan stored (setUpFixtureSite() then scans). */
export function setUpFixtureTheme(): void {
	testsCli(
		`mkdir -p wp-content/mu-plugins && cp -r ${ PLUGIN }/tests/fixtures/themes/${ THEME } wp-content/themes/ && cp ${ PLUGIN }/tests/e2e/fixtures/google-stub.php wp-content/mu-plugins/perffonts-google-stub.php && wp option delete perffonts_scan; wp theme activate ${ THEME }`
	);
}

/** Undo setUpFixtureSite(): clear the fonts, remove the stand-in and the copied theme, back to a default theme. */
export function tearDownFixtureSite(): void {
	testsCli(
		`wp plugin activate performant-local-fonts; wp local-fonts clear --yes; rm -f wp-content/mu-plugins/perffonts-google-stub.php; wp theme activate $(wp theme list --field=name --status=inactive | grep -v ${ THEME } | grep -m1 '^twenty'); rm -rf wp-content/themes/${ THEME }; wp option delete theme_mods_${ THEME }`
	);
}

/** Stored family name => the hash of its folder, from perffonts_map. */
export function familyHashes(): Record< string, string > {
	const map = JSON.parse( wpCli( 'option get perffonts_map --format=json' ) ) as Record< string, { families?: string[] } >;
	const hashes: Record< string, string > = {};
	for ( const [ hash, entry ] of Object.entries( map ) ) {
		// Stylesheet-file copies share the map and carry no families.
		for ( const family of entry.families ?? [] ) {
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

const PINNED: { slug: string; version: string }[] = JSON.parse(
	readFileSync( path.join( __dirname, '..', 'plugins.json' ), 'utf8' )
);

/**
 * Install (unless already there at the pinned version) and activate a plugin from tests/e2e/plugins.json.
 * Returns whether this call installed it, so removePinnedPlugin() deletes only what a spec added.
 */
export function addPinnedPlugin( slug: string ): boolean {
	const pin = PINNED.find( ( plugin ) => plugin.slug === slug );
	if ( ! pin ) {
		throw new Error( `${ slug } is not in tests/e2e/plugins.json` );
	}
	const installed = wpCli( `plugin get ${ slug } --field=version 2>/dev/null` ).trim() === pin.version;
	if ( ! installed ) {
		testsCli( `wp plugin install ${ slug } --version=${ pin.version } --force` );
	}
	testsCli( `wp plugin activate ${ slug }` );
	return ! installed;
}

/** Deactivate a plugin addPinnedPlugin() added, and delete it when that call installed it. */
export function removePinnedPlugin( slug: string, installedHere: boolean ): void {
	wpCli( `plugin deactivate ${ slug }` );
	if ( installedHere ) {
		wpCli( `plugin delete ${ slug }` );
	}
}

const THEMES: { slug: string; version: string; note: string }[] = JSON.parse(
	readFileSync( path.join( __dirname, '..', 'themes.json' ), 'utf8' )
);

/** The popular themes of SPEC §11 that load Google fonts, pinned in tests/e2e/themes.json. */
export function pinnedThemes(): { slug: string; version: string; note: string }[] {
	return THEMES;
}

/**
 * Install (unless already there at the pinned version) and activate a theme from tests/e2e/themes.json.
 * Returns whether this call installed it, so removePinnedTheme() deletes only what a spec added.
 */
export function addPinnedTheme( slug: string ): boolean {
	const pin = THEMES.find( ( theme ) => theme.slug === slug );
	if ( ! pin ) {
		throw new Error( `${ slug } is not in tests/e2e/themes.json` );
	}
	const installed = wpCli( `theme get ${ slug } --field=version 2>/dev/null` ).trim() === pin.version;
	if ( ! installed ) {
		testsCli( `wp theme install ${ slug } --version=${ pin.version } --force` );
	}
	testsCli( `wp theme activate ${ slug }` );
	return ! installed;
}

/** Delete a theme addPinnedTheme() installed, and its theme mods. The spec activates another theme first. */
export function removePinnedTheme( slug: string, installedHere: boolean ): void {
	if ( installedHere ) {
		wpCli( `theme delete ${ slug }` );
	}
	wpCli( `option delete theme_mods_${ slug }` );
}

/** The Google stand-in alone: it answers Google, and adds no fonts of its own to the page. */
export function setUpGoogleStub(): void {
	testsCli(
		`mkdir -p wp-content/mu-plugins && cp ${ PLUGIN }/tests/e2e/fixtures/google-stub.php wp-content/mu-plugins/perffonts-google-stub.php && wp option update perffonts_stub_themes_only 1`
	);
}

/** Undo setUpGoogleStub(): clear the fonts and the Scan, remove the stand-in, back to a default theme. */
export function tearDownGoogleStub(): void {
	testsCli(
		`wp local-fonts clear --yes; wp option delete perffonts_scan; wp option delete perffonts_stub_themes_only; rm -f wp-content/mu-plugins/perffonts-google-stub.php; wp theme activate $(wp theme list --field=name | grep -m1 '^twenty')`
	);
}

/** The visitor's view: a browser context with no login cookie, so page caches and optimisers act. */
export const LOGGED_OUT = { cookies: [], origins: [] };

export function isGoogleFontUrl( url: string ): boolean {
	return GOOGLE_HOSTS.includes( new URL( url ).hostname );
}
