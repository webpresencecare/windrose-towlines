<?php
/**
 * Headers, constants and what the plugin registers.
 *
 * @package Windrose\Towlines
 */

use Windrose\Towlines\Rest;
use Windrose\Towlines\Settings;

/**
 * @coversNothing
 */
class PluginTest extends Towlines_TestCase {

	/**
	 * The main file's headers.
	 *
	 * @return array<string, string>
	 */
	private function headers(): array {
		return get_file_data(
			WINDROSE_TOWLINES_FILE,
			array(
				'Name'      => 'Plugin Name',
				'Version'   => 'Version',
				'WP'        => 'Requires at least',
				'PHP'       => 'Requires PHP',
				'Domain'    => 'Text Domain',
				'Network'   => 'Network',
				'UpdateURI' => 'Update URI',
				'Plugins'   => 'Requires Plugins',
			)
		);
	}

	public function test_headers_match_the_constants_and_the_conventions(): void {
		$headers = $this->headers();
		$this->assertSame( 'Windrose Towlines - Network Content', $headers['Name'] );
		$this->assertSame( WINDROSE_TOWLINES_VERSION, $headers['Version'] );
		$this->assertSame( '7.2', $headers['WP'] );
		$this->assertSame( '8.4', $headers['PHP'] );
		$this->assertSame( 'windrose-towlines', $headers['Domain'] );
		$this->assertSame( 'true', $headers['Network'] );
		$this->assertSame( 'advanced-query-loop', $headers['Plugins'] );
		$this->assertSame( 'https://github.com/webpresencecare/windrose-towlines', $headers['UpdateURI'] );
	}

	public function test_version_is_the_same_in_package_json_and_readme(): void {
		$package = json_decode( (string) file_get_contents( WINDROSE_TOWLINES_DIR . '/package.json' ), true );
		$this->assertIsArray( $package );
		$this->assertSame( WINDROSE_TOWLINES_VERSION, $package['version'] );
		$this->assertMatchesRegularExpression( '/^Stable tag: ' . preg_quote( WINDROSE_TOWLINES_VERSION, '/' ) . '$/m', (string) file_get_contents( WINDROSE_TOWLINES_DIR . '/readme.txt' ) );
	}

	public function test_registers_routes_and_records_post_types(): void {
		$routes = rest_get_server()->get_routes();
		foreach ( array( '/groups', '/sites', '/index/rebuild', '/settings' ) as $route ) {
			$this->assertArrayHasKey( '/' . Rest::NAMESPACE . $route, $routes );
		}
		$site = $this->site( 'events' );
		switch_to_blog( $site );
		register_post_type(
			'event',
			array(
				'public' => true,
				'label'  => 'Events',
			)
		);
		Settings::record_post_types();
		unregister_post_type( 'event' );
		restore_current_blog();
		$this->assertArrayHasKey( 'event', Settings::network_post_types(), 'A site-only post type is offered in Network Admin.' );
	}
}
