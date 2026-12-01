/**
 * Linking a provider identity to an existing local account.
 *
 * The OIDC client can attach a provider login to a local account that merely
 * shares its e-mail or username. Whoever controls those claims would take that
 * account over, so the plugin forces linking off. SOLI_OIDC_CLIENT_ALLOW_ACCOUNT_LINKING
 * re-enables it for a migration, but never for an account with manage_options.
 *
 * The provider's editoruser (editor@soli.nl) plays the incoming identity; a
 * local account with the same e-mail plays the target.
 */
const { test, expect } = require( '@playwright/test' );
const { CLIENT_URL, PROVIDER_URL } = require( './urls' );
const { loginAsAdmin, ajax } = require( './helpers' );

const PROVIDER_USER = { login: 'editoruser', password: 'testpass', email: 'editor@soli.nl' };
const TARGET_LOGIN = 'linktarget';

const escape = ( s ) => s.replace( /[.*+?^${}()|[\]\\]/g, '\\$&' );

/**
 * Run the SSO handshake and return the client URL it ends on.
 *
 * @param {import('@playwright/test').Browser} browser
 */
async function ssoAsProviderUser( browser ) {
	const context = await browser.newContext();
	const page = await context.newPage();

	await page.goto( `${ CLIENT_URL }/wp-login.php` );
	await expect( page ).toHaveURL( new RegExp( escape( PROVIDER_URL ) ) );
	await page.locator( '#user_login' ).fill( PROVIDER_USER.login );
	await page.locator( '#user_pass' ).fill( PROVIDER_USER.password );
	await page.locator( '#wp-submit' ).click();

	const authorize = page.locator( 'input[name="authorize"], button[name="authorize"]' );
	if ( await authorize.isVisible( { timeout: 5000 } ).catch( () => false ) ) {
		await authorize.click();
	}

	await expect( page ).toHaveURL( new RegExp( escape( CLIENT_URL ) ), {
		timeout: 15000,
	} );
	const url = page.url();
	// Ask the client itself: cookies cannot tell, both sites share the localhost cookie jar.
	const loggedIn = await page.evaluate( async ( base ) => {
		const response = await fetch(
			`${ base }/wp-admin/admin-ajax.php?action=soli_oidc_check_assignments`,
			{ credentials: 'same-origin' }
		);
		return response.ok;
	}, CLIENT_URL );
	await context.close();

	return { url, loggedIn };
}

/**
 * Prepare a local target account and the linking settings.
 *
 * @param {import('@playwright/test').Page} admin
 * @param {Object}                          options
 */
async function arrange( admin, { role, hatch } ) {
	await ajax( admin, 'soli_oidc_test_delete_user', { login: PROVIDER_USER.login } );
	// Stored as on: proves the plugin overrides the site's own setting.
	await ajax( admin, 'soli_oidc_test_set_linking', { stored: 1, hatch: hatch ? 1 : 0 } );
	const { body } = await ajax( admin, 'soli_oidc_test_create_user', {
		login: TARGET_LOGIN,
		email: PROVIDER_USER.email,
		password: 'target-pass-123',
		role,
	} );
	expect( body.success ).toBe( true );
}

async function targetState( admin ) {
	return ( await ajax( admin, 'soli_oidc_test_user_state', { login: TARGET_LOGIN } ) ).body.data;
}

test.describe( 'Account linking', () => {
	let admin;

	test.beforeEach( async ( { browser } ) => {
		admin = await browser.newPage();
		await loginAsAdmin( admin );
	} );

	test.afterEach( async () => {
		await ajax( admin, 'soli_oidc_test_set_linking', { stored: 0, hatch: 0 } );
		await ajax( admin, 'soli_oidc_test_delete_user', { login: TARGET_LOGIN } );
		await admin.close();
	} );

	test( 'a provider login is not linked to a local account with the same e-mail', async ( {
		browser,
	} ) => {
		await arrange( admin, { role: 'subscriber', hatch: false } );

		const result = await ssoAsProviderUser( browser );

		expect( result.url ).toContain( 'login-error' );
		expect( result.loggedIn ).toBe( false );
		expect( ( await targetState( admin ) ).subject ).toBeNull();
	} );

	test( 'the escape hatch links a non-administrator account', async ( { browser } ) => {
		await arrange( admin, { role: 'subscriber', hatch: true } );

		const result = await ssoAsProviderUser( browser );

		expect( result.url ).not.toContain( 'login-error' );
		expect( result.loggedIn ).toBe( true );
		expect( ( await targetState( admin ) ).subject ).toBe( PROVIDER_USER.login );
	} );

	test( 'the escape hatch never links an administrator account', async ( { browser } ) => {
		await arrange( admin, { role: 'administrator', hatch: true } );

		const result = await ssoAsProviderUser( browser );

		expect( result.url ).toContain( 'login-error=soli-link-refused' );
		expect( result.loggedIn ).toBe( false );

		const state = await targetState( admin );
		expect( state.subject ).toBeNull();
		expect( state.roles ).toEqual( [ 'administrator' ] );
	} );
} );
