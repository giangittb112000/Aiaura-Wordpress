<?php
/**
 * Deletes stored settings and the product runs table when the plugin is removed.
 *
 * @package AIAura
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

/**
 * Option name matches AIAURA_OPTION in aiaura.php.
 */
function aiaura_delete_settings() {
	delete_option( 'aiaura_settings' );
	delete_option( 'aiaura_db_version' );
}

/**
 * Drops per-site tables.
 */
function aiaura_drop_tables() {
	global $wpdb;

	$table = $wpdb->prefix . 'aiaura_runs';
	// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name is internal.
	$wpdb->query( 'DROP TABLE IF EXISTS ' . $table );
}

delete_site_option( 'aiaura_auto_updates_initialized' );
$aiaura_file = plugin_basename( __DIR__ . '/aiaura.php' );
$aiaura_auto = (array) get_site_option( 'auto_update_plugins', array() );
update_site_option( 'auto_update_plugins', array_values( array_diff( $aiaura_auto, array( $aiaura_file ) ) ) );

if ( is_multisite() ) {
	$aiaura_site_ids = get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	);

	foreach ( $aiaura_site_ids as $aiaura_site_id ) {
		switch_to_blog( (int) $aiaura_site_id );
		aiaura_delete_settings();
		aiaura_drop_tables();
		restore_current_blog();
	}
} else {
	aiaura_delete_settings();
	aiaura_drop_tables();
}