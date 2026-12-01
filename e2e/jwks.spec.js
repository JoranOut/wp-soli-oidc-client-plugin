/**
 * ID token signature verification warning.
 *
 * Without a JWKS endpoint the OIDC client decodes the ID token without checking
 * its signature. The plugin does not enforce one but warns administrators.
 *
 * Verification itself is not exercised here: the test provider signs tokens
 * without a `kid` header and publishes keys without one, and the client's JWT
 * library refuses to pick a key from a set without it.
 */
const { test, expect } = require( '@playwright/test' );
const { CLIENT_URL, PROVIDER_URL } = require( './urls' );
const { loginAsAdmin, ajax } = require( './helpers' );

const JWKS_URL = `${ PROVIDER_URL.replace( 'localhost', 'host.docker.internal' ) }/.well-known/jwks.json`;
const ISSUER = `${ PROVIDER_URL }/`;

const NOTICE = '.soli-oidc-client-jwks-notice';

test.describe( 'JWKS', () => {
	let admin;

	test.beforeEach( async ( { browser } ) => {
		admin = await browser.newPage();
		await loginAsAdmin( admin );
	} );

	test.afterEach( async () => {
		await ajax( admin, 'soli_oidc_test_set_jwks', { jwks: '', issuer: '' } );
		await admin.close();
	} );

	test( 'administrators are warned while no JWKS endpoint is configured', async () => {
		await ajax( admin, 'soli_oidc_test_set_jwks', { jwks: '', issuer: '' } );
		await admin.goto( `${ CLIENT_URL }/wp-admin/` );
		await expect( admin.locator( NOTICE ) ).toBeVisible();
		await expect( admin.locator( NOTICE ) ).toContainText( 'OIDC_ENDPOINT_JWKS_URL' );
		await expect( admin.locator( NOTICE ) ).toContainText( 'OIDC_ISSUER' );

		await ajax( admin, 'soli_oidc_test_set_jwks', { jwks: JWKS_URL, issuer: ISSUER } );
		await admin.goto( `${ CLIENT_URL }/wp-admin/` );
		await expect( admin.locator( NOTICE ) ).toHaveCount( 0 );
	} );
} );
