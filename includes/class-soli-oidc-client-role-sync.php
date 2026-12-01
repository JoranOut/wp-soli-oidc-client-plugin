<?php

namespace Soli\OidcClient;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Role Sync
 *
 * Sets the WordPress role from the first value in the `roles` claim that is on the
 * grantable allow-list. A missing, malformed or unrecognised claim removes every
 * role. Local administrators are left alone unless administrator sync is enabled.
 */
class Role_Sync {

	/**
	 * Constant that lets the claims grant and remove the administrator role.
	 */
	const SYNC_ADMINISTRATOR_CONSTANT = 'SOLI_OIDC_CLIENT_SYNC_ADMINISTRATOR';

	/**
	 * Roles a claim may grant by default.
	 */
	const DEFAULT_GRANTABLE_ROLES = array( 'subscriber', 'contributor', 'author', 'editor' );

	/**
	 * Initialize the role sync hook
	 */
	public function init(): void {
		add_action( 'openid-connect-generic-update-user-using-current-claim', array( $this, 'sync_roles_from_claim' ), 10, 2 );
	}

	/**
	 * Roles a claim may grant.
	 *
	 * @return string[]
	 */
	public static function get_grantable_roles(): array {
		$roles = self::DEFAULT_GRANTABLE_ROLES;

		if ( defined( self::SYNC_ADMINISTRATOR_CONSTANT ) && true === constant( self::SYNC_ADMINISTRATOR_CONSTANT ) ) {
			$roles[] = 'administrator';
		}

		/**
		 * Filter the roles the `roles` claim may grant.
		 *
		 * Adding 'administrator' enables administrator sync, the same as the
		 * SOLI_OIDC_CLIENT_SYNC_ADMINISTRATOR constant.
		 *
		 * @param string[] $roles Grantable role slugs, compared exactly.
		 */
		$roles = apply_filters( 'soli_oidc_client_grantable_roles', $roles );

		return array_values( array_filter( (array) $roles, 'is_string' ) );
	}

	/**
	 * Whether the claims may grant and remove the administrator role.
	 *
	 * @return bool
	 */
	public static function is_administrator_sync_enabled(): bool {
		return in_array( 'administrator', self::get_grantable_roles(), true );
	}

	/**
	 * Whether claim sync must leave this user alone.
	 *
	 * Without administrator sync an existing local administrator would otherwise
	 * be stripped to no role on the next login, because 'administrator' is not
	 * grantable.
	 *
	 * @param \WP_User $user The user.
	 * @return bool
	 */
	public static function is_protected_administrator( \WP_User $user ): bool {
		return in_array( 'administrator', (array) $user->roles, true ) && ! self::is_administrator_sync_enabled();
	}

	/**
	 * Sync WordPress role from OIDC roles claim
	 *
	 * @param \WP_User $user       The WordPress user object.
	 * @param array    $user_claim The user claims from the OIDC provider.
	 */
	public function sync_roles_from_claim( \WP_User $user, array $user_claim ): void {
		if ( self::is_protected_administrator( $user ) ) {
			return;
		}

		$claimed_roles = isset( $user_claim['roles'] ) && is_array( $user_claim['roles'] ) ? $user_claim['roles'] : array();
		$grantable     = array_intersect( self::get_grantable_roles(), array_keys( wp_roles()->roles ) );
		$new_role      = '';

		foreach ( $claimed_roles as $role ) {
			if ( is_string( $role ) && in_array( $role, $grantable, true ) ) {
				$new_role = $role;
				break;
			}
		}

		$current = array_values( (array) $user->roles );

		if ( ( '' === $new_role && array() === $current ) || array( $new_role ) === $current ) {
			return;
		}

		$user->set_role( $new_role );
	}
}
