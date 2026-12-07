<?php
/**
 * Run only in the disposable WordPress review install:
 * wp eval-file wp-content/plugins/aiaura/tests/updates-wordpress.php
 * HTTP metadata is mocked; no plugin is downloaded or installed.
 */
if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! get_user_by( 'login', 'review' ) ) {
	throw new RuntimeException( 'Requires WP-CLI in the disposable review installation.' );
}
require_once ABSPATH . 'wp-admin/includes/plugin.php';
require_once ABSPATH . 'wp-admin/includes/update.php';
require_once ABSPATH . 'wp-admin/includes/template.php';
require_once ABSPATH . 'wp-admin/includes/file.php';
require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';

$original_user = get_current_user_id();
$original_cache = get_transient( AIAura\Updates::CACHE_KEY );
$original_updates = get_site_transient( 'update_plugins' );
$original_auto = get_site_option( 'auto_update_plugins', array() );
$original_initialized = get_site_option( AIAura\Updates::AUTO_INITIALIZED, false );
$file = plugin_basename( AIAURA_FILE );
$provider_version = AIAURA_VERSION;
$provider_calls = 0;
$provider_error = false;
$provider_draft = false;
$provider_package = null;
$updates = new AIAura\Updates();
function aiaura_update_check( $condition, $message ) {
	if ( ! $condition ) { throw new RuntimeException( $message ); }
	WP_CLI::log( 'PASS ' . $message );
}
$mock = static function ( $preempt, $args, $url ) use ( &$provider_version, &$provider_calls, &$provider_error, &$provider_draft, &$provider_package ) {
	if ( AIAura\Updates::RELEASE_API === $url ) {
		++$provider_calls;
		if ( $provider_error ) { return new WP_Error( 'offline', 'GitHub is unavailable in this test.' ); }
		$data = array( 'tag_name' => 'v' . $provider_version, 'draft' => $provider_draft, 'body' => 'Test release', 'assets' => array( array( 'name' => 'aiaura.zip', 'browser_download_url' => $provider_package ?? AIAura\Updates::REPOSITORY . '/releases/download/v' . $provider_version . '/aiaura.zip' ) ) );
	} elseif ( 'api.wordpress.org' === wp_parse_url( $url, PHP_URL_HOST ) ) {
		$data = array( 'plugins' => array(), 'no_update' => array(), 'translations' => array() );
	} else {
		return new WP_Error( 'unexpected_http', 'Network requests are disabled in this test.' );
	}
	return array( 'response' => array( 'code' => 200 ), 'headers' => array(), 'body' => wp_json_encode( $data ), 'cookies' => array() );
};
add_filter( 'pre_http_request', $mock, 10, 3 );
try {
	wp_set_current_user( get_user_by( 'login', 'review' )->ID );
	delete_transient( AIAura\Updates::CACHE_KEY );
	delete_site_transient( 'update_plugins' );
	wp_update_plugins();
	$current = get_site_transient( 'update_plugins' );
	aiaura_update_check( isset( $current->no_update[ $file ] ), 'Core records current-version metadata so the native auto-update control remains available' );
	aiaura_update_check( ! isset( $current->response[ $file ] ), 'Current version is not advertised as an upgrade' );
	aiaura_update_check( 1 === $provider_calls, 'First check fetches release metadata once' );

	$provider_version = '99.0.0';
	delete_site_transient( 'update_plugins' );
	wp_update_plugins();
	aiaura_update_check( 1 === $provider_calls && isset( get_site_transient( 'update_plugins' )->no_update[ $file ] ), 'Background checks reuse cached GitHub metadata' );
	wp_set_current_user( 0 );
	$updates->refresh_release_cache();
	aiaura_update_check( false !== get_transient( AIAura\Updates::CACHE_KEY ), 'Unauthenticated visitors cannot invalidate the release cache' );
	wp_set_current_user( get_user_by( 'login', 'review' )->ID );
	$updates->refresh_release_cache();
	aiaura_update_check( false === get_transient( AIAura\Updates::CACHE_KEY ), 'Updates screen refresh removes cached provider metadata for an authorized administrator' );
	aiaura_update_check( false === get_site_transient( 'update_plugins' ), 'Manual refresh also resets the native last-check cache so a recent check cannot hide the new release' );
	wp_update_plugins();
	$current = get_site_transient( 'update_plugins' );
	aiaura_update_check( 2 === $provider_calls && isset( $current->response[ $file ] ) && '99.0.0' === $current->response[ $file ]->new_version, 'Manual refresh lets WordPress discover a new release immediately' );
	aiaura_update_check( ! isset( $current->no_update[ $file ] ), 'New releases move from no_update to the core update queue' );
	aiaura_update_check( ! isset( $current->response[ $file ]->autoupdate ), 'Plugin does not force automatic installation over the administrator preference' );
	$automatic = new WP_Automatic_Updater();
	update_site_option( 'auto_update_plugins', array() );
	aiaura_update_check( ! $automatic->should_update( 'plugin', $current->response[ $file ], WP_PLUGIN_DIR ), 'Native automatic updater refuses installation when the administrator has not opted in' );
	update_site_option( 'auto_update_plugins', array( $file ) );
	aiaura_update_check( $automatic->should_update( 'plugin', $current->response[ $file ], WP_PLUGIN_DIR ), 'Native automatic updater accepts this GitHub package after administrator opt-in' );
	aiaura_update_check( false === $updates->offer( false, array( 'Version' => '0.0.1' ), 'another/plugin.php' ), 'Other plugins are untouched by the GitHub provider hook' );

	delete_site_option( AIAura\Updates::AUTO_INITIALIZED );
	update_site_option( 'auto_update_plugins', array( 'other/plugin.php' ) );
	wp_set_current_user( 0 );
	$updates->initialize_auto_updates();
	aiaura_update_check( array( 'other/plugin.php' ) === get_site_option( 'auto_update_plugins' ), 'Visitors cannot enable automatic updates' );
	wp_set_current_user( get_user_by( 'login', 'review' )->ID );
	$updates->initialize_auto_updates();
	aiaura_update_check( in_array( $file, get_site_option( 'auto_update_plugins' ), true ), 'Automatic updates are enabled on the first authorized admin visit' );
	aiaura_update_check( in_array( 'other/plugin.php', get_site_option( 'auto_update_plugins' ), true ), 'Enabling AI Aura preserves automatic-update choices for other plugins' );
	update_site_option( 'auto_update_plugins', array( 'other/plugin.php' ) );
	$updates->initialize_auto_updates();
	aiaura_update_check( ! in_array( $file, get_site_option( 'auto_update_plugins' ), true ), 'Later admin opt-out is preserved on subsequent visits' );

	$before = get_site_transient( 'update_plugins' );
	$before->response['other/plugin.php'] = (object) array( 'new_version' => '2.0.0' );
	set_site_transient( 'update_plugins', $before );
	$calls_before = $provider_calls;
	$result = $updates->check_for_updates();
	aiaura_update_check( ! is_wp_error( $result ) && $provider_calls === $calls_before + 1, 'Explicit check bypasses caches and fetches GitHub once' );
	aiaura_update_check( isset( get_site_transient( 'update_plugins' )->response[ $file ] ), 'Explicit check prepares the native WordPress update offer' );
	aiaura_update_check( isset( get_site_transient( 'update_plugins' )->response['other/plugin.php'] ), 'Manual check preserves update offers for other plugins' );
	$calls_before = $provider_calls;
	ob_start(); $updates->render_panel(); $panel = ob_get_clean();
	aiaura_update_check( $provider_calls === $calls_before, 'Opening the update panel makes no network request' );
	aiaura_update_check( str_contains( $panel, 'Kiểm tra cập nhật' ) && str_contains( $panel, 'Cập nhật ngay' ), 'New release shows check and install actions in the AI Aura panel' );
	aiaura_update_check( str_contains( $panel, 'action=upgrade-plugin' ) && str_contains( $panel, '_wpnonce=' ), 'Install button uses the core upgrader with a WordPress nonce' );
	aiaura_update_check( str_contains( $panel, 'aiaura_auto_updates' ) && str_contains( $panel, 'Bật tự động cập nhật' ), 'Panel exposes a separate action to enable automatic updates' );
	wp_set_current_user( 0 );
	$result = $updates->check_for_updates();
	aiaura_update_check( is_wp_error( $result ) && $provider_calls === $calls_before, 'Unauthorized checks fail without contacting GitHub' );
	ob_start(); $updates->render_panel(); $panel = ob_get_clean();
	aiaura_update_check( '' === $panel, 'Update controls are hidden from users without update permission' );
	wp_set_current_user( get_user_by( 'login', 'review' )->ID );

	$provider_error = true;
	$result = $updates->check_for_updates();
	aiaura_update_check( is_wp_error( $result ), 'Failed GitHub check is an error, not a false latest-version claim' );
	set_transient( 'aiaura_update_notice_' . get_current_user_id(), 'failed', MINUTE_IN_SECONDS );
	ob_start(); $updates->render_panel(); $panel = ob_get_clean();
	aiaura_update_check( str_contains( $panel, 'Không kiểm tra được phiên bản' ) && ! str_contains( $panel, 'Cập nhật ngay' ), 'Failed check renders a recoverable error with no install action' );
	$provider_error = false;
	$provider_draft = true;
	aiaura_update_check( is_wp_error( $updates->check_for_updates() ), 'Draft releases are rejected' );
	$provider_draft = false;
	$provider_package = 'https://untrusted.example/aiaura.zip';
	aiaura_update_check( is_wp_error( $updates->check_for_updates() ), 'ZIP from an unrelated host is rejected' );
	$provider_package = AIAura\Updates::REPOSITORY . '/releases/download/v0.0.1/aiaura.zip';
	aiaura_update_check( is_wp_error( $updates->check_for_updates() ), 'ZIP belonging to a different tag is rejected' );
	$provider_package = null;
	$provider_version = AIAURA_VERSION;
	$updates->check_for_updates();
	ob_start(); $updates->render_panel(); $panel = ob_get_clean();
	aiaura_update_check( str_contains( $panel, 'phiên bản mới nhất' ) && ! str_contains( $panel, 'Cập nhật ngay' ), 'Current release shows up-to-date status without an install button' );
	WP_CLI::success( 'WordPress update discovery, manual controls and automatic-update preferences passed.' );
} finally {
	remove_filter( 'pre_http_request', $mock );
	wp_set_current_user( $original_user );
	update_site_option( 'auto_update_plugins', $original_auto );
	if ( false === $original_initialized ) { delete_site_option( AIAura\Updates::AUTO_INITIALIZED ); }
	else { update_site_option( AIAura\Updates::AUTO_INITIALIZED, $original_initialized ); }
	if ( false === $original_cache ) { delete_transient( AIAura\Updates::CACHE_KEY ); }
	else { set_transient( AIAura\Updates::CACHE_KEY, $original_cache, 12 * HOUR_IN_SECONDS ); }
	if ( false === $original_updates ) { delete_site_transient( 'update_plugins' ); }
	else { set_site_transient( 'update_plugins', $original_updates ); }
}
