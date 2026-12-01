/**
 * Local password login is for administrators only.
 *
 * Members sign in through the identity provider. A password login, a password
 * reset or an application password would give a member a session that never
 * re-syncs claims, so the plugin refuses all three for non-administrators.
 */
const { test, expect } = require( '@playwright/test' );
const { CLIENT_URL } = require( './urls' );
const { fillLoginForm, loginAsAdmin, ajax } = require( './helpers' );

const MEMBER = {
	login: 'localmember',
	email: 'localmember@example.test',
	password: 'member-pass-123',
};

/**
 * Submit the native login form and return the error text shown.
 *
 * @param {import('@playwright/test').Page} page
 * @param {string}                          login
 * @param {string}                          password
 */
async function submitPasswordLogin( page, login, password ) {
	await page.goto( `${ CLIENT_URL }/wp-login.php?bypass-sso` );
	await fillLoginForm( page, login, password );
	await Promise.all( [
		page.waitForLoadState( 'domcontentloaded' ),
		page.locator( '#wp-submit' ).click(),
	] );
	await expect( page.locator( '#login_error' ) ).toBeVisible();
	return ( await page.locator( '#login_error' ).textContent() ).trim();
}

/**
 * Post the lost-password form and return where WordPress redirects.
 *
 * Read from the response rather than the page: the client runs login_type=auto,
 * so following the redirect would land on the provider.
 *
 * @param {import('@playwright/test').APIRequestContext} request
 * @param {string}                                       login
 */
async function submitLostPassword( request, login ) {
	const response = await request.post(
		`${ CLIENT_URL }/wp-login.php?action=lostpassword`,
		{
			form: { user_login: login, 'wp-submit': 'Get New Password' },
			maxRedirects: 0,
		}
	);
	return { status: response.status(), location: response.headers().location };
}

test.describe( 'Local login guard', () => {
	test.beforeEach( async ( { browser } ) => {
		const admin = await browser.newPage();
		await loginAsAdmin( admin );
		const { body } = await ajax( admin, 'soli_oidc_test_create_user', {
			...MEMBER,
			role: 'editor',
		} );
		expect( body.success ).toBe( true );
		await admin.close();
	} );

	test.afterAll( async ( { browser } ) => {
		const admin = await browser.newPage();
		await loginAsAdmin( admin );
		await ajax( admin, 'soli_oidc_test_delete_user', { login: MEMBER.login } );
		await admin.close();
	} );

	test( 'a non-administrator cannot log in with the correct password', async ( {
		page,
		context,
	} ) => {
		await context.clearCookies();
		await submitPasswordLogin( page, MEMBER.login, MEMBER.password );

		expect( page.url() ).not.toContain( 'wp-admin' );
		const cookies = await context.cookies( CLIENT_URL );
		expect(
			cookies.filter( ( c ) => c.name.startsWith( 'wordpress_logged_in' ) )
		).toHaveLength( 0 );
	} );

	test( 'the refusal reads exactly like a wrong password or an unknown user', async ( {
		page,
		context,
	} ) => {
		await context.clearCookies();
		const refused = await submitPasswordLogin( page, MEMBER.login, MEMBER.password );
		const wrongPassword = await submitPasswordLogin( page, MEMBER.login, 'not-the-password' );
		const unknownUser = await submitPasswordLogin( page, 'nobody-here', 'whatever' );
		const unknownEmail = await submitPasswordLogin( page, 'nobody@example.test', 'whatever' );

		expect( wrongPassword ).toBe( refused );
		expect( unknownUser ).toBe( refused );
		expect( unknownEmail ).toBe( refused );
		// Core names the account in its own errors; ours must not.
		expect( refused ).not.toContain( MEMBER.login );
	} );

	test( 'an administrator still logs in with a password', async ( { page, context } ) => {
		await context.clearCookies();
		await loginAsAdmin( page );
		await expect( page.locator( '#wpadminbar' ) ).toBeVisible();
	} );

	test( 'a non-administrator cannot request a password reset, and the form does not say so', async ( {
		page,
		playwright,
	} ) => {
		const request = await playwright.request.newContext();
		const member = await submitLostPassword( request, MEMBER.login );
		const unknown = await submitLostPassword( request, 'nobody-here' );
		await request.dispose();

		// Both answers are core's own success redirect.
		expect( member.status ).toBe( 302 );
		expect( member.location ).toMatch( /wp-login\.php\?checkemail=confirm$/ );
		expect( unknown ).toEqual( member );

		await loginAsAdmin( page );
		const { body } = await ajax( page, 'soli_oidc_test_user_state', {
			login: MEMBER.login,
		} );

		// No reset key was generated, so no usable link exists.
		expect( body.data.reset_key ).toBe( false );
	} );

	test( 'an administrator can still request a password reset', async ( {
		page,
		playwright,
	} ) => {
		const ADMIN = { login: 'breakglass', email: 'breakglass@example.test' };
		await loginAsAdmin( page );
		await ajax( page, 'soli_oidc_test_create_user', {
			...ADMIN,
			password: 'breakglass-pass-123',
			role: 'administrator',
		} );

		const request = await playwright.request.newContext();
		await submitLostPassword( request, ADMIN.login );
		await request.dispose();

		// wp-env may not deliver mail, so assert on the key rather than the page.
		const { body } = await ajax( page, 'soli_oidc_test_user_state', {
			login: ADMIN.login,
		} );
		await ajax( page, 'soli_oidc_test_delete_user', { login: ADMIN.login } );

		expect( body.data.reset_key ).toBe( true );
	} );

	test( 'application passwords work for administrators only', async ( {
		page,
		request,
	} ) => {
		await loginAsAdmin( page );

		const me = async ( login, password ) =>
			request.get( `${ CLIENT_URL }/?rest_route=/wp/v2/users/me`, {
				headers: {
					Authorization:
						'Basic ' +
						Buffer.from( `${ login }:${ password }` ).toString( 'base64' ),
				},
			} );

		const adminPassword = (
			await ajax( page, 'soli_oidc_test_create_app_password', { login: 'admin' } )
		).body.data.password;
		const memberPassword = (
			await ajax( page, 'soli_oidc_test_create_app_password', {
				login: MEMBER.login,
			} )
		).body.data.password;

		// Proves the route and Basic auth work, so the member's 401 means something.
		const adminResponse = await me( 'admin', adminPassword );
		expect( adminResponse.status() ).toBe( 200 );
		expect( ( await adminResponse.json() ).slug ).toBe( 'admin' );

		const memberResponse = await me( MEMBER.login, memberPassword );
		expect( memberResponse.status() ).toBe( 401 );
	} );
} );
