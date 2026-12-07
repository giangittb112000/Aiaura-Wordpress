<?php
/**
 * Run ONLY in a disposable WordPress + WooCommerce database:
 * wp eval-file wp-content/plugins/aiaura/tests/wordpress.php
 * Uses WordPress HTTP mocks; never calls AI Aura or an AI provider.
 */

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! class_exists( 'WooCommerce' ) ) {
	throw new RuntimeException( 'Requires WP-CLI with WooCommerce activated in an isolated test install.' );
}

use AIAura\Run_Repository as Runs;

global $wpdb, $checks;
$checks = 0;
function aiaura_check( $condition, $message ) {
	global $checks;
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
	++$checks;
	WP_CLI::log( 'PASS ' . $message );
}
function aiaura_request( $method, $path, $data = null, $key = '' ) {
	$request = new WP_REST_Request( $method, '/aiaura/v1/' . $path );
	if ( null !== $data ) {
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( wp_json_encode( $data ) );
	}
	if ( $key ) {
		$request->set_header( 'Idempotency-Key', $key );
	}
	return rest_do_request( $request );
}

$settings = get_option( AIAURA_OPTION );
$original_user = get_current_user_id();
$user = get_user_by( 'login', 'review' );
if ( ! $user || ! user_can( $user, 'manage_options' ) ) {
	throw new RuntimeException( 'Create the disposable review administrator first.' );
}
wp_set_current_user( $user->ID );
update_option( AIAURA_OPTION, array( 'api_base_url' => 'https://api.example.test', 'api_key' => 'aura_' . str_repeat( 'x', 40 ), 'product_skill_slug' => 'test-skill' ), false );
Runs::install();
$product = new WC_Product_Simple();
$product->set_name( 'Review only' );
$product->set_description( 'original long' );
$product->set_short_description( 'original short' );
$product_id = $product->save();
$table = Runs::table_name();
$http_calls = array();
$upstream_status = 202;
$upstream_body = array( 'data' => array( 'id' => 'run-new', 'status' => 'queued' ) );
$http_mock = static function ( $preempt, $args, $url ) use ( &$http_calls, &$upstream_status, &$upstream_body ) {
	$http_calls[] = array( 'args' => $args, 'url' => $url );
	if ( 0 !== strpos( $url, 'https://api.example.test/api/v1/' ) ) {
		return new WP_Error( 'unexpected_http', 'External requests disabled during tests.' );
	}
	return array( 'response' => array( 'code' => $upstream_status ), 'headers' => array(), 'body' => wp_json_encode( $upstream_body ), 'cookies' => array() );
};
add_filter( 'pre_http_request', $http_mock, 10, 3 );

try {
	$queries = array();
	$record = static function ( $sql ) use ( &$queries ) { $queries[] = $sql; return $sql; };
	add_filter( 'query', $record );
	aiaura_check( Runs::replace_for_product( $product_id, array( 'run_id' => 'old', 'status' => 'running' ) ), 'Initial pointer saved' );
	aiaura_check( Runs::replace_for_product( $product_id, array( 'run_id' => 'current', 'status' => 'queued' ) ), 'Existing pointer replaced' );
	remove_filter( 'query', $record );
	$writes = array_values( array_filter( $queries, static function ( $sql ) use ( $table ) { return false !== strpos( $sql, $table ) && preg_match( '/^\s*(INSERT|DELETE|UPDATE)/i', $sql ); } ) );
	aiaura_check( 2 === count( $writes ) && false !== stripos( $writes[1], 'ON DUPLICATE KEY UPDATE' ), 'Each replacement uses one atomic upsert, without DELETE' );
	aiaura_check( 'current' === Runs::get_for_product( $product_id )['run_id'], 'Exactly one current pointer retained' );
	// Two independent DB connections contend for the same product row.
	$concurrent = new wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
	$wpdb->query( 'START TRANSACTION' );
	try {
		Runs::replace_for_product( $product_id, array( 'run_id' => 'writer-a' ) );
		$sql = str_replace( "'current'", "'writer-b'", $writes[1] );
		aiaura_check( mysqli_query( $concurrent->dbh, $sql, MYSQLI_ASYNC ), 'Concurrent upsert submitted on independent connection' );
		$read = array( $concurrent->dbh );
		$errors = $reject = array();
		aiaura_check( 0 === mysqli_poll( $read, $errors, $reject, 0, 10000 ), 'Second writer waits for the first transaction' );
		$wpdb->query( 'COMMIT' );
		$read = array( $concurrent->dbh );
		$errors = $reject = array();
		aiaura_check( mysqli_poll( $read, $errors, $reject, 5 ) > 0 && false !== mysqli_reap_async_query( $concurrent->dbh ), 'Concurrent replacement completes without duplicate primary key error' );
		aiaura_check( 'writer-b' === Runs::get_for_product( $product_id )['run_id'], 'Concurrent writers leave one complete current pointer' );
	} finally {
		$wpdb->query( 'ROLLBACK' );
		$concurrent->close();
	}
	aiaura_check( Runs::replace_for_product( $product_id, array( 'run_id' => 'current', 'status' => 'queued' ) ), 'Identical replay succeeds even when zero rows change' );
	aiaura_check( Runs::replace_for_product( $product_id, array( 'run_id' => 'current', 'status' => 'queued' ) ), 'Repeated identical replay still succeeds' );
	Runs::update_status( $product_id, 'failed', 'old' );
	aiaura_check( 'queued' === Runs::get_for_product( $product_id )['status'], 'Stale poll cannot change newer run status' );
	Runs::delete_for_product( $product_id, 'old' );
	aiaura_check( 'current' === Runs::get_for_product( $product_id )['run_id'], 'Stale discard cannot delete newer pointer' );

	$input = array( 'product_id' => $product_id, 'input' => array( 'product_name' => 'Test', 'notes' => "Line 1\nLine 2" ) );
	$fail_insert = static function ( $sql ) use ( $table ) { return preg_match( '/^INSERT INTO ' . preg_quote( $table, '/' ) . '\b/', $sql ) ? str_replace( $table, $table . '_missing_for_test', $sql ) : $sql; };
	$suppress = $wpdb->suppress_errors( true );
	add_filter( 'query', $fail_insert );
	$response = aiaura_request( 'POST', 'skills/test-skill/runs', $input, 'same-request-key' );
	remove_filter( 'query', $fail_insert );
	$wpdb->suppress_errors( $suppress );
	aiaura_check( 503 === $response->get_status(), 'Start returns 503 when pointer persistence fails' );
	aiaura_check( 'current' === Runs::get_for_product( $product_id )['run_id'], 'Failed write preserves the old pointer' );
	$response = aiaura_request( 'POST', 'skills/test-skill/runs', $input, 'same-request-key' );
	aiaura_check( 200 === $response->get_status() && 'run-new' === Runs::get_for_product( $product_id )['run_id'], 'Same request recovers pointer after database failure' );
	aiaura_check( $http_calls[0]['args']['headers']['Idempotency-Key'] === $http_calls[1]['args']['headers']['Idempotency-Key'], 'Idempotency header survives server proxy and retry' );
	$sent = json_decode( $http_calls[1]['args']['body'], true );
	aiaura_check( "Line 1\nLine 2" === $sent['input']['notes'], 'Multiline input reaches Public API intact' );
	aiaura_check( false === strpos( wp_json_encode( $response->get_data() ), 'aura_' ), 'API key is absent from browser response' );

	$upstream_body = array( 'data' => array( 'status' => 'queued' ) );
	$response = aiaura_request( 'POST', 'skills/test-skill/runs', $input, 'invalid-response' );
	aiaura_check( 502 === $response->get_status() && 'run-new' === Runs::get_for_product( $product_id )['run_id'], 'Missing upstream run id never overwrites pointer' );
	$before = count( $http_calls );
	$request = new WP_REST_Request( 'GET', '/aiaura/v1/runs/old' );
	$request->set_query_params( array( 'product_id' => $product_id ) );
	$response = rest_do_request( $request );
	aiaura_check( 403 === $response->get_status() && count( $http_calls ) === $before, 'Stale tab is rejected before upstream polling' );

	$upstream_status = 401;
	$upstream_body = array( 'message' => 'Revoked' );
	$request = new WP_REST_Request( 'GET', '/aiaura/v1/runs/run-new' );
	$request->set_query_params( array( 'product_id' => $product_id ) );
	$response = rest_do_request( $request );
	aiaura_check( 401 === $response->get_status() && 401 === $response->get_data()['status'], 'Permanent upstream error retains HTTP status for polling' );
	$upstream_status = 200;
	$upstream_body = array( 'data' => array( 'id' => 'run-new', 'status' => 'succeeded' ) );
	$response = rest_do_request( $request );
	aiaura_check( 200 === $response->get_status() && 'succeeded' === Runs::get_for_product( $product_id )['status'], 'Poll saves status of the matching run' );

	$malicious = '<h2 onclick="alert(1)">Title</h2><h3>Detail</h3><p style="color:red">Text<img src=x onerror="alert(1)"><a href="javascript:alert(1)">link</a></p>';
	$response = aiaura_request( 'POST', 'product/sanitize-html', array( 'html' => $malicious, 'context' => 'long' ) );
	$clean = $response->get_data()['data']['html'];
	aiaura_check( false !== strpos( $clean, '<h2>Title</h2><h3>Detail</h3>' ) && ! preg_match( '/onerror|onclick|style=|<img|<a\b/i', $clean ), 'Real wp_kses strips dangerous markup, preserving long headings' );
	$response = aiaura_request( 'POST', 'product/sanitize-html', array( 'html' => $malicious, 'context' => 'short' ) );
	aiaura_check( false === strpos( $response->get_data()['data']['html'], '<h2' ), 'Short description strips headings' );
	$reloaded = wc_get_product( $product_id );
	aiaura_check( 'original long' === $reloaded->get_description() && 'original short' === $reloaded->get_short_description(), 'Run, poll and sanitize never save product description' );

	$response = aiaura_request( 'DELETE', 'products/' . $product_id . '/content-run', array( 'run_id' => 'old' ) );
	aiaura_check( 200 === $response->get_status() && 'run-new' === Runs::get_for_product( $product_id )['run_id'], 'REST stale discard preserves the current run' );
	$response = aiaura_request( 'DELETE', 'products/' . $product_id . '/content-run', array( 'run_id' => 'run-new' ) );
	aiaura_check( 200 === $response->get_status() && null === Runs::get_for_product( $product_id ), 'REST discard deletes matching pointer' );
	wp_set_current_user( 0 );
	aiaura_check( 401 === aiaura_request( 'POST', 'product/sanitize-html', array( 'html' => $malicious ) )->get_status(), 'Anonymous caller cannot sanitize or use skills' );
	WP_CLI::success( $checks . ' integration assertions passed.' );
} finally {
	remove_filter( 'pre_http_request', $http_mock );
	Runs::delete_for_product( $product_id );
	wp_delete_post( $product_id, true );
	wp_set_current_user( $original_user );
	update_option( AIAURA_OPTION, $settings, false );
}
