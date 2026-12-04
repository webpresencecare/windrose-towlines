<?php
/**
 * The network screen (Network Admin, Settings, Windrose Towlines): reading groups, the index, the uninstall setting.
 * A React screen (DataViews) reading and saving through the plugin's REST routes (Rest).
 *
 * @package Windrose\Towlines
 */

declare( strict_types=1 );

namespace Windrose\Towlines;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Menu entry, page and script.
 */
final class Admin {

	/** Page slug. */
	public const PAGE = 'windrose-towlines';

	/**
	 * Hook suffix of the page.
	 *
	 * @var string
	 */
	private static string $hook = '';

	/**
	 * Hooks.
	 *
	 * @return void
	 */
	public static function init(): void {
		add_action( 'network_admin_menu', array( __CLASS__, 'menu' ) );
		add_filter( 'network_admin_plugin_action_links_' . plugin_basename( WINDROSE_TOWLINES_FILE ), array( __CLASS__, 'action_links' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
	}

	/**
	 * The screen's address.
	 *
	 * @return string
	 */
	public static function url(): string {
		return network_admin_url( 'settings.php?page=' . self::PAGE );
	}

	/**
	 * Network Admin, Settings, Windrose Towlines.
	 *
	 * @return void
	 */
	public static function menu(): void {
		// The plugin's name is not translated (only the words after " - " in its Plugin Name header are).
		$hook       = add_submenu_page( 'settings.php', 'Windrose Towlines', 'Windrose Towlines', 'manage_network_options', self::PAGE, array( __CLASS__, 'render' ) );
		self::$hook = is_string( $hook ) ? $hook : '';
	}

	/**
	 * A Settings link on the network's Plugins screen.
	 *
	 * @param array<int|string, string> $links Links.
	 * @return array<int|string, string>
	 */
	public static function action_links( $links ): array {
		$links = (array) $links;
		if ( current_user_can( 'manage_network_options' ) ) {
			array_unshift( $links, sprintf( '<a href="%1$s">%2$s</a>', esc_url( self::url() ), esc_html__( 'Settings', 'windrose-towlines' ) ) );
		}
		return $links;
	}

	/**
	 * The page: a heading and the root the React screen fills.
	 *
	 * @return void
	 */
	public static function render(): void {
		echo '<div class="wrap"><h1>' . esc_html( get_admin_page_title() ) . '</h1>';
		echo '<div id="windrose-towlines-network"><noscript><p>' . esc_html__( 'This screen needs JavaScript.', 'windrose-towlines' ) . '</p></noscript></div></div>';
	}

	/**
	 * Loads the screen's script and styles on its page only.
	 *
	 * @param string $hook_suffix Current admin page.
	 * @return void
	 */
	public static function enqueue( $hook_suffix ): void {
		if ( '' === self::$hook || self::$hook !== $hook_suffix ) {
			return;
		}
		$asset = self::asset( 'network' );
		wp_enqueue_script( 'windrose-towlines-network', plugins_url( 'build/admin/network.js', WINDROSE_TOWLINES_FILE ), $asset['dependencies'], $asset['version'], array( 'in_footer' => true ) );
		wp_set_script_translations( 'windrose-towlines-network', 'windrose-towlines', WINDROSE_TOWLINES_DIR . '/languages' );
		wp_add_inline_script(
			'windrose-towlines-network',
			'window.windroseTowlinesNetwork = ' . wp_json_encode(
				array(
					'labelMax' => Groups::LABEL_MAX,
					'sabir'    => Groups::sabir(),
				)
			) . ';',
			'before'
		);
		if ( is_readable( WINDROSE_TOWLINES_DIR . '/build/admin/network.css' ) ) {
			wp_enqueue_style( 'windrose-towlines-network', plugins_url( 'build/admin/network.css', WINDROSE_TOWLINES_FILE ), array( 'wp-components' ), $asset['version'] );
		}
	}

	/**
	 * Dependencies and version of a built script (build/admin/<name>.asset.php).
	 *
	 * @param string $name Entry name.
	 * @return array{dependencies: array<int, non-falsy-string>, version: string}
	 */
	public static function asset( string $name ): array {
		$file  = WINDROSE_TOWLINES_DIR . '/build/admin/' . $name . '.asset.php';
		$asset = is_readable( $file ) ? require $file : array();
		return array(
			'dependencies' => is_array( $asset ) && isset( $asset['dependencies'] ) && is_array( $asset['dependencies'] ) ? array_values( array_filter( array_map( 'strval', $asset['dependencies'] ) ) ) : array(),
			'version'      => is_array( $asset ) && isset( $asset['version'] ) ? (string) $asset['version'] : WINDROSE_TOWLINES_VERSION,
		);
	}
}
