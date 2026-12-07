<?php
/**
 * Settings screen. The API key is written to the option and never rendered back.
 *
 * @package AIAura
 */

namespace AIAura;

use WP_Error;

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
		// Switching off autoload can expose the old individual cache after the first save.
		wp_cache_delete( AIAURA_OPTION, 'options' );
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
					'api_base_url'       => Api_Client::default_api_base(),
					'api_key'            => '',
					'key_label'          => '',
					'product_skill_slug' => Product::DEFAULT_SKILL_SLUG,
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

		if ( class_exists( 'WooCommerce' ) ) {
			add_settings_section(
				'aiaura_woocommerce',
				__( 'Sản phẩm WooCommerce', 'aiaura' ),
				array( $this, 'render_woo_section' ),
				'aiaura'
			);

			add_settings_field(
				'product_skill_slug',
				__( 'Skill mô tả sản phẩm', 'aiaura' ),
				array( $this, 'render_product_skill_field' ),
				'aiaura',
				'aiaura_woocommerce'
			);
		}
	}

	/**
	 * @param mixed $input Raw form payload.
	 * @return array{api_base_url: string, api_key: string, key_label: string}
	 */
	public function sanitize( $input ) {
		$current    = self::saved_connection();
		$connection = self::resolve_connection( is_array( $input ) ? $input : array(), $current );
		if ( is_wp_error( $connection ) ) {
			add_settings_error( 'aiaura', $connection->get_error_code(), $connection->get_error_message() );
			return $current;
		}

		$slug = self::sanitize_product_skill_slug(
			is_array( $input ) && isset( $input['product_skill_slug'] ) ? (string) $input['product_skill_slug'] : '',
			(string) ( $current['product_skill_slug'] ?? Product::DEFAULT_SKILL_SLUG )
		);
		$connection['product_skill_slug'] = $slug;

		return $connection;
	}

	/**
	 * @param string $raw     Submitted slug.
	 * @param string $current Saved slug when blank.
	 */
	public static function sanitize_product_skill_slug( $raw, $current ) {
		$raw = strtolower( trim( (string) $raw ) );
		$raw = preg_replace( '/[^a-z0-9_-]+/', '-', $raw );
		$raw = trim( (string) $raw, '-' );
		if ( is_string( $raw ) && preg_match( '/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $raw ) && strlen( $raw ) <= 64 ) {
			return $raw;
		}

		return '' !== $current ? $current : Product::DEFAULT_SKILL_SLUG;
	}

	/**
	 * Applies the same URL and key rules when saving settings and testing a connection.
	 *
	 * @param array<string,mixed>  $input   Submitted settings.
	 * @param array<string,string> $current Saved settings.
	 * @return array<string,string>|WP_Error
	 */
	public static function resolve_connection( array $input, array $current ) {
		$base = $current['api_base_url'];
		if ( array_key_exists( 'api_base_url', $input ) ) {
			$typed_url = is_string( $input['api_base_url'] ) ? trim( $input['api_base_url'] ) : null;
			$base      = null === $typed_url ? '' : esc_url_raw( $typed_url );
			if ( '' === $typed_url ) {
				$base = Api_Client::default_api_base();
			}
		}

		$url = Api_Client::origin( $base );
		if ( null === $url ) {
			return new WP_Error(
				'aiaura_url',
				__( 'URL phải là địa chỉ gốc dạng https, không kèm đường dẫn. Máy local được dùng http://localhost hoặc http://127.0.0.1.', 'aiaura' ),
				array( 'status' => 400 )
			);
		}

		$key = Api_Client::normalise_api_key( $input['api_key'] ?? '' );
		if ( null === $key ) {
			return new WP_Error(
				'aiaura_key',
				__( 'API key không hợp lệ. Key phải bắt đầu bằng aura_ và dài 45 ký tự.', 'aiaura' ),
				array( 'status' => 400 )
			);
		}
		if ( '' === $key && empty( $input['clear_api_key'] ) ) {
			$key = $current['api_key'];
			if ( '' !== $key && $url !== Api_Client::origin( $current['api_base_url'] ) ) {
				return new WP_Error(
					'aiaura_key_required_for_new_server',
					__( 'Khi đổi URL, hãy nhập API key của máy chủ mới hoặc chọn xoá key đã lưu.', 'aiaura' ),
					array( 'status' => 400 )
				);
			}
		}

		return array(
			'api_base_url'       => $url,
			'api_key'            => $key,
			'key_label'          => Api_Client::key_label( $key ),
			'product_skill_slug' => Product::DEFAULT_SKILL_SLUG,
		);
	}

	/**
	 * WooCommerce settings blurb.
	 */
	public function render_woo_section() {
		echo '<p>' . esc_html__( 'Nút Content AI chỉ hiện trên trang sửa sản phẩm đã lưu (WooCommerce).', 'aiaura' ) . '</p>';
	}

	/**
	 * Skill slug for the product Content AI button.
	 */
	public function render_product_skill_field() {
		printf(
			'<input type="text" class="regular-text code" name="%1$s[product_skill_slug]" value="%2$s" autocomplete="off" spellcheck="false" />',
			esc_attr( AIAURA_OPTION ),
			esc_attr( self::product_skill_slug() )
		);
		echo '<p class="description">' . esc_html__( 'Mã skill trên AI Aura (ví dụ mo-ta-san-pham-seo).', 'aiaura' ) . '</p>';
	}

	/**
	 * Section description.
	 */
	public function render_section() {
		echo '<p>' . esc_html__( 'API key lưu trong database WordPress, chỉ quản trị sửa được, và không gửi xuống trình duyệt của nhân viên.', 'aiaura' ) . '</p>';
	}

	/**
	 * URL field.
	 */
	public function render_url_field() {
		$settings = self::saved_connection();
		$url      = $settings['api_base_url'];

		printf(
			'<input type="url" class="regular-text" id="aiaura-api-base-url" name="%1$s[api_base_url]" value="%2$s" placeholder="%3$s" />',
			esc_attr( AIAURA_OPTION ),
			esc_attr( $url ),
			esc_attr( Api_Client::default_api_base() )
		);
		echo '<p class="description">' . esc_html__( 'Địa chỉ gốc của AI Aura. Để trống để dùng máy chủ mặc định. Khi đổi máy chủ, hãy nhập key mới hoặc xoá key đã lưu.', 'aiaura' ) . '</p>';
	}

	/**
	 * Password field. The saved key is never placed in the value attribute.
	 */
	public function render_key_field() {
		$settings  = self::saved_connection();
		$stored    = isset( $settings['api_key'] ) && '' !== (string) $settings['api_key'];
		$key_label = isset( $settings['key_label'] ) ? (string) $settings['key_label'] : '';

		printf(
			'<input type="password" class="regular-text" id="aiaura-api-key" name="%1$s[api_key]" value="" autocomplete="off" spellcheck="false" placeholder="aura_…" />',
			esc_attr( AIAURA_OPTION )
		);

		if ( $stored ) {
			if ( '' !== $key_label ) {
				printf(
					'<p class="description">%s</p>',
					esc_html(
						sprintf(
							/* translators: %s: first characters of the API key, e.g. aura_abc123… */
							__( 'Đang dùng key %s Để trống ô trên nếu giữ nguyên.', 'aiaura' ),
							$key_label
						)
					)
				);
			} else {
				echo '<p class="description">' . esc_html__( 'Đã lưu API key. Để trống nếu giữ nguyên.', 'aiaura' ) . '</p>';
			}
			printf(
				'<label><input type="checkbox" id="aiaura-clear-api-key" name="%1$s[clear_api_key]" value="1" /> %2$s</label>',
				esc_attr( AIAURA_OPTION ),
				esc_html__( 'Xoá API key đã lưu', 'aiaura' )
			);
		} else {
			echo '<p class="description">' . esc_html__( 'Chưa lưu API key. Tạo key trên aiaura.click rồi dán vào đây.', 'aiaura' ) . '</p>';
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
			add_settings_error( 'aiaura', 'aiaura_saved', __( 'Đã lưu cài đặt.', 'aiaura' ), 'updated' );
		}

		$configured = Api_Client::from_settings()->is_configured();
		$portal     = self::saved_connection()['api_base_url'];
		$keys_url   = $portal . '/api-keys';
		$register   = $portal . '/register';
		$login      = $portal . '/login';

		echo '<div class="wrap aiaura-settings">';
		echo '<h1>' . esc_html__( 'AI Aura', 'aiaura' ) . '</h1>';
		echo '<p class="aiaura-lead">' . esc_html__( 'Kết nối site WordPress với tài khoản AI Aura. Prompt và skill không nằm trong plugin.', 'aiaura' ) . '</p>';

		$this->render_status( $configured );
		( new Updates() )->render_panel();

		echo '<div class="aiaura-setup card">';
		echo '<h2 class="aiaura-setup__title">' . esc_html__( 'Lấy API key', 'aiaura' ) . '</h2>';
		echo '<ol class="aiaura-setup__steps">';
		echo '<li>';
		printf(
			/* translators: 1: register URL, 2: login URL */
			wp_kses(
				__( 'Đăng ký tại <a href="%1$s" target="_blank" rel="noopener noreferrer">aiaura.click</a> hoặc <a href="%2$s" target="_blank" rel="noopener noreferrer">đăng nhập</a> nếu đã có tài khoản.', 'aiaura' ),
				array( 'a' => array( 'href' => array(), 'target' => array(), 'rel' => array() ) )
			),
			esc_url( $register ),
			esc_url( $login )
		);
		echo '</li>';
		echo '<li>';
		printf(
			wp_kses(
				__( 'Vào trang <a href="%1$s" target="_blank" rel="noopener noreferrer">API key</a>, đặt tên (ví dụ “Shop WooCommerce”) và bấm tạo. Copy key ngay — chỉ hiện một lần.', 'aiaura' ),
				array( 'a' => array( 'href' => array(), 'target' => array(), 'rel' => array() ) )
			),
			esc_url( $keys_url )
		);
		echo '</li>';
		echo '<li>' . esc_html__( 'Dán key vào ô bên dưới, bấm Lưu, rồi Kiểm tra kết nối.', 'aiaura' ) . '</li>';
		echo '</ol>';
		printf(
			'<p><a class="button button-secondary" href="%1$s" target="_blank" rel="noopener noreferrer">%2$s</a></p>',
			esc_url( $keys_url ),
			esc_html__( 'Mở trang API key trên AI Aura', 'aiaura' )
		);
		echo '</div>';

		if ( ! class_exists( 'WooCommerce' ) ) {
			echo '<p class="description">' . esc_html__( 'Cài WooCommerce để thấy ô AI Aura trên trang sửa sản phẩm.', 'aiaura' ) . '</p>';
		}

		settings_errors( 'aiaura' );

		echo '<form action="options.php" method="post" class="aiaura-form">';
		settings_fields( 'aiaura' );
		do_settings_sections( 'aiaura' );
		submit_button( __( 'Lưu', 'aiaura' ) );
		echo '<p class="aiaura-test-row">';
		echo '<button type="button" class="button" id="aiaura-test-connection">' . esc_html__( 'Kiểm tra kết nối', 'aiaura' ) . '</button> ';
		echo '<span id="aiaura-connection-result" class="aiaura-result" role="status" aria-live="polite"></span>';
		echo '</p>';
		echo '<p class="description">' . esc_html__( 'Kiểm tra dùng key trong ô (nếu vừa dán) hoặc key đã lưu sau khi bấm Lưu.', 'aiaura' ) . '</p>';
		echo '</form>';
		echo '</div>';
	}

	/**
	 * Connection summary at the top of the page.
	 *
	 * @param bool $configured Whether URL and key are set.
	 */
	private function render_status( $configured ) {
		echo '<div class="aiaura-status card">';
		echo '<h2 class="aiaura-status__title">' . esc_html__( 'Trạng thái', 'aiaura' ) . '</h2>';

		if ( $configured ) {
			echo '<p class="aiaura-status__line aiaura-status__line--ok"><span class="aiaura-dot aiaura-dot--ok"></span> ';
			echo esc_html__( 'Đã lưu URL và API key. Hãy bấm Kiểm tra kết nối để chắc key còn hoạt động.', 'aiaura' );
			echo '</p>';
		} else {
			echo '<p class="aiaura-status__line aiaura-status__line--warn"><span class="aiaura-dot aiaura-dot--warn"></span> ';
			echo esc_html__( 'Chưa kết nối. Cần API key từ aiaura.click trước khi chạy skill.', 'aiaura' );
			echo '</p>';
		}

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
	 * @return array{api_base_url: string, api_key: string, key_label: string}
	 */
	public static function saved_connection() {
		$settings = get_option( AIAURA_OPTION, array() );
		if ( ! is_array( $settings ) ) {
			$settings = array();
		}

		return array(
			'api_base_url'       => Api_Client::resolve_api_base( (string) ( $settings['api_base_url'] ?? '' ) ),
			'api_key'            => (string) ( $settings['api_key'] ?? '' ),
			'key_label'          => (string) ( $settings['key_label'] ?? '' ),
			'product_skill_slug' => self::sanitize_product_skill_slug(
				(string) ( $settings['product_skill_slug'] ?? '' ),
				Product::DEFAULT_SKILL_SLUG
			),
		);
	}

	/**
	 * Skill slug for the WooCommerce Content AI flow.
	 */
	public static function product_skill_slug() {
		$settings = self::saved_connection();

		return (string) $settings['product_skill_slug'];
	}
}
