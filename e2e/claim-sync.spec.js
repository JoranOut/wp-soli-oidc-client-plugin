/**
 * Claim handling contract.
 *
 * Hermetic: fires the provider's real claim action
 * (`openid-connect-generic-update-user-using-current-claim`) against a scratch
 * user and reads the result back out of the database. The plugin's registered
 * Role_Sync and Assignments_Sync callbacks do the work - nothing here
 * reimplements their logic, and no identity provider is involved.
 */
const { test, expect } = require( '@playwright/test' );
const { loginAsAdmin, ajax } = require( './helpers' );

const SCRATCH_USER = 'claimtestuser';

/**
 * Apply a claim to the scratch user and return { roles, assignments }.
 *
 * @param {import('@playwright/test').Page} page
 * @param {Object}                          claim
 */
async function applyClaim( page, claim ) {
	const { status, body } = await ajax( page, 'soli_oidc_test_apply_claim', {
		login: SCRATCH_USER,
		claim: JSON.stringify( claim ),
	} );

	expect( status ).toBe( 200 );
	expect( body.success ).toBe( true );

	return body.data;
}

test.describe( 'Claim handling', () => {
	test.beforeEach( async ( { page } ) => {
		await loginAsAdmin( page );
		// Start each test from a freshly created subscriber.
		await ajax( page, 'soli_oidc_test_delete_user', { login: SCRATCH_USER } );
	} );

	test.afterAll( async ( { browser } ) => {
		const page = await browser.newPage();
		await loginAsAdmin( page );
		await ajax( page, 'soli_oidc_test_delete_user', { login: SCRATCH_USER } );
		await page.close();
	} );

	test( 'first valid role in the claim becomes the WordPress role', async ( {
		page,
	} ) => {
		const result = await applyClaim( page, { roles: [ 'editor' ] } );

		expect( result.roles ).toEqual( [ 'editor' ] );
	} );

	test( 'unknown roles are skipped in favour of the first valid one', async ( {
		page,
	} ) => {
		const result = await applyClaim( page, {
			roles: [ 'bestuurslid', 'not-a-role', 'author' ],
		} );

		expect( result.roles ).toEqual( [ 'author' ] );
	} );

	test( 'a claim with only unknown roles strips every role', async ( {
		page,
	} ) => {
		await applyClaim( page, { roles: [ 'editor' ] } );
		const result = await applyClaim( page, {
			roles: [ 'dirigent', 'penningmeester' ],
		} );

		expect( result.roles ).toEqual( [] );
	} );

	test( 'an empty roles array strips every role', async ( { page } ) => {
		await applyClaim( page, { roles: [ 'editor' ] } );
		const result = await applyClaim( page, { roles: [] } );

		expect( result.roles ).toEqual( [] );
	} );

	test( 'a missing roles claim strips every role', async ( { page } ) => {
		await applyClaim( page, { roles: [ 'editor' ] } );
		const result = await applyClaim( page, { email: 'x@example.test' } );

		expect( result.roles ).toEqual( [] );
	} );

	test( 'a non-array roles claim strips every role', async ( { page } ) => {
		await applyClaim( page, { roles: [ 'editor' ] } );
		const result = await applyClaim( page, { roles: 'editor' } );

		expect( result.roles ).toEqual( [] );
	} );

	test( 'administrator is not granted from a claim by default', async ( {
		page,
	} ) => {
		const first = await applyClaim( page, {
			roles: [ 'administrator', 'editor' ],
		} );
		expect( first.roles ).toEqual( [ 'editor' ] );

		const only = await applyClaim( page, { roles: [ 'administrator' ] } );
		expect( only.roles ).toEqual( [] );
	} );

	test( 'role values must match a grantable role exactly', async ( {
		page,
	} ) => {
		await applyClaim( page, { roles: [ 'subscriber' ] } );
		const result = await applyClaim( page, {
			roles: [ 'Editor', 'editor!', ' editor', 'Administrator!', [ 'editor' ], 5 ],
		} );

		expect( result.roles ).toEqual( [] );
	} );

	test( 'assignments are stored in user meta', async ( { page } ) => {
		const result = await applyClaim( page, {
			roles: [ 'subscriber' ],
			assignments: [
				{
					onderdeel_id: 1,
					instrument_soort_id: 5,
					instrument_soort: 'Trompet',
					instrument_familie: 'Koperblazers',
				},
			],
		} );

		expect( result.assignments ).toEqual( [
			{
				onderdeel_id: '1',
				instrument_soort_id: '5',
				instrument_soort: 'Trompet',
				instrument_familie: 'Koperblazers',
			},
		] );
	} );

	test( 'multiple assignments are all stored, in order', async ( {
		page,
	} ) => {
		const result = await applyClaim( page, {
			assignments: [
				{ onderdeel_id: 1, instrument_soort: 'Trompet' },
				{ onderdeel_id: 2, instrument_soort: 'Bugel' },
			],
		} );

		expect( result.assignments ).toEqual( [
			{ onderdeel_id: '1', instrument_soort: 'Trompet' },
			{ onderdeel_id: '2', instrument_soort: 'Bugel' },
		] );
	} );

	test( 'assignment values are escaped, not stored raw', async ( {
		page,
	} ) => {
		const result = await applyClaim( page, {
			assignments: [
				{
					onderdeel_id: 1,
					instrument_soort: '<script>alert(1)</script>Trompet',
				},
			],
		} );

		expect( result.assignments[ 0 ].instrument_soort ).not.toContain(
			'<script>'
		);
	} );

	test( 'non-object assignment entries are discarded', async ( { page } ) => {
		const result = await applyClaim( page, {
			assignments: [ 'nope', 42, { onderdeel_id: 3 } ],
		} );

		expect( result.assignments ).toEqual( [ { onderdeel_id: '3' } ] );
	} );

	test( 'an empty assignments array clears previously stored assignments', async ( {
		page,
	} ) => {
		await applyClaim( page, {
			assignments: [ { onderdeel_id: 1, instrument_soort: 'Trompet' } ],
		} );
		const result = await applyClaim( page, { assignments: [] } );

		expect( result.assignments ).toEqual( [] );
	} );

	test( 'a missing assignments claim clears stored assignments', async ( {
		page,
	} ) => {
		await applyClaim( page, {
			assignments: [ { onderdeel_id: 1, instrument_soort: 'Trompet' } ],
		} );
		const result = await applyClaim( page, { roles: [ 'subscriber' ] } );

		expect( result.assignments ).toEqual( [] );
	} );

	test( 'a non-array assignments claim clears stored assignments', async ( {
		page,
	} ) => {
		await applyClaim( page, {
			assignments: [ { onderdeel_id: 1, instrument_soort: 'Trompet' } ],
		} );
		const result = await applyClaim( page, { assignments: 'Trompet' } );

		expect( result.assignments ).toEqual( [] );
	} );

	test.describe( 'local administrators', () => {
		const STORED = [ { onderdeel_id: '1', instrument_soort: 'Trompet' } ];

		async function makeAdministrator( page ) {
			await applyClaim( page, { roles: [ 'subscriber' ] } );
			const { body } = await ajax( page, 'soli_oidc_test_set_user_role', {
				login: SCRATCH_USER,
				role: 'administrator',
				assignments: JSON.stringify( STORED ),
			} );
			expect( body.success ).toBe( true );
		}

		test.afterEach( async ( { page } ) => {
			await ajax( page, 'soli_oidc_test_set_admin_sync', { enabled: 0 } );
		} );

		test( 'are left untouched by any claim without the opt-in', async ( {
			page,
		} ) => {
			await makeAdministrator( page );

			for ( const claim of [
				{ roles: [] },
				{ roles: [ 'subscriber' ], assignments: [] },
				{},
			] ) {
				const result = await applyClaim( page, claim );
				expect( result.roles ).toEqual( [ 'administrator' ] );
				expect( result.assignments ).toEqual( STORED );
			}
		} );

		test( 'are synced like everyone else with the opt-in', async ( {
			page,
		} ) => {
			await ajax( page, 'soli_oidc_test_set_admin_sync', { enabled: 1 } );
			await makeAdministrator( page );

			const kept = await applyClaim( page, { roles: [ 'administrator' ] } );
			expect( kept.roles ).toEqual( [ 'administrator' ] );
			expect( kept.assignments ).toEqual( [] );

			const demoted = await applyClaim( page, { roles: [ 'editor' ] } );
			expect( demoted.roles ).toEqual( [ 'editor' ] );

			const promoted = await applyClaim( page, {
				roles: [ 'administrator' ],
			} );
			expect( promoted.roles ).toEqual( [ 'administrator' ] );
		} );
	} );
} );
