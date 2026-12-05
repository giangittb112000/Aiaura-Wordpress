<?php
/**
 * WordPress plugin update hooks for Release (service 10).
 *
 * The release service does not exist yet, so these callbacks leave the
 * update transient alone. When it does, `aiaura_release_url` supplies the
 * origin and this class fills the transient from that manifest.
 *
 * Ship the plugin in a directory named aiaura so the basename stays
 * aiaura/aiaura.php across updates.
 *
 * @package AIAura
 */

namespace AIAura;

defined( 'ABSPATH' ) || exit;

/**
 * Update check placeholder.
 */
class Updates {

	/**
	 * Filter that will return the Release origin.
	 */
	const URL_FILTER = 'aiaura_release_url';

	/**
	 * Hooks the standard update filters.
	 */
	public function boot() {
		add_filter( 'pre_set_site_transient_update_plugins', array( $this, 'check' ) );
		add_filter( 'plugins_api', array( $this, 'plugin_info' ), 10, 3 );
	}

	/**
	 * Release origin, or an empty string when the service is not configured.
	 */
	public function release_url() {
		$url = apply_filters( self::URL_FILTER, '' );
		if ( ! is_string( $url ) || ! Api_Client::is_allowed_base_url( $url ) ) {
			return '';
		}

		return untrailingslashit( $url );
	}

	/**
	 * Reserved for the version manifest. Returns the transient unchanged.
	 *
	 * @param mixed $transient Update transient.
	 * @return mixed
	 */
	public function check( $transient ) {
		if ( ! is_object( $transient ) || '' === $this->release_url() ) {
			return $transient;
		}

		return $transient;
	}

	/**
	 * Reserved for the plugin information dialog.
	 *
	 * @param mixed  $result Existing answer.
	 * @param string $action Requested action.
	 * @param mixed  $args   Request args.
	 * @return mixed
	 */
	public function plugin_info( $result, $action, $args ) {
		$slug = dirname( plugin_basename( AIAURA_FILE ) );
		if ( 'plugin_information' !== $action || ! is_object( $args ) || ! isset( $args->slug ) || (string) $args->slug !== $slug ) {
			return $result;
		}

		if ( '' === $this->release_url() ) {
			return $result;
		}

		return $result;
	}
}
