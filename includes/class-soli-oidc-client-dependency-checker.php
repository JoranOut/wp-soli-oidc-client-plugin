<?php

namespace Soli\OidcClient;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Dependency Checker
 *
 * Checks for the required OpenID Connect Generic (daggerhart) plugin and
 * warns administrators about a missing plugin or an unverified ID token setup.
 */
class Dependency_Checker {

	/**
	 * Initialize the dependency checker
	 */
	public function init(): void {
		add_action( 'admin_notices', array( $this, 'display_notices' ) );
	}

	/**
	 * Display admin notices for missing dependencies
	 */
	public function display_notices(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		if ( ! self::is_oidc_client_active() ) {
			?>
			<div class="notice notice-error">
				<p>
					<strong><?php esc_html_e( 'Soli OIDC Client', 'soli-oidc-client' ); ?>:</strong>
					<?php esc_html_e( 'The OpenID Connect Generic plugin is required but not installed or activated.', 'soli-oidc-client' ); ?>
					<a href="https://wordpress.org/plugins/daggerhart-openid-connect-generic/" target="_blank">
						<?php esc_html_e( 'Get the plugin', 'soli-oidc-client' ); ?>
					</a>
				</p>
			</div>
			<?php
			return;
		}

		if ( '' === self::get_jwks_endpoint() ) {
			?>
			<div class="notice notice-warning soli-oidc-client-jwks-notice">
				<p>
					<strong><?php esc_html_e( 'Soli OIDC Client', 'soli-oidc-client' ); ?>:</strong>
					<?php esc_html_e( 'No JWKS endpoint is configured, so the signature of the ID token from the identity provider is not verified.', 'soli-oidc-client' ); ?>
				</p>
				<p>
					<?php
					printf(
						/* translators: 1: OIDC_ENDPOINT_JWKS_URL, 2: OIDC_ISSUER, 3: wp-config.php */
						esc_html__( 'Define %1$s and %2$s in %3$s, with the values from the provider\'s discovery document (jwks_uri and issuer).', 'soli-oidc-client' ),
						'<code>OIDC_ENDPOINT_JWKS_URL</code>',
						'<code>OIDC_ISSUER</code>',
						'<code>wp-config.php</code>'
					);
					?>
				</p>
			</div>
			<?php
		}
	}

	/**
	 * The JWKS endpoint the OIDC client will use, from its constant or its settings.
	 *
	 * @return string
	 */
	public static function get_jwks_endpoint(): string {
		if ( defined( 'OIDC_ENDPOINT_JWKS_URL' ) ) {
			return trim( (string) constant( 'OIDC_ENDPOINT_JWKS_URL' ) );
		}

		$settings = get_option( 'openid_connect_generic_settings', array() );

		return is_array( $settings ) && ! empty( $settings['endpoint_jwks'] ) ? trim( (string) $settings['endpoint_jwks'] ) : '';
	}

	/**
	 * Check if the OpenID Connect Generic (client) plugin is active
	 *
	 * @return bool
	 */
	public static function is_oidc_client_active(): bool {
		if ( ! function_exists( 'is_plugin_active' ) ) {
			include_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		$possible_plugins = array(
			'daggerhart-openid-connect-generic/openid-connect-generic.php',
			'openid-connect-generic/openid-connect-generic.php',
		);

		foreach ( $possible_plugins as $plugin ) {
			if ( is_plugin_active( $plugin ) ) {
				return true;
			}
		}

		return false;
	}
}
