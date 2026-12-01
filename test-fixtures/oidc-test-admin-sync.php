<?php
/**
 * Test Fixture: Administrator Sync
 *
 * Lets the E2E suite toggle SOLI_OIDC_CLIENT_SYNC_ADMINISTRATOR without editing
 * wp-config.php, and give a scratch user a role and stored assignments directly.
 * Mounted only by .wp-env.json; every endpoint is administrator-only.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( get_option( 'soli_test_sync_administrator' ) && ! defined( 'SOLI_OIDC_CLIENT_SYNC_ADMINISTRATOR' ) ) {
	define( 'SOLI_OIDC_CLIENT_SYNC_ADMINISTRATOR', true );
}

/**
 * Params: enabled (0|1).
 */
add_action( 'wp_ajax_soli_oidc_test_set_admin_sync', function () {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_send_json_error( 'forbidden', 403 );
	}

	update_option( 'soli_test_sync_administrator', empty( $_REQUEST['enabled'] ) ? 0 : 1 );

	wp_send_json_success( true );
} );

/**
 * Set a user's role and, optionally, stored assignments, bypassing claim sync.
 *
 * Params: login, role, assignments (JSON, optional).
 */
add_action( 'wp_ajax_soli_oidc_test_set_user_role', function () {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_send_json_error( 'forbidden', 403 );
	}

	$user = get_user_by( 'login', sanitize_user( wp_unslash( $_REQUEST['login'] ?? '' ) ) );

	if ( ! $user ) {
		wp_send_json_error( 'no such user', 404 );
	}

	$user->set_role( sanitize_key( wp_unslash( $_REQUEST['role'] ?? '' ) ) );

	if ( isset( $_REQUEST['assignments'] ) ) {
		update_user_meta( $user->ID, 'soli_oidc_assignments', json_decode( wp_unslash( $_REQUEST['assignments'] ), true ) );
	}

	wp_send_json_success( true );
} );
