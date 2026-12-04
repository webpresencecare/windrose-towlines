<?php
/**
 * The network's own settings (network option OPTION): whether deleting the plugin also deletes the reading groups.
 * The index (derived data, rebuilt from the posts) always goes with the plugin.
 *
 * Also records each site's public post types in its site meta (POST_TYPES_META) when its own admin loads: post types
 * live in code, and Network Admin only knows the ones registered network-wide.
 *
 * @package Windrose\Towlines
 */

declare( strict_types=1 );

namespace Windrose\Towlines;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Network settings and post types offered.
 */
final class Settings {

	/** The network option. */
	public const OPTION = 'windrose_towlines_network';

	/** Site meta: the site's public post types (name => label). */
	public const POST_TYPES_META = 'windrose_towlines_post_types';

	/**
	 * Hooks.
	 *
	 * @return void
	 */
	public static function init(): void {
		add_action( 'admin_init', array( __CLASS__, 'record_post_types' ), 20 );
	}

	/**
	 * Whether deleting the plugin deletes the reading groups.
	 *
	 * @return bool
	 */
	public static function delete_data(): bool {
		$stored = get_site_option( self::OPTION, array() );
		return is_array( $stored ) && ! empty( $stored['delete_data'] );
	}

	/**
	 * Saves whether deleting the plugin deletes the reading groups.
	 *
	 * @param bool $delete Delete.
	 * @return void
	 */
	public static function set_delete_data( bool $delete ): void {
		update_site_option( self::OPTION, array( 'delete_data' => $delete ) );
	}

	/**
	 * Public post types registered in this request (name => label), media left out.
	 *
	 * @return array<string, string>
	 */
	public static function local_post_types(): array {
		$types = array();
		foreach ( get_post_types( array( 'public' => true ), 'objects' ) as $name => $type ) {
			if ( 'attachment' !== $name ) {
				$types[ (string) $name ] = (string) $type->labels->singular_name;
			}
		}
		ksort( $types );
		return $types;
	}

	/**
	 * Records the site's public post types in its site meta, when they changed (a site's admin screens only).
	 *
	 * @return void
	 */
	public static function record_post_types(): void {
		if ( ! is_multisite() || is_network_admin() || ! is_site_meta_supported() ) {
			return;
		}
		$site  = get_current_blog_id();
		$types = self::local_post_types();
		if ( get_site_meta( $site, self::POST_TYPES_META, true ) !== $types ) {
			update_site_meta( $site, self::POST_TYPES_META, $types );
		}
	}

	/**
	 * Every post type known on the network: this request's, plus those recorded by the sites (name => label).
	 *
	 * @return array<string, string>
	 */
	public static function network_post_types(): array {
		global $wpdb;
		$types = self::local_post_types();
		if ( is_site_meta_supported() ) {
			// One query for every site's record (site meta is not primed for all sites otherwise).
			$rows = $wpdb->get_col( $wpdb->prepare( "SELECT meta_value FROM {$wpdb->blogmeta} WHERE meta_key = %s", self::POST_TYPES_META ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Network Admin only, a live read.
			foreach ( $rows as $row ) {
				$recorded = maybe_unserialize( (string) $row );
				foreach ( is_array( $recorded ) ? $recorded : array() as $name => $label ) {
					$name = sanitize_key( (string) $name );
					if ( '' !== $name && ! isset( $types[ $name ] ) ) {
						$types[ $name ] = is_string( $label ) ? $label : $name;
					}
				}
			}
		}
		ksort( $types );
		return $types;
	}
}
