<?php
/**
 * One active Content AI run per WooCommerce product (maps to AI Aura run id).
 *
 * @package AIAura
 */

namespace AIAura;

defined( 'ABSPATH' ) || exit;

/**
 * CRUD for {prefix}aiaura_runs.
 */
final class Run_Repository {

	const DB_VERSION_OPTION = 'aiaura_db_version';
	const DB_VERSION        = 1;

	/**
	 * @return string Full table name including prefix.
	 */
	public static function table_name() {
		global $wpdb;

		return $wpdb->prefix . 'aiaura_runs';
	}

	/**
	 * Creates or updates the table (dbDelta).
	 */
	public static function install() {
		global $wpdb;

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$table   = self::table_name();
		$charset = $wpdb->get_charset_collate();

		$sql = "CREATE TABLE {$table} (
			product_id bigint(20) unsigned NOT NULL,
			user_id bigint(20) unsigned NOT NULL DEFAULT 0,
			skill_slug varchar(64) NOT NULL DEFAULT '',
			run_id varchar(64) NOT NULL DEFAULT '',
			idempotency_key varchar(100) NOT NULL DEFAULT '',
			status varchar(20) NOT NULL DEFAULT 'queued',
			created_at datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
			updated_at datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
			PRIMARY KEY  (product_id)
		) {$charset};";

		dbDelta( $sql );
		update_option( self::DB_VERSION_OPTION, self::DB_VERSION, false );
	}

	/**
	 * Drops the runs table.
	 */
	public static function uninstall() {
		global $wpdb;

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name is internal.
		$wpdb->query( 'DROP TABLE IF EXISTS ' . self::table_name() );
		delete_option( self::DB_VERSION_OPTION );
	}

	/**
	 * Ensures schema exists on older installs.
	 */
	public static function maybe_upgrade() {
		$version = (int) get_option( self::DB_VERSION_OPTION, 0 );
		if ( $version < self::DB_VERSION ) {
			self::install();
		}
	}

	/**
	 * @param int $product_id Product post ID.
	 * @return array<string,mixed>|null
	 */
	public static function get_for_product( $product_id ) {
		global $wpdb;

		$product_id = (int) $product_id;
		if ( $product_id <= 0 ) {
			return null;
		}

		$table = self::table_name();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name internal.
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT product_id, user_id, skill_slug, run_id, idempotency_key, status, created_at, updated_at FROM {$table} WHERE product_id = %d",
				$product_id
			),
			ARRAY_A
		);

		return is_array( $row ) ? $row : null;
	}

	/**
	 * Replaces the active run for a product.
	 *
	 * @param int                 $product_id Product ID.
	 * @param array<string,mixed> $data       run fields.
	 * @return bool Whether persistence succeeded (including an unchanged replay).
	 */
	public static function replace_for_product( $product_id, array $data ) {
		global $wpdb;

		$product_id = (int) $product_id;
		if ( $product_id <= 0 ) {
			return false;
		}

		$now = current_time( 'mysql' );

		$table = self::table_name();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name internal.
		return false !== $wpdb->query( $wpdb->prepare(
			"INSERT INTO {$table} (product_id, user_id, skill_slug, run_id, idempotency_key, status, created_at, updated_at)
			VALUES (%d, %d, %s, %s, %s, %s, %s, %s)
			ON DUPLICATE KEY UPDATE user_id = VALUES(user_id), skill_slug = VALUES(skill_slug),
			run_id = VALUES(run_id), idempotency_key = VALUES(idempotency_key), status = VALUES(status),
			created_at = VALUES(created_at), updated_at = VALUES(updated_at)",
			$product_id,
			(int) ( $data['user_id'] ?? get_current_user_id() ),
			substr( (string) ( $data['skill_slug'] ?? '' ), 0, 64 ),
			substr( (string) ( $data['run_id'] ?? '' ), 0, 64 ),
			substr( (string) ( $data['idempotency_key'] ?? '' ), 0, 100 ),
			substr( (string) ( $data['status'] ?? 'queued' ), 0, 20 ),
			$now,
			$now
		) );
	}

	/**
	 * @param int    $product_id Product ID.
	 * @param string $status     API run status.
	 * @param string $run_id     Expected active run; stale polls must not update its replacement.
	 */
	public static function update_status( $product_id, $status, $run_id ) {
		global $wpdb;

		$product_id = (int) $product_id;
		if ( $product_id <= 0 ) {
			return false;
		}

		return false !== $wpdb->update(
			self::table_name(),
			array(
				'status'     => substr( (string) $status, 0, 20 ),
				'updated_at' => current_time( 'mysql' ),
			),
			array( 'product_id' => $product_id, 'run_id' => (string) $run_id ),
			array( '%s', '%s' ),
			array( '%d', '%s' )
		);
	}

	/**
	 * @param int    $product_id Product ID.
	 * @param string $run_id     Expected run, or empty for an unconditional internal cleanup.
	 */
	public static function delete_for_product( $product_id, $run_id = '' ) {
		global $wpdb;

		$product_id = (int) $product_id;
		if ( $product_id <= 0 ) {
			return false;
		}

		$where   = array( 'product_id' => $product_id );
		$formats = array( '%d' );
		if ( '' !== (string) $run_id ) {
			$where['run_id'] = (string) $run_id;
			$formats[]       = '%s';
		}
		return false !== $wpdb->delete(
			self::table_name(),
			$where,
			$formats
		);
	}
}
