<?php
/**
 * Plugin Name:       AI Aura
 * Description:       Kết nối WordPress và WooCommerce với các skill AI của AI Aura.
 * Version:           0.1.0
 * Requires at least: 6.4
 * Requires PHP:      8.1
 * Author:            AI Aura
 * Text Domain:       aiaura
 * Domain Path:       /languages
 *
 * @package AIAura
 */

defined( 'ABSPATH' ) || exit;

define( 'AIAURA_VERSION', '0.1.0' );
define( 'AIAURA_FILE', __FILE__ );
define( 'AIAURA_PATH', plugin_dir_path( __FILE__ ) );
define( 'AIAURA_URL', plugin_dir_url( __FILE__ ) );
define( 'AIAURA_OPTION', 'aiaura_settings' );

require_once AIAURA_PATH . 'includes/class-api-client.php';
require_once AIAURA_PATH . 'includes/class-settings.php';
require_once AIAURA_PATH . 'includes/class-rest.php';
require_once AIAURA_PATH . 'includes/class-product.php';
require_once AIAURA_PATH . 'includes/class-updates.php';
require_once AIAURA_PATH . 'includes/class-plugin.php';

register_activation_hook( __FILE__, array( 'AIAura\\Plugin', 'activate' ) );

add_action(
	'plugins_loaded',
	static function () {
		AIAura\Plugin::instance()->boot();
	}
);
