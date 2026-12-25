<?php
/**
 * Test Fixture: OIDC Test Helper
 *
 * This mu-plugin runs on the OIDC client environment and exposes AJAX endpoints
 * the E2E suite uses to inspect and drive the plugin.
 *
 * It is only ever mounted by .wp-env.json, never shipped in a release, but every
 * endpoint is still capability-gated so a stray copy cannot leak or mutate data.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Lets the suite exercise the linking escape hatch without editing wp-config.php.
if ( get_option( 'soli_test_allow_account_linking' ) && ! defined( 'SOLI_OIDC_CLIENT_ALLOW_ACCOUNT_LINKING' ) ) {
	define( 'SOLI_OIDC_CLIENT_ALLOW_ACCOUNT_LINKING', true );
}

// WooCommerce is not installed here, so register the role it gives webshop customers.
add_action( 'init', function () {
	if ( ! wp_roles()->is_role( 'customer' ) ) {
		add_role( 'customer', 'Customer', array( 'read' => true ) );
	}
} );

/**
 * Reject the request unless the caller is an administrator.
 */
function soli_oidc_test_require_admin(): void {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_send_json_error( 'forbidden', 403 );
	}
}

/**
 * Report the current user's synced assignments.
 */
add_action( 'wp_ajax_soli_oidc_check_assignments', function () {
	wp_send_json_success( get_user_meta( get_current_user_id(), 'soli_oidc_assignments', true ) );
} );

/**
 * Report what the plugin registered on this request.
 *
 * Proves the plugin loaded, defined its constants and wired its hooks, without
 * needing the identity provider at all.
 */
add_action( 'wp_ajax_soli_oidc_test_status', function () {
	soli_oidc_test_require_admin();

	wp_send_json_success(
		array(
			'version'             => defined( 'SOLI_OIDC_CLIENT__PLUGIN_VERSION' ) ? SOLI_OIDC_CLIENT__PLUGIN_VERSION : null,
			'classes'             => array(
				'Dependency_Checker' => class_exists( '\Soli\OidcClient\Dependency_Checker' ),
				'Settings'           => class_exists( '\Soli\OidcClient\Settings' ),
				'Role_Sync'          => class_exists( '\Soli\OidcClient\Role_Sync' ),
				'Assignments_Sync'   => class_exists( '\Soli\OidcClient\Assignments_Sync' ),
				'Login_Customizer'   => class_exists( '\Soli\OidcClient\Login_Customizer' ),
			),
			'claim_hook_registered' => (bool) has_action( 'openid-connect-generic-update-user-using-current-claim' ),
			'login_message_filter'  => (bool) has_filter( 'login_message' ),
			'oidc_client_active'    => \Soli\OidcClient\Dependency_Checker::is_oidc_client_active(),
		)
	);
} );

/**
 * Fire the provider's claim hook against a scratch user and report the result.
 *
 * This drives the plugin's real, registered `Role_Sync` and `Assignments_Sync`
 * callbacks through WordPress - it does not reimplement their logic - so the
 * claim-handling contract is covered without a live identity provider.
 *
 * Params:
 *   login - username of the scratch user (created as a subscriber if absent)
 *   claim - JSON-encoded claim payload
 */
add_action( 'wp_ajax_soli_oidc_test_apply_claim', function () {
	soli_oidc_test_require_admin();

	$login = isset( $_REQUEST['login'] ) ? sanitize_user( wp_unslash( $_REQUEST['login'] ) ) : '';
	$raw   = isset( $_REQUEST['claim'] ) ? wp_unslash( $_REQUEST['claim'] ) : '';

	if ( '' === $login ) {
		wp_send_json_error( 'missing login', 400 );
	}

	$claim = json_decode( $raw, true );

	if ( ! is_array( $claim ) ) {
		wp_send_json_error( 'claim must be a JSON object', 400 );
	}

	$user = get_user_by( 'login', $login );

	if ( ! $user ) {
		$user_id = wp_insert_user(
			array(
				'user_login' => $login,
				'user_pass'  => wp_generate_password( 24 ),
				'user_email' => $login . '@example.test',
				'role'       => 'subscriber',
			)
		);

		if ( is_wp_error( $user_id ) ) {
			wp_send_json_error( $user_id->get_error_message(), 500 );
		}

		$user = get_user_by( 'id', $user_id );
	}

	do_action( 'openid-connect-generic-update-user-using-current-claim', $user, $claim );

	// Read the result back from the database rather than the in-memory object.
	$fresh = get_user_by( 'id', $user->ID );

	wp_send_json_success(
		array(
			'roles'       => array_values( $fresh->roles ),
			'assignments' => get_user_meta( $fresh->ID, 'soli_oidc_assignments', true ),
		)
	);
} );

/**
 * Find a user by the `login` or `email` request parameter.
 *
 * @return WP_User|null
 */
function soli_oidc_test_find_user(): ?WP_User {
	$login = isset( $_REQUEST['login'] ) ? sanitize_user( wp_unslash( $_REQUEST['login'] ) ) : '';
	$email = isset( $_REQUEST['email'] ) ? sanitize_email( wp_unslash( $_REQUEST['email'] ) ) : '';

	$user = $login ? get_user_by( 'login', $login ) : false;

	if ( ! $user && $email ) {
		$user = get_user_by( 'email', $email );
	}

	return $user ?: null;
}

/**
 * Delete a scratch user (by login or email) so specs can start from a known state.
 */
add_action( 'wp_ajax_soli_oidc_test_delete_user', function () {
	soli_oidc_test_require_admin();

	$user = soli_oidc_test_find_user();

	if ( $user ) {
		require_once ABSPATH . 'wp-admin/includes/user.php';
		wp_delete_user( $user->ID );
	}

	wp_send_json_success( true );
} );

/**
 * Create a local user with a known password, replacing any user with that login or email.
 *
 * Params: login, email, role, password, subject (optional provider subject).
 */
add_action( 'wp_ajax_soli_oidc_test_create_user', function () {
	soli_oidc_test_require_admin();

	require_once ABSPATH . 'wp-admin/includes/user.php';

	foreach ( array( 'login', 'email' ) as $field ) {
		$existing = get_user_by( $field, isset( $_REQUEST[ $field ] ) ? wp_unslash( $_REQUEST[ $field ] ) : '' );
		if ( $existing ) {
			wp_delete_user( $existing->ID );
		}
	}

	$user_id = wp_insert_user(
		array(
			'user_login' => sanitize_user( wp_unslash( $_REQUEST['login'] ?? '' ) ),
			'user_email' => sanitize_email( wp_unslash( $_REQUEST['email'] ?? '' ) ),
			'user_pass'  => wp_unslash( $_REQUEST['password'] ?? '' ),
			'role'       => sanitize_key( wp_unslash( $_REQUEST['role'] ?? 'subscriber' ) ),
		)
	);

	if ( is_wp_error( $user_id ) ) {
		wp_send_json_error( $user_id->get_error_message(), 500 );
	}

	if ( ! empty( $_REQUEST['subject'] ) ) {
		update_user_option( $user_id, 'openid-connect-generic-subject-identity', sanitize_text_field( wp_unslash( $_REQUEST['subject'] ) ), true );
	}

	wp_send_json_success( array( 'id' => $user_id ) );
} );

/**
 * Report a user's roles, linked provider subject and whether a reset key is pending.
 */
add_action( 'wp_ajax_soli_oidc_test_user_state', function () {
	soli_oidc_test_require_admin();

	$user = soli_oidc_test_find_user();

	if ( ! $user ) {
		wp_send_json_success( array( 'exists' => false ) );
	}

	wp_send_json_success(
		array(
			'exists'    => true,
			'login'     => $user->user_login,
			'roles'     => array_values( $user->roles ),
			'subject'   => get_user_option( 'openid-connect-generic-subject-identity', $user->ID ) ?: null,
			'reset_key' => '' !== (string) $user->user_activation_key,
		)
	);
} );

/**
 * Create an application password for a user, bypassing the availability check the
 * plugin restricts, so the suite can prove the password is refused at use.
 */
add_action( 'wp_ajax_soli_oidc_test_create_app_password', function () {
	soli_oidc_test_require_admin();

	$user = soli_oidc_test_find_user();

	if ( ! $user ) {
		wp_send_json_error( 'no such user', 404 );
	}

	$created = WP_Application_Passwords::create_new_application_password( $user->ID, array( 'name' => 'e2e-' . wp_generate_password( 6, false ) ) );

	if ( is_wp_error( $created ) ) {
		wp_send_json_error( $created->get_error_message(), 500 );
	}

	wp_send_json_success( array( 'password' => $created[0] ) );
} );

/**
 * Set the stored link_existing_users value and the escape hatch.
 *
 * Params: stored (0|1), hatch (0|1).
 */
add_action( 'wp_ajax_soli_oidc_test_set_linking', function () {
	soli_oidc_test_require_admin();

	$settings                        = get_option( 'openid_connect_generic_settings', array() );
	$settings['link_existing_users'] = empty( $_REQUEST['stored'] ) ? '0' : '1';
	update_option( 'openid_connect_generic_settings', $settings );

	update_option( 'soli_test_allow_account_linking', empty( $_REQUEST['hatch'] ) ? 0 : 1 );

	wp_send_json_success( true );
} );

/**
 * Set the OIDC client's JWKS endpoint and issuer. Empty values clear them.
 *
 * Params: jwks, issuer.
 */
add_action( 'wp_ajax_soli_oidc_test_set_jwks', function () {
	soli_oidc_test_require_admin();

	$settings                  = get_option( 'openid_connect_generic_settings', array() );
	$settings['endpoint_jwks'] = esc_url_raw( wp_unslash( $_REQUEST['jwks'] ?? '' ) );
	$settings['issuer']        = sanitize_text_field( wp_unslash( $_REQUEST['issuer'] ?? '' ) );
	update_option( 'openid_connect_generic_settings', $settings );

	wp_send_json_success( true );
} );
