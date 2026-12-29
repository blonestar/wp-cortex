<?php
/**
 * Connection-owned MySQL locks for site-local work.
 *
 * @package WPCortex
 */

namespace WPCortex\Storage;

defined( 'ABSPATH' ) || exit;

/**
 * Locks expire on disconnect. Only the owning connection can release them.
 */
final class Lock {

	/**
	 * Isolate names per site within the server's 64-character limit.
	 */
	private static function name( string $key ): string {
		global $wpdb;

		return 'wp_cortex_' . md5( DB_NAME . ':' . $wpdb->prefix . ':' . $key );
	}

	/**
	 * Acquire a named lock, optionally waiting for a short update.
	 */
	public static function acquire( string $key, int $wait = 0 ): bool {
		global $wpdb;

		return 1 === (int) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', self::name( $key ), $wait ) );
	}

	/**
	 * Detect a reconnect that released the writer lock during a slow batch.
	 */
	public static function owns( string $key ): bool {
		global $wpdb;

		return 1 === (int) $wpdb->get_var( $wpdb->prepare( 'SELECT IS_USED_LOCK(%s) = CONNECTION_ID()', self::name( $key ) ) );
	}

	/**
	 * Check whether another operation owns the lock.
	 */
	public static function busy( string $key ): bool {
		global $wpdb;

		return 1 !== (int) $wpdb->get_var( $wpdb->prepare( 'SELECT IS_FREE_LOCK(%s)', self::name( $key ) ) );
	}

	/**
	 * Release the current connection's claim.
	 */
	public static function release( string $key ): void {
		global $wpdb;

		$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', self::name( $key ) ) );
	}
}
