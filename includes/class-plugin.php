<?php
/**
 * Start-up: hooks every part.
 *
 * @package Windrose\Towlines
 */

declare( strict_types=1 );

namespace Windrose\Towlines;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Boots the plugin.
 */
final class Plugin {

	/**
	 * Hooks everything (on plugins_loaded). A network plugin: nothing runs on a single site.
	 *
	 * @return void
	 */
	public static function boot(): void {
		if ( ! is_multisite() ) {
			return;
		}
		Groups::init();
		Index::init();
		Loop::init();
		Feed::init();
		Settings::init();
		Editor::init();
		Rest::init();
		Cli::init();
		if ( is_admin() ) {
			Admin::init();
		}
	}

	/**
	 * Activation (for the network): creates or updates the index table, then builds the index anew from the groups.
	 * Activated again, posts published, changed or deleted while the plugin was off are taken in.
	 *
	 * @return void
	 */
	public static function activate(): void {
		if ( is_multisite() ) {
			Index::rebuild();
		}
	}

	/**
	 * Deactivation: the index's jobs leave WP-Cron (on the main site, where they run), and the feed's address leaves
	 * the rewrite rules of every site (WordPress rebuilds them on the next request, without it). Deleting the stored
	 * rules, not flushing them: the rule is still registered during deactivation, and a flush would write it back.
	 * The table and the settings stay until the plugin is deleted.
	 *
	 * @return void
	 */
	public static function deactivate(): void {
		if ( ! is_multisite() ) {
			return;
		}
		switch_to_blog( get_main_site_id() );
		wp_clear_scheduled_hook( Index::FILL_EVENT );
		wp_clear_scheduled_hook( Index::RESYNC_EVENT );
		restore_current_blog();
		$sites = get_sites(
			array(
				'fields' => 'ids',
				'number' => 0,
			)
		);
		foreach ( $sites as $site ) {
			switch_to_blog( (int) $site );
			delete_option( 'rewrite_rules' );
			restore_current_blog();
		}
	}
}
