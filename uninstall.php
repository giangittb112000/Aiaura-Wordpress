<?php
/**
 * Deletes the stored API key when the plugin is removed.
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
}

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
		restore_current_blog();
	}
} else {
	aiaura_delete_settings();
}
