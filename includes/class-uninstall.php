<?php
/**
 * Uninstall (called by uninstall.php): the index table and its options always go (derived data); the reading groups
 * and settings only when the network administrator opted in (Settings::delete_data()); each site's post type record
 * and cached lists go too.
 *
 * @package Windrose\Towlines
 */

declare( strict_types=1 );

namespace Windrose\Towlines;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Removes the plugin's data.
 */
final class Uninstall {

	/**
	 * Runs once for the network.
	 *
	 * @return void
	 */
	public static function run(): void {
		global $wpdb;
		if ( ! is_multisite() ) {
			return;
		}
		Index::drop();
		if ( is_site_meta_supported() ) {
			$wpdb->delete( $wpdb->blogmeta, array( 'meta_key' => Settings::POST_TYPES_META ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Once, at uninstall.
		}
		foreach ( get_sites(
			array(
				'fields' => 'ids',
				'number' => 0,
			)
		) as $site ) {
			$options = $wpdb->get_blog_prefix( (int) $site ) . 'options';
			// Cached lists (transients of each reading site): every row whose name starts with the prefix.
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$options} WHERE option_name LIKE %s OR option_name LIKE %s", $wpdb->esc_like( '_transient_' . Loop::CACHE_PREFIX ) . '%', $wpdb->esc_like( '_transient_timeout_' . Loop::CACHE_PREFIX ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Once, at uninstall; table name from core.
		}
		if ( Settings::delete_data() ) {
			delete_site_option( Groups::OPTION );
			delete_site_option( Settings::OPTION );
		}
	}
}
