<?php
/**
 * Tells WordPress about new versions published on GitHub.
 *
 * WordPress reads the plugin header `Update URI`, takes the host `github.com`,
 * and calls `update_plugins_github.com`. It does not request the API itself.
 * This class supplies release metadata; WordPress compares versions and installs
 * the zip according to the administrator's preference.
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
	const AUTO_INITIALIZED = 'aiaura_auto_updates_initialized';

	/**
	 * Hooks the update check and the details dialog.
	 */
	public function boot() {
		add_filter( 'update_plugins_github.com', array( $this, 'offer' ), 10, 4 );
		add_filter( 'plugins_api', array( $this, 'plugin_info' ), 10, 3 );
		add_action( 'admin_init', array( $this, 'initialize_auto_updates' ) );
		add_action( 'load-update-core.php', array( $this, 'refresh_release_cache' ), 1 );
		add_action( 'admin_post_aiaura_check_updates', array( $this, 'handle_check' ) );
		add_action( 'admin_post_aiaura_auto_updates', array( $this, 'handle_auto_updates' ) );
	}

	/** Enable once for existing installations as well; later administrator choices are preserved. */
	public function initialize_auto_updates() {
		if ( ! current_user_can( 'update_plugins' ) || get_site_option( self::AUTO_INITIALIZED, false ) ) {
			return;
		}
		$this->set_auto_updates( true );
	}

	private function set_auto_updates( $enabled ) {
		$file = plugin_basename( AIAURA_FILE );
		$plugins = array_values( array_diff( (array) get_site_option( 'auto_update_plugins', array() ), array( $file ) ) );
		if ( $enabled ) {
			$plugins[] = $file;
		}
		update_site_option( 'auto_update_plugins', $plugins );
		update_site_option( self::AUTO_INITIALIZED, true );
	}

	public function refresh_release_cache() {
		if ( current_user_can( 'update_plugins' ) ) {
			delete_transient( self::CACHE_KEY );
			delete_site_transient( 'update_plugins' );
		}
	}

	/** Refresh this plugin independently of WordPress.org or other plugins. */
	public function check_for_updates() {
		if ( ! current_user_can( 'update_plugins' ) ) {
			return new \WP_Error( 'aiaura_update_forbidden', __( 'Bạn không có quyền cập nhật plugin.', 'aiaura' ) );
		}
		delete_transient( self::CACHE_KEY );
		$release = $this->latest_release();
		if ( null === $release ) {
			return new \WP_Error( 'aiaura_update_unavailable', __( 'Không kiểm tra được phiên bản trên GitHub. Hãy thử lại sau.', 'aiaura' ) );
		}
		$file = plugin_basename( AIAURA_FILE );
		$updates = get_site_transient( 'update_plugins' );
		if ( ! is_object( $updates ) ) {
			$updates = new \stdClass();
		}
		$offer = (object) array_merge( $this->offer( false, array(), $file ), array( 'plugin' => $file, 'id' => self::REPOSITORY ) );
		$updates->checked[ $file ] = AIAURA_VERSION;
		if ( version_compare( AIAURA_VERSION, $release['version'], '<' ) ) {
			$updates->response[ $file ] = $offer;
			unset( $updates->no_update[ $file ] );
		} else {
			$updates->no_update[ $file ] = $offer;
			unset( $updates->response[ $file ] );
		}
		set_site_transient( 'update_plugins', $updates );
		return $release;
	}

	public function handle_check() {
		if ( ! current_user_can( 'update_plugins' ) ) {
			wp_die( esc_html__( 'Bạn không có quyền cập nhật plugin.', 'aiaura' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'aiaura_check_updates' );
		$result = $this->check_for_updates();
		set_transient( 'aiaura_update_notice_' . get_current_user_id(), is_wp_error( $result ) ? 'failed' : 'checked', 5 * MINUTE_IN_SECONDS );
		wp_safe_redirect( admin_url( 'admin.php?page=aiaura' ) );
		exit;
	}

	public function handle_auto_updates() {
		if ( ! current_user_can( 'update_plugins' ) ) {
			wp_die( esc_html__( 'Bạn không có quyền cập nhật plugin.', 'aiaura' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'aiaura_auto_updates' );
		$this->set_auto_updates( isset( $_POST['enabled'] ) && '1' === $_POST['enabled'] );
		wp_safe_redirect( admin_url( 'admin.php?page=aiaura' ) );
		exit;
	}

	/** No network request on page view; checking and installation are separate actions. */
	public function render_panel() {
		if ( ! current_user_can( 'update_plugins' ) ) {
			return;
		}
		$file = plugin_basename( AIAURA_FILE );
		$enabled = in_array( $file, (array) get_site_option( 'auto_update_plugins', array() ), true );
		$release = get_transient( self::CACHE_KEY );
		$notice = get_transient( 'aiaura_update_notice_' . get_current_user_id() );
		delete_transient( 'aiaura_update_notice_' . get_current_user_id() );
		echo '<div class="aiaura-updates card"><h2>' . esc_html__( 'Cập nhật plugin', 'aiaura' ) . '</h2>';
		printf( '<p>%1$s <strong>%2$s</strong></p>', esc_html__( 'Phiên bản đang dùng:', 'aiaura' ), esc_html( AIAURA_VERSION ) );
		if ( 'failed' === $notice ) {
			echo '<p class="aiaura-result is-error" role="status">' . esc_html__( 'Không kiểm tra được phiên bản trên GitHub. Hãy thử lại sau.', 'aiaura' ) . '</p>';
		} elseif ( is_array( $release ) && isset( $release['version'] ) ) {
			if ( version_compare( AIAURA_VERSION, $release['version'], '<' ) ) {
				printf( '<p role="status">%1$s <strong>%2$s</strong></p>', esc_html__( 'Có phiên bản mới:', 'aiaura' ), esc_html( $release['version'] ) );
				$url = wp_nonce_url( self_admin_url( 'update.php?action=upgrade-plugin&plugin=' . rawurlencode( $file ) ), 'upgrade-plugin_' . $file );
				printf( '<p><a class="button button-primary" href="%1$s">%2$s</a></p>', esc_url( $url ), esc_html__( 'Cập nhật ngay', 'aiaura' ) );
			} else {
				echo '<p role="status">' . esc_html__( 'Bạn đang dùng phiên bản mới nhất.', 'aiaura' ) . '</p>';
			}
		} else {
			echo '<p>' . esc_html__( 'Bấm Kiểm tra cập nhật để xem phiên bản mới trên GitHub.', 'aiaura' ) . '</p>';
		}
		echo '<form action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" method="post">';
		echo '<input type="hidden" name="action" value="aiaura_check_updates" />';
		wp_nonce_field( 'aiaura_check_updates' );
		submit_button( __( 'Kiểm tra cập nhật', 'aiaura' ), 'secondary', 'submit', false );
		echo '</form>';
		printf( '<p>%1$s <strong>%2$s</strong></p>', esc_html__( 'Tự động cập nhật:', 'aiaura' ), $enabled ? esc_html__( 'Đang bật', 'aiaura' ) : esc_html__( 'Đang tắt', 'aiaura' ) );
		echo '<p class="description">' . esc_html__( 'WordPress tự cập nhật theo lịch kiểm tra của website khi hosting cho phép. Bạn có thể kiểm tra và cập nhật thủ công bằng các nút ở trên.', 'aiaura' ) . '</p>';
		echo '<form action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" method="post">';
		echo '<input type="hidden" name="action" value="aiaura_auto_updates" />';
		echo '<input type="hidden" name="enabled" value="' . ( $enabled ? '0' : '1' ) . '" />';
		wp_nonce_field( 'aiaura_auto_updates' );
		submit_button( $enabled ? __( 'Tắt tự động cập nhật', 'aiaura' ) : __( 'Bật tự động cập nhật', 'aiaura' ), 'secondary', 'submit', false );
		echo '</form></div>';
	}

	/**
	 * Supplies metadata even when the installed version is current.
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

		// Core needs current-version metadata to display its native auto-update control.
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
		if ( ! is_array( $data ) || ! empty( $data['draft'] ) || ! empty( $data['prerelease'] ) ) {
			return null;
		}

		$version = $this->version_from_tag( isset( $data['tag_name'] ) ? (string) $data['tag_name'] : '' );
		$package = $this->package_url( isset( $data['assets'] ) && is_array( $data['assets'] ) ? $data['assets'] : array(), $version );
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
	private function package_url( array $assets, $version ) {
		$expected = self::REPOSITORY . '/releases/download/v' . $version . '/aiaura.zip';

		foreach ( $assets as $asset ) {
			if ( ! is_array( $asset ) || ! isset( $asset['name'], $asset['browser_download_url'] ) ) {
				continue;
			}
			if ( 'aiaura.zip' !== (string) $asset['name'] ) {
				continue;
			}

			$url = esc_url_raw( (string) $asset['browser_download_url'] );
			if ( $url === $expected ) {
				return $url;
			}
		}

		return '';
	}
}
