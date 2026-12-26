<?php
/**
 * Plugin Name:       Windrose Towlines - Network Content
 * Plugin URI:        https://www.webpresencecare.com/plugins
 * Description:       Network content for WordPress multisite networks: list posts of other sites in an Advanced Query Loop block, by reading groups set in Network Admin.
 * Version:           0.2.5
 * Requires at least: 7.2
 * Requires PHP:      8.4
 * Author:            Patricia BT
 * Author URI:        https://patriciabt.com
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       windrose-towlines
 * Domain Path:       /languages
 * Network:           true
 * Requires Plugins:  advanced-query-loop
 * Update URI:        https://github.com/webpresencecare/windrose-towlines
 *
 * @package Windrose\Towlines
 */

declare( strict_types=1 );

namespace Windrose\Towlines;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'WINDROSE_TOWLINES_VERSION', '0.2.5' );
define( 'WINDROSE_TOWLINES_FILE', __FILE__ );
define( 'WINDROSE_TOWLINES_DIR', __DIR__ );

spl_autoload_register(
	static function ( string $class_name ): void {
		$prefix = __NAMESPACE__ . '\\';
		if ( ! str_starts_with( $class_name, $prefix ) ) {
			return;
		}
		$name = substr( $class_name, strlen( $prefix ) );
		$file = __DIR__ . '/includes/class-' . strtolower( str_replace( '_', '-', $name ) ) . '.php';
		if ( ! str_contains( $name, '\\' ) && is_readable( $file ) ) {
			require_once $file;
		}
	}
);

// Updates from GitHub releases through Windrose Common (the newest copy bundled by any Windrose plugin runs).
require_once __DIR__ . '/common/bootstrap.php';

register_activation_hook( __FILE__, array( Plugin::class, 'activate' ) );
register_deactivation_hook( __FILE__, array( Plugin::class, 'deactivate' ) );
add_action( 'plugins_loaded', array( Plugin::class, 'boot' ) );
