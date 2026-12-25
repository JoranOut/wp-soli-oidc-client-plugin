<?php

namespace Soli\OidcClient;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Local Login Guard
 *
 * Only administrators and webshop customers may log in with a password or reset
 * one; members log in through the identity provider. Otherwise a member whose
 * access was withdrawn there could keep the last synced role indefinitely.
 */
class Local_Login_Guard {

	/**
	 * Error codes WordPress returns for a failed password login.
	 */
	private const CREDENTIAL_ERROR_CODES = array( 'invalid_username', 'invalid_email', 'incorrect_password' );

	/**
	 * Initialize the guard hooks
	 */
	public function init(): void {
		add_filter( 'authenticate', array( $this, 'restrict_password_login' ), 100, 3 );
		add_filter( 'allow_password_reset', array( $this, 'restrict_password_reset' ), 10, 2 );
		add_action( 'lostpassword_post', array( $this, 'hide_lost_password_outcome' ), 10, 2 );
		add_action( 'validate_password_reset', array( $this, 'refuse_outstanding_reset_link' ), 10, 2 );
		add_filter( 'wp_is_application_passwords_available_for_user', array( $this, 'restrict_application_passwords' ), 10, 2 );
	}

	/**
	 * Whether a user may authenticate with a local password.
	 *
	 * @param \WP_User $user The user.
	 * @return bool
	 */
	public static function may_use_local_login( \WP_User $user ): bool {
		$allowed = in_array( 'administrator', (array) $user->roles, true )
			|| is_super_admin( $user->ID )
			|| self::is_shop_customer( $user );

		/**
		 * Filter whether a user may log in with a password, reset it or use application passwords.
		 *
		 * Customers never get application passwords, whatever this returns.
		 *
		 * @param bool     $allowed Whether local login is allowed. Default: administrators and webshop customers.
		 * @param \WP_User $user    The user.
		 */
		return (bool) apply_filters( 'soli_oidc_client_allow_local_login', $allowed, $user );
	}

	/**
	 * Whether this is a WooCommerce customer without a provider account.
	 *
	 * An account with any other role, or one linked to the provider, belongs to a
	 * member and stays SSO-only.
	 *
	 * @param \WP_User $user The user.
	 * @return bool
	 */
	private static function is_shop_customer( \WP_User $user ): bool {
		return array( 'customer' ) === array_values( (array) $user->roles )
			&& ! get_user_option( Account_Linking::SUBJECT_OPTION, $user->ID );
	}

	/**
	 * Refuse password logins for members.
	 *
	 * A refused correct password and an unknown user or wrong password get the
	 * same error, so the form reveals neither that an account exists nor that a
	 * guessed password was right. Cookie checks pass an empty password and are
	 * left alone.
	 *
	 * @param \WP_User|\WP_Error|null $user     Result so far.
	 * @param string                  $username Submitted username.
	 * @param string                  $password Submitted password.
	 * @return \WP_User|\WP_Error|null
	 */
	public function restrict_password_login( $user, $username, $password ) {
		if ( '' === (string) $password ) {
			return $user;
		}

		if ( $user instanceof \WP_User ) {
			return self::may_use_local_login( $user ) ? $user : $this->credentials_error();
		}

		if ( is_wp_error( $user ) && array_intersect( $user->get_error_codes(), self::CREDENTIAL_ERROR_CODES ) ) {
			return $this->credentials_error();
		}

		return $user;
	}

	/**
	 * Refuse password reset keys for members.
	 *
	 * @param bool|\WP_Error $allow   Whether the reset is allowed.
	 * @param int            $user_id The user ID.
	 * @return bool|\WP_Error
	 */
	public function restrict_password_reset( $allow, $user_id ) {
		$user = get_user_by( 'id', $user_id );

		if ( ! $user || ! self::may_use_local_login( $user ) ) {
			return false;
		}

		return $allow;
	}

	/**
	 * Show the "check your email" page for every refused or unknown account.
	 *
	 * Only on the public lost-password form; an administrator resetting a member
	 * from the Users screen still sees the real error.
	 *
	 * @param \WP_Error      $errors    Errors collected so far.
	 * @param \WP_User|false $user_data The account the form matched, if any.
	 */
	public function hide_lost_password_outcome( $errors, $user_data ): void {
		if ( 'wp-login.php' !== ( $GLOBALS['pagenow'] ?? '' ) ) {
			return;
		}

		if ( is_wp_error( $errors ) && $errors->get_error_message( 'empty_username' ) ) {
			return;
		}

		if ( $user_data instanceof \WP_User && self::may_use_local_login( $user_data ) ) {
			return;
		}

		// Same target as wp-login.php's own success redirect.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$redirect_to = ! empty( $_REQUEST['redirect_to'] ) ? wp_unslash( $_REQUEST['redirect_to'] ) : 'wp-login.php?checkemail=confirm';
		wp_safe_redirect( $redirect_to );
		exit;
	}

	/**
	 * Refuse reset links issued before the guard was active.
	 *
	 * @param \WP_Error         $errors Errors for the reset form.
	 * @param \WP_User|\WP_Error $user   The user the key belongs to.
	 */
	public function refuse_outstanding_reset_link( $errors, $user ): void {
		if ( $user instanceof \WP_User && ! self::may_use_local_login( $user ) ) {
			$errors->add( 'soli_oidc_reset_refused', __( 'This account signs in through the Soli login. Its password cannot be reset here.', 'soli-oidc-client' ) );
		}
	}

	/**
	 * Disable application passwords for non-administrators.
	 *
	 * @param bool     $available Whether application passwords are available.
	 * @param \WP_User $user      The user.
	 * @return bool
	 */
	public function restrict_application_passwords( $available, $user ) {
		if ( ! $user instanceof \WP_User || self::is_shop_customer( $user ) || ! self::may_use_local_login( $user ) ) {
			return false;
		}

		return $available;
	}

	/**
	 * The one error every failed or refused password login gets.
	 *
	 * @return \WP_Error
	 */
	private function credentials_error(): \WP_Error {
		return new \WP_Error(
			'soli_oidc_invalid_credentials',
			__( '<strong>Error:</strong> Unknown username or incorrect password. Members sign in through the Soli login.', 'soli-oidc-client' )
		);
	}
}
