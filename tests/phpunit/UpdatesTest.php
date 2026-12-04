<?php
/**
 * Updates from GitHub: Windrose Common (bundled) recognises this plugin, and never updates a git working copy.
 *
 * @package Windrose\Towlines
 */

use Windrose\Common\Updater;

/**
 * @coversNothing
 */
class UpdatesTest extends WP_UnitTestCase {

	public function test_library_loaded_and_plugin_recognised(): void {
		$this->assertTrue( defined( 'WINDROSE_COMMON_VERSION' ) );
		$slug = basename( WINDROSE_TOWLINES_FILE, '.php' );
		$this->assertTrue( Updater::is_windrose_plugin( $slug . '/' . $slug . '.php', array( 'UpdateURI' => 'https://github.com/webpresencecare/' . $slug ) ) );
		$this->assertFalse( Updater::is_windrose_plugin( $slug . '/' . $slug . '.php', array( 'UpdateURI' => 'https://github.com/someone-else/' . $slug ) ) );
		$this->assertFalse( Updater::is_windrose_plugin( 'other/other.php', array( 'UpdateURI' => 'https://github.com/webpresencecare/other' ) ) );
	}
}
