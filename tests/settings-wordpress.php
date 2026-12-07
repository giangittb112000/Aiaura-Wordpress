<?php
/**
 * Run only in a disposable WordPress install:
 * wp eval-file wp-content/plugins/aiaura/tests/settings-wordpress.php
 * No HTTP requests or real API keys are used.
 */

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! get_user_by( 'login', 'review' ) ) {
	throw new RuntimeException( 'Requires WP-CLI in the disposable review installation.' );
}

require_once ABSPATH . 'wp-admin/includes/template.php';

global $wpdb;
$original = $wpdb->get_row( $wpdb->prepare( "SELECT option_value, autoload FROM {$wpdb->options} WHERE option_name = %s", AIAURA_OPTION ), ARRAY_A );
$baseline = array(
	'api_base_url'       => AIAURA_DEFAULT_API_BASE,
	'api_key'            => '',
	'key_label'          => '',
	'product_skill_slug' => AIAura\Product::DEFAULT_SKILL_SLUG,
);
$settings = new AIAura\Settings();
$settings->register();
$key = 'aura_' . str_repeat( 'T', 40 );

function aiaura_settings_check( $condition, $message ) {
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
	WP_CLI::log( 'PASS ' . $message );
}

try {
	$wpdb->replace( $wpdb->options, array( 'option_name' => AIAURA_OPTION, 'option_value' => maybe_serialize( $baseline ), 'autoload' => 'off' ), array( '%s', '%s', '%s' ) );
	wp_cache_delete( 'alloptions', 'options' );
	wp_cache_delete( AIAURA_OPTION, 'options' );
	wp_cache_set( 'aiaura_test_unrelated', 'preserved', 'options' );
	aiaura_settings_check( '' === get_option( AIAURA_OPTION )['api_key'], 'Initial blank settings are read into the individual option cache' );

	update_option( AIAURA_OPTION, array( 'api_base_url' => AIAURA_DEFAULT_API_BASE, 'api_key' => $key ) );
	$stored = maybe_unserialize( $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", AIAURA_OPTION ) ) );
	aiaura_settings_check( $key === $stored['api_key'], 'First save writes the key to the real database' );
	aiaura_settings_check( $key === get_option( AIAURA_OPTION )['api_key'], 'Reading after first save returns the new key instead of the cached blank value' );
	aiaura_settings_check( ! in_array( $wpdb->get_var( $wpdb->prepare( "SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", AIAURA_OPTION ) ), wp_autoload_values_to_autoload(), true ), 'Key remains excluded from autoload' );
	aiaura_settings_check( 'preserved' === wp_cache_get( 'aiaura_test_unrelated', 'options' ), 'Saving never flushes unrelated object cache entries' );

	update_option( AIAURA_OPTION, array( 'api_base_url' => AIAURA_DEFAULT_API_BASE, 'api_key' => '' ) );
	aiaura_settings_check( $key === get_option( AIAURA_OPTION )['api_key'], 'Submitting an empty password field preserves the saved key' );

	update_option( AIAURA_OPTION, array( 'api_base_url' => AIAURA_DEFAULT_API_BASE, 'api_key' => '', 'clear_api_key' => '1' ) );
	aiaura_settings_check( '' === get_option( AIAURA_OPTION )['api_key'], 'Explicitly clearing the key is reflected immediately' );
	update_option( AIAURA_OPTION, array( 'api_base_url' => AIAURA_DEFAULT_API_BASE, 'api_key' => $key ) );
	aiaura_settings_check( $key === get_option( AIAURA_OPTION )['api_key'], 'Saving again after clearing does not revive the stale blank cache' );
	ob_start();
	$settings->render_key_field();
	$html = ob_get_clean();
	aiaura_settings_check( false === strpos( $html, $key ) && false !== strpos( $html, 'value=""' ), 'Saved key is never rendered back into the password field' );
	WP_CLI::success( 'Settings save and targeted cache invalidation checks passed.' );
} finally {
	unregister_setting( 'aiaura', AIAURA_OPTION );
	if ( $original ) {
		$wpdb->update( $wpdb->options, $original, array( 'option_name' => AIAURA_OPTION ), array( '%s', '%s' ), array( '%s' ) );
	} else {
		$wpdb->delete( $wpdb->options, array( 'option_name' => AIAURA_OPTION ), array( '%s' ) );
	}
	wp_cache_delete( AIAURA_OPTION, 'options' );
	wp_cache_delete( 'alloptions', 'options' );
	wp_cache_delete( 'aiaura_test_unrelated', 'options' );
}
