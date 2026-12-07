<?php
/**
 * Boots the plugin pieces.
 *
 * @package AIAura
 */

namespace AIAura;

defined( 'ABSPATH' ) || exit;

/**
 * Wires settings, the Public API proxy, the product box, and updates.
 */
final class Plugin {

	/**
	 * Singleton.
	 *
	 * @var self|null
	 */
	private static $instance = null;

	/**
	 * Returns the shared instance.
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	/**
	 * Stores an empty settings row without autoloading it.
	 *
	 * The API key must not load on every front-end request.
	 */
	public static function activate() {
		if ( false === get_option( AIAURA_OPTION, false ) ) {
			add_option(
				AIAURA_OPTION,
				array(
					'api_base_url'       => Api_Client::default_api_base(),
					'api_key'            => '',
					'key_label'          => '',
					'product_skill_slug' => Product::DEFAULT_SKILL_SLUG,
				),
				'',
				false
			);
		}

		if ( function_exists( 'wp_set_option_autoload' ) ) {
			wp_set_option_autoload( AIAURA_OPTION, false );
		}

		Run_Repository::install();
	}

	/**
	 * Registers hooks.
	 */
	public function boot() {
		Run_Repository::maybe_upgrade();
		add_action( 'init', array( $this, 'load_textdomain' ) );
		( new Settings() )->boot();
		( new Rest() )->boot();
		( new Product() )->boot();
		( new Updates() )->boot();
	}

	/**
	 * Loads translations from languages/ on init.
	 *
	 * WordPress 6.7 warns when a text domain loads earlier than init.
	 */
	public function load_textdomain() {
		load_plugin_textdomain(
			'aiaura',
			false,
			dirname( plugin_basename( AIAURA_FILE ) ) . '/languages'
		);
	}
}
