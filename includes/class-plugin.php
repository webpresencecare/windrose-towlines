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
		add_action( 'init', array( __CLASS__, 'load_textdomain' ) );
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
	 * Activation (for the network): creates the index table and fills it from the groups.
	 *
	 * @return void
	 */
	public static function activate(): void {
		if ( is_multisite() ) {
			Index::install();
		}
	}

	/**
	 * Loads translations (on init: earlier triggers WordPress's "translation loading was triggered too early" notice).
	 *
	 * @return void
	 */
	public static function load_textdomain(): void {
		load_plugin_textdomain( 'windrose-towlines', false, dirname( plugin_basename( WINDROSE_TOWLINES_FILE ) ) . '/languages' );
	}
}
