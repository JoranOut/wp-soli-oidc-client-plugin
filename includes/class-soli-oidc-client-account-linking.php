<?php

namespace Soli\OidcClient;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Account Linking
 *
 * Keeps the OIDC client from attaching a provider identity to an existing local
 * account by matching username or e-mail. Linking stays off unless
 * SOLI_OIDC_CLIENT_ALLOW_ACCOUNT_LINKING is true, and even then an account with
 * manage_options is never linked.
 */
class Account_Linking {

	/**
	 * Constant that re-enables linking, for a migration.
	 */
	const ALLOW_CONSTANT = 'SOLI_OIDC_CLIENT_ALLOW_ACCOUNT_LINKING';

	/**
	 * User option the OIDC client stores the provider subject in.
	 */
	const SUBJECT_OPTION = 'openid-connect-generic-subject-identity';

	/**
	 * Initialize the linking hooks
	 */
	public function init(): void {
		add_filter( 'openid-connect-generic-settings', array( $this, 'enforce_linking_setting' ) );
		add_action( 'openid-connect-generic-user-update', array( $this, 'refuse_privileged_link' ) );
	}

	/**
	 * Whether the escape hatch is on.
	 *
	 * @return bool
	 */
	public static function is_linking_allowed(): bool {
		return defined( self::ALLOW_CONSTANT ) && true === constant( self::ALLOW_CONSTANT );
	}

	/**
	 * Force link_existing_users off unless the escape hatch is on.
	 *
	 * @param object $settings The OIDC client settings object.
	 * @return object
	 */
	public function enforce_linking_setting( $settings ) {
		if ( is_object( $settings ) && ! self::is_linking_allowed() ) {
			$settings->link_existing_users = 0;
		}

		return $settings;
	}

	/**
	 * Undo a link the client just made to an administrator account and abort the login.
	 *
	 * The client only fires this action after matching an existing account and
	 * storing the subject on it, before any session exists.
	 *
	 * @param int $user_id The account the client linked.
	 */
	public function refuse_privileged_link( $user_id ): void {
		if ( ! user_can( (int) $user_id, 'manage_options' ) ) {
			return;
		}

		delete_user_option( (int) $user_id, self::SUBJECT_OPTION, true );

		wp_safe_redirect(
			add_query_arg(
				array(
					'login-error' => 'soli-link-refused',
					'message'     => rawurlencode( __( 'Your login could not be linked to an existing account. Contact the site administrator.', 'soli-oidc-client' ) ),
				),
				wp_login_url()
			)
		);
		exit;
	}
}
