<?php
/**
 * Settings screen. The API key is written to the option and never rendered back.
 *
 * @package AIAura
 */

namespace AIAura;

defined( 'ABSPATH' ) || exit;

/**
 * Admin page for the Public API origin and key.
 */
class Settings {

	/**
	 * Registers admin hooks.
	 */
	public function boot() {
		add_action( 'admin_menu', array( $this, 'menu' ) );
		add_action( 'admin_init', array( $this, 'register' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'assets' ) );
		add_action( 'add_option_' . AIAURA_OPTION, array( $this, 'disable_autoload' ) );
		add_action( 'update_option_' . AIAURA_OPTION, array( $this, 'disable_autoload' ) );
	}

	/**
	 * Keeps the key out of the alloptions autoload row.
	 */
	public function disable_autoload() {
		if ( function_exists( 'wp_set_option_autoload' ) ) {
			wp_set_option_autoload( AIAURA_OPTION, false );
		}
	}

	/**
	 * Adds the top-level AI Aura menu.
	 */
	public function menu() {
		add_menu_page(
			__( 'AI Aura', 'aiaura' ),
			__( 'AI Aura', 'aiaura' ),
			'manage_options',
			'aiaura',
			array( $this, 'render_page' ),
			'dashicons-admin-generic',
			58
		);
	}

	/**
	 * Registers the option and fields.
	 */
	public function register() {
		register_setting(
			'aiaura',
			AIAURA_OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( $this, 'sanitize' ),
				'default'           => array(
					'api_base_url' => '',
					'api_key'      => '',
				),
				'show_in_rest'      => false,
			)
		);

		add_settings_section(
			'aiaura_connection',
			__( 'Kết nối', 'aiaura' ),
			array( $this, 'render_section' ),
			'aiaura'
		);

		add_settings_field(
			'api_base_url',
			__( 'URL máy chủ', 'aiaura' ),
			array( $this, 'render_url_field' ),
			'aiaura',
			'aiaura_connection'
		);

		add_settings_field(
			'api_key',
			__( 'API key', 'aiaura' ),
			array( $this, 'render_key_field' ),
			'aiaura',
			'aiaura_connection'
		);
	}

	/**
	 * @param mixed $input Raw form payload.
	 * @return array{api_base_url: string, api_key: string}
	 */
	public function sanitize( $input ) {
		$current = get_option( AIAURA_OPTION, array() );
		if ( ! is_array( $current ) ) {
			$current = array();
		}
		if ( ! is_array( $input ) ) {
			$input = array();
		}

		$url = isset( $input['api_base_url'] ) ? esc_url_raw( trim( (string) $input['api_base_url'] ) ) : '';
		$url = untrailingslashit( $url );

		if ( '' !== $url && ! Api_Client::is_allowed_base_url( $url ) ) {
			add_settings_error(
				'aiaura',
				'aiaura_url',
				__( 'URL phải là địa chỉ gốc dạng https, không kèm đường dẫn. Máy local được dùng http://localhost hoặc http://127.0.0.1.', 'aiaura' )
			);
			$url = isset( $current['api_base_url'] ) ? (string) $current['api_base_url'] : '';
		}

		$key   = isset( $current['api_key'] ) ? (string) $current['api_key'] : '';
		$typed = isset( $input['api_key'] ) ? $this->clean_key( (string) $input['api_key'] ) : '';

		if ( null === $typed ) {
			add_settings_error(
				'aiaura',
				'aiaura_key',
				__( 'API key không hợp lệ. Key cũ vẫn được giữ.', 'aiaura' )
			);
		} elseif ( '' !== $typed ) {
			$key = $typed;
		} elseif ( ! empty( $input['clear_api_key'] ) ) {
			$key = '';
		}

		return array(
			'api_base_url' => $url,
			'api_key'      => $key,
		);
	}

	/**
	 * Strips control characters.
	 *
	 * An empty field means "leave the saved key alone", so this returns an empty string.
	 * Invalid text returns null.
	 *
	 * @param string $raw Posted key.
	 * @return string|null
	 */
	private function clean_key( $raw ) {
		$raw = trim( wp_strip_all_tags( $raw ) );
		$raw = preg_replace( '/[\x00-\x1F\x7F]/', '', $raw );
		if ( ! is_string( $raw ) || '' === $raw ) {
			return '';
		}
		if ( strlen( $raw ) > 255 || ! preg_match( '/^[A-Za-z0-9._~+\/=-]+$/', $raw ) ) {
			return null;
		}

		return $raw;
	}

	/**
	 * Section description.
	 */
	public function render_section() {
		echo '<p>' . esc_html__( 'Dán API key lấy từ trang AI Aura. Key chỉ người quản trị sửa được, và không gửi xuống trình duyệt.', 'aiaura' ) . '</p>';
	}

	/**
	 * URL field.
	 */
	public function render_url_field() {
		$settings = $this->settings();
		$url      = isset( $settings['api_base_url'] ) ? (string) $settings['api_base_url'] : '';

		printf(
			'<input type="url" class="regular-text" id="aiaura-api-base-url" name="%1$s[api_base_url]" value="%2$s" placeholder="https://" />',
			esc_attr( AIAURA_OPTION ),
			esc_attr( $url )
		);
		echo '<p class="description">' . esc_html__( 'Địa chỉ gốc của máy chủ, ví dụ https://app.example.com. Không thêm /api.', 'aiaura' ) . '</p>';
	}

	/**
	 * Password field. The saved key is never placed in the value attribute.
	 */
	public function render_key_field() {
		$settings = $this->settings();
		$stored   = isset( $settings['api_key'] ) && '' !== (string) $settings['api_key'];

		printf(
			'<input type="password" class="regular-text" id="aiaura-api-key" name="%1$s[api_key]" value="" autocomplete="off" spellcheck="false" />',
			esc_attr( AIAURA_OPTION )
		);

		if ( $stored ) {
			echo '<p class="description">' . esc_html__( 'Đã lưu API key. Để trống nếu giữ nguyên, hoặc nhập key mới để thay.', 'aiaura' ) . '</p>';
			printf(
				'<label><input type="checkbox" name="%1$s[clear_api_key]" value="1" /> %2$s</label>',
				esc_attr( AIAURA_OPTION ),
				esc_html__( 'Xoá API key đã lưu', 'aiaura' )
			);
		} else {
			echo '<p class="description">' . esc_html__( 'Chưa lưu API key.', 'aiaura' ) . '</p>';
		}
	}

	/**
	 * Renders the page.
	 */
	public function render_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Bạn không có quyền vào trang này.', 'aiaura' ) );
		}

		// Set by options.php after a save. There is no nonce on that redirect.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( isset( $_GET['settings-updated'] ) && ! $this->has_save_error() ) {
			add_settings_error( 'aiaura', 'aiaura_saved', __( 'Đã lưu.', 'aiaura' ), 'updated' );
		}

		echo '<div class="wrap">';
		echo '<h1>' . esc_html__( 'AI Aura', 'aiaura' ) . '</h1>';
		echo '<p>' . esc_html__( 'Plugin gửi dữ liệu của site lên AI Aura và nhận kết quả về. Prompt và model không nằm trong plugin.', 'aiaura' ) . '</p>';

		if ( ! class_exists( 'WooCommerce' ) ) {
			echo '<p class="description">' . esc_html__( 'Cài WooCommerce để thấy ô AI Aura trên trang sửa sản phẩm.', 'aiaura' ) . '</p>';
		}

		settings_errors( 'aiaura' );

		echo '<form action="options.php" method="post">';
		settings_fields( 'aiaura' );
		do_settings_sections( 'aiaura' );
		submit_button( __( 'Lưu', 'aiaura' ) );
		echo '<p>';
		echo '<button type="button" class="button" id="aiaura-test-connection">' . esc_html__( 'Kiểm tra kết nối đã lưu', 'aiaura' ) . '</button> ';
		echo '<span id="aiaura-connection-result" class="aiaura-result" role="status"></span>';
		echo '</p>';
		echo '</form>';
		echo '</div>';
	}

	/**
	 * Loads CSS and JS only on this screen.
	 *
	 * @param string $hook Current admin page hook.
	 */
	public function assets( $hook ) {
		if ( 'toplevel_page_aiaura' !== $hook ) {
			return;
		}

		wp_enqueue_style(
			'aiaura-admin',
			AIAURA_URL . 'assets/admin.css',
			array(),
			AIAURA_VERSION
		);

		wp_enqueue_script(
			'aiaura-admin',
			AIAURA_URL . 'assets/admin.js',
			array(),
			AIAURA_VERSION,
			true
		);

		wp_localize_script(
			'aiaura-admin',
			'aiauraAdmin',
			array(
				'restUrl' => esc_url_raw( rest_url( 'aiaura/v1/' ) ),
				'nonce'   => wp_create_nonce( 'wp_rest' ),
				'working' => __( 'Đang kiểm tra…', 'aiaura' ),
				'failed'  => __( 'Không kiểm tra được. Thử lại sau.', 'aiaura' ),
			)
		);
	}

	/**
	 * Whether sanitize() already recorded an error for this save.
	 */
	private function has_save_error() {
		foreach ( get_settings_errors( 'aiaura' ) as $error ) {
			$type = isset( $error['type'] ) ? (string) $error['type'] : 'error';
			if ( 'updated' !== $type && 'success' !== $type ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * @return array<string,mixed>
	 */
	private function settings() {
		$settings = get_option( AIAURA_OPTION, array() );
		return is_array( $settings ) ? $settings : array();
	}
}
