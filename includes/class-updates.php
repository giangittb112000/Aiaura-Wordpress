<?php
/**
 * Tells WordPress about new versions published on GitHub.
 *
 * WordPress reads the plugin header `Update URI`, takes the host `github.com`,
 * and calls `update_plugins_github.com`. It does not request the API itself.
 * This class then reads RELEASE_API and, when the tag is newer, gives
 * WordPress the zip URL.
 *
 * The installed copy must live in a directory named aiaura, because the zip
 * opens onto that directory.
 *
 * @package AIAura
 */

namespace AIAura;

defined( 'ABSPATH' ) || exit;

/**
 * GitHub release check for the Plugins screen.
 */
class Updates {

	/**
	 * Shown in the plugin header. WordPress uses only the host.
	 */
	const REPOSITORY = 'https://github.com/giangittb112000/Aiaura-Wordpress';

	/**
	 * Latest release. WordPress never calls this URL on its own.
	 */
	const RELEASE_API = 'https://api.github.com/repos/giangittb112000/Aiaura-Wordpress/releases/latest';

	const CACHE_KEY = 'aiaura_github_release';

	/**
	 * Hooks the update check and the details dialog.
	 */
	public function boot() {
		add_filter( 'update_plugins_github.com', array( $this, 'offer' ), 10, 4 );
		add_filter( 'plugins_api', array( $this, 'plugin_info' ), 10, 3 );
	}

	/**
	 * Offers an update when the GitHub tag is newer than this install.
	 *
	 * The hook runs for every plugin whose Update URI is on github.com,
	 * so other plugins are ignored.
	 *
	 * @param mixed                $update      Existing answer.
	 * @param array<string,string> $plugin_data Headers of the plugin being checked.
	 * @param string               $plugin_file Path relative to the plugins directory.
	 * @param mixed                $locales     Installed locales. Unused.
	 * @return mixed
	 */
	public function offer( $update, $plugin_data, $plugin_file, $locales = array() ) {
		unset( $locales );

		if ( plugin_basename( AIAURA_FILE ) !== $plugin_file ) {
			return $update;
		}

		$release = $this->latest_release();
		if ( null === $release ) {
			return $update;
		}

		$installed = isset( $plugin_data['Version'] ) ? (string) $plugin_data['Version'] : AIAURA_VERSION;
		if ( version_compare( $installed, $release['version'], '>=' ) ) {
			return $update;
		}

		return array(
			'slug'         => dirname( $plugin_file ),
			'version'      => $release['version'],
			'new_version'  => $release['version'],
			'url'          => self::REPOSITORY,
			'package'      => $release['package'],
			'requires'     => '6.4',
			'requires_php' => '8.1',
		);
	}

	/**
	 * Fills the "View details" dialog from the same release.
	 *
	 * @param mixed  $result Existing answer.
	 * @param string $action Requested action.
	 * @param mixed  $args   Request args.
	 * @return mixed
	 */
	public function plugin_info( $result, $action, $args ) {
		if ( 'plugin_information' !== $action ) {
			return $result;
		}

		$slug = dirname( plugin_basename( AIAURA_FILE ) );
		if ( ! is_object( $args ) || ! isset( $args->slug ) || (string) $args->slug !== $slug ) {
			return $result;
		}

		$release = $this->latest_release();
		if ( null === $release ) {
			return $result;
		}

		$notes = '' !== $release['notes']
			? $release['notes']
			: __( 'Không có ghi chú cho bản này.', 'aiaura' );

		return (object) array(
			'name'          => 'AI Aura',
			'slug'          => $slug,
			'version'       => $release['version'],
			'author'        => 'AI Aura',
			'homepage'      => self::REPOSITORY,
			'requires'      => '6.4',
			'requires_php'  => '8.1',
			'download_link' => $release['package'],
			'sections'      => array(
				'description' => esc_html__( 'Kết nối WordPress và WooCommerce với các skill AI của AI Aura.', 'aiaura' ),
				'changelog'   => nl2br( esc_html( $notes ) ),
			),
		);
	}

	/**
	 * Reads the latest release, cached for twelve hours.
	 *
	 * A missing release (no tag yet) is not cached, so the next check can see it.
	 *
	 * @return array{version: string, package: string, notes: string}|null
	 */
	private function latest_release() {
		$cached = get_transient( self::CACHE_KEY );
		if ( is_array( $cached ) && isset( $cached['version'], $cached['package'], $cached['notes'] ) ) {
			return array(
				'version' => (string) $cached['version'],
				'package' => (string) $cached['package'],
				'notes'   => (string) $cached['notes'],
			);
		}

		$response = wp_remote_get(
			self::RELEASE_API,
			array(
				'timeout' => 10,
				'headers' => array(
					'Accept'     => 'application/vnd.github+json',
					'User-Agent' => 'AI-Aura/' . AIAURA_VERSION,
				),
			)
		);

		if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			return null;
		}

		$data = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		if ( ! is_array( $data ) ) {
			return null;
		}

		$version = $this->version_from_tag( isset( $data['tag_name'] ) ? (string) $data['tag_name'] : '' );
		$package = $this->package_url( isset( $data['assets'] ) && is_array( $data['assets'] ) ? $data['assets'] : array() );
		if ( '' === $version || '' === $package ) {
			return null;
		}

		$notes = isset( $data['body'] ) ? wp_strip_all_tags( (string) $data['body'] ) : '';
		if ( function_exists( 'mb_substr' ) ) {
			$notes = mb_substr( $notes, 0, 5000 );
		} else {
			$notes = substr( $notes, 0, 5000 );
		}

		$release = array(
			'version' => $version,
			'package' => $package,
			'notes'   => $notes,
		);
		set_transient( self::CACHE_KEY, $release, 12 * HOUR_IN_SECONDS );

		return $release;
	}

	/**
	 * Turns a tag `v1.2.3` into `1.2.3`. Anything else is rejected.
	 *
	 * @param string $tag Tag name from GitHub.
	 */
	private function version_from_tag( $tag ) {
		if ( str_starts_with( $tag, 'v' ) ) {
			$tag = substr( $tag, 1 );
		}
		if ( ! preg_match( '/^\d+\.\d+\.\d+$/', $tag ) ) {
			return '';
		}

		return $tag;
	}

	/**
	 * Accepts only the zip attached to this repository's release.
	 *
	 * @param array<int,mixed> $assets Release assets.
	 */
	private function package_url( array $assets ) {
		$prefix = self::REPOSITORY . '/releases/download/';

		foreach ( $assets as $asset ) {
			if ( ! is_array( $asset ) || ! isset( $asset['name'], $asset['browser_download_url'] ) ) {
				continue;
			}
			if ( 'aiaura.zip' !== (string) $asset['name'] ) {
				continue;
			}

			$url = esc_url_raw( (string) $asset['browser_download_url'] );
			if ( str_starts_with( $url, $prefix ) && str_ends_with( $url, '/aiaura.zip' ) ) {
				return $url;
			}
		}

		return '';
	}
}
