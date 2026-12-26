import { randomBytes } from 'node:crypto';
import type { APIRequestContext } from '@playwright/test';
import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { securityProbe, wpCli } from '../utils/debug-log';
import { familyHashes, setUpFixtureSite, tearDownFixtureSite } from '../utils/fonts';
import { submitLoginForm } from '../utils/login';
import { setPluginStatus } from '../utils/main-flow';

// Org pain suite, security (QUALITY §3, SPEC §13): every entry point of ours refuses anonymous users,
// subscribers and requests without a valid nonce, and nothing changes. Our entry points are the REST
// routes of Admin\FontsRest (SPEC §9, #50); there is no admin-ajax or admin-post action. The first test
// fails when one is added, until it is added here with its refusals: anonymous, a subscriber with their
// own valid nonce, and the administrator with a missing or wrong one. tests/e2e/fixtures/security-probe.php
// lists our hooks and routes, and gives a user's own nonce for an action (`nonce_for`).
const BASE = '/performant-local-fonts/v1';
const ROUTES = [ BASE, `${ BASE }/families`, `${ BASE }/families/(?P<id>[0-9a-f]{32})/refetch`, `${ BASE }/scan`, `${ BASE }/settings` ];
const AJAX: string[] = [];
const ADMIN_POST: string[] = [];
const WRONG_NONCE = 'a1b2c3d4e5';

type Probe = { ajax: string[]; admin_post: string[]; rest: string[]; nonce: string };
type Call = { method: 'GET' | 'POST' | 'DELETE'; path: string; data?: Record< string, unknown > };

async function probe( request: APIRequestContext, nonceFor = '' ): Promise< Probe > {
	const response = await request.get( `/wp-admin/admin-ajax.php?action=e2e_security_probe&nonce_for=${ nonceFor }` );
	expect( response.status(), 'the security probe answers' ).toBe( 200 );
	return ( await response.json() ) as Probe;
}

/** Send one call as the request's user. No X-WP-Nonce header when `nonce` is null. */
function send( request: APIRequestContext, call: Call, nonce: string | null ) {
	return request.fetch( `/index.php?rest_route=${ BASE }${ call.path }`, {
		method: call.method,
		headers: null === nonce ? {} : { 'X-WP-Nonce': nonce },
		data: call.data,
		maxRedirects: 0,
	} );
}

/** What a refused call must not change: the font map, the settings and the Scan state. */
function state(): string {
	return [ 'perffonts_map', 'perffonts_settings', 'perffonts_scan' ]
		.map( ( option ) => wpCli( `option get ${ option } --format=json` ) )
		.join( '\n' );
}

test.describe( 'Org pain suite: our entry points refuse callers without the right', () => {
	// Every call, with the family the re-fetch names: a refusal must come before the route runs.
	let calls: Call[] = [];

	test.beforeAll( async ( { requestUtils } ) => {
		await setPluginStatus( requestUtils, 'active' );
		setUpFixtureSite();
		securityProbe( 'on' );
		const id = Object.values( familyHashes() )[ 0 ];
		calls = [
			{ method: 'POST', path: '/scan' },
			{ method: 'GET', path: '/scan' },
			{ method: 'POST', path: `/families/${ id }/refetch` },
			{ method: 'DELETE', path: '/families' },
			{ method: 'POST', path: '/settings', data: { keep_data: true } },
		];
	} );

	test.afterAll( () => {
		securityProbe( 'off' );
		tearDownFixtureSite();
	} );

	test.describe( 'as the administrator', () => {
		test( 'the entry points are the routes this spec checks', async ( { page } ) => {
			const found = await probe( page.request );
			expect( [ ...found.rest ].sort(), 'REST routes of ours (add them to this spec)' ).toEqual( [ ...ROUTES ].sort() );
			expect( found.ajax, 'admin-ajax actions of ours (add them to this spec)' ).toEqual( AJAX );
			expect( found.admin_post, 'admin-post actions of ours (add them to this spec)' ).toEqual( ADMIN_POST );
		} );

		test( 'without a nonce or with a wrong one: refused, nothing changes', async ( { page } ) => {
			const before = state();
			expect( before, 'the fixture site has stored families' ).toContain( 'Inter' );
			for ( const call of calls ) {
				const label = `${ call.method } ${ call.path }`;
				const missing = await send( page.request, call, null );
				expect( missing.status(), `${ label }, no nonce: the cookie alone is not a login` ).toBe( 401 );
				for ( const nonce of [ '', WRONG_NONCE ] ) {
					const wrong = await send( page.request, call, nonce );
					expect( wrong.status(), `${ label }, nonce ${ JSON.stringify( nonce ) }` ).toBe( 403 );
				}
				expect( state(), `${ label } changed nothing` ).toBe( before );
			}
		} );

		test( 'with the nonce the same routes answer: the refusals above are the nonce\'s', async ( { page } ) => {
			const nonce = ( await probe( page.request, 'wp_rest' ) ).nonce;
			const response = await send( page.request, { method: 'GET', path: '/scan' }, nonce );
			expect( response.status() ).toBe( 200 );
		} );
	} );

	test.describe( 'as a subscriber', () => {
		test.use( { storageState: { cookies: [], origins: [] } } );
		const login = 'perffonts_e2e_subscriber';
		const password = `E2e${ randomBytes( 16 ).toString( 'hex' ) }`;

		test.beforeAll( () => {
			wpCli( `user delete ${ login } --yes` );
			wpCli( `user create ${ login } ${ login }@example.com --role=subscriber --user_pass=${ password }` );
		} );

		test.afterAll( () => {
			wpCli( `user delete ${ login } --yes` );
		} );

		test( 'even with their own valid nonce: 403, nothing changes', async ( { page } ) => {
			await submitLoginForm( page, login, password );
			const nonce = ( await probe( page.request, 'wp_rest' ) ).nonce;
			expect( nonce, 'the subscriber has a nonce of their own' ).not.toBe( '' );
			const before = state();
			for ( const call of calls ) {
				const response = await send( page.request, call, nonce );
				expect( response.status(), `${ call.method } ${ call.path }` ).toBe( 403 );
				expect( state(), `${ call.method } ${ call.path } changed nothing` ).toBe( before );
			}
		} );
	} );

	test.describe( 'anonymous', () => {
		test.use( { storageState: { cookies: [], origins: [] } } );

		test( 'every route: 401, nothing changes', async ( { page } ) => {
			const before = state();
			for ( const call of calls ) {
				const response = await send( page.request, call, null );
				expect( response.status(), `${ call.method } ${ call.path }` ).toBe( 401 );
				expect( state(), `${ call.method } ${ call.path } changed nothing` ).toBe( before );
			}
		} );
	} );
} );
