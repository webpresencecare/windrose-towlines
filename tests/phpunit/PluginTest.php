<?php
/**
 * Headers, constants and what the plugin registers.
 *
 * @package Windrose\Towlines
 */

use Windrose\Towlines\Feed;
use Windrose\Towlines\Index;
use Windrose\Towlines\Plugin;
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
			$this->assertArrayHasKey( '/' . Rest::REST_NAMESPACE . $route, $routes );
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

	public function test_deactivation_clears_the_jobs_and_the_feed_rules_of_every_site(): void {
		$site = $this->site( 'deactivated' );
		wp_schedule_single_event( time(), Index::FILL_EVENT );
		wp_schedule_single_event( time(), Index::RESYNC_EVENT );
		foreach ( array( get_main_site_id(), $site ) as $id ) {
			switch_to_blog( $id );
			update_option( 'rewrite_rules', array( Feed::RULE => 'index.php?feed=towlines' ) );
			restore_current_blog();
		}

		Plugin::deactivate();

		$this->assertFalse( wp_next_scheduled( Index::FILL_EVENT ) );
		$this->assertFalse( wp_next_scheduled( Index::RESYNC_EVENT ) );
		foreach ( array( get_main_site_id(), $site ) as $id ) {
			switch_to_blog( $id );
			$rules = get_option( 'rewrite_rules' );
			restore_current_blog();
			$this->assertFalse( $rules, "Site $id rebuilds its rules without the feed." );
		}
		$this->assertTrue( Index::ready(), 'The table stays until the plugin is deleted.' );
	}

	/**
	 * @return array<string, array{0: bool}>
	 */
	public static function data_schema(): array {
		return array(
			'same schema'               => array( false ),
			'older schema, updated off' => array( true ),
		);
	}

	/**
	 * @dataProvider data_schema
	 *
	 * @param bool $older Whether the table is from an older schema (the plugin was updated while off).
	 */
	public function test_activated_again_the_index_is_built_anew( bool $older ): void {
		global $wpdb;
		$site = $this->site( 'reactivated' );
		$this->save( array( $this->group( 'News', array( 'sites' => array( 1 ) ), array( 'sites' => array( $site ) ) ) ) );
		$post = $this->post( $site );
		// A post deleted while the plugin was off keeps its row.
		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Tests.
			Index::table(),
			array(
				'site_id'           => $site,
				'post_id'           => 999999,
				'post_type'         => 'post',
				'post_date_gmt'     => '2026-01-01 00:00:00',
				'post_modified_gmt' => '2026-01-01 00:00:00',
				'terms'             => '',
			)
		);
		$this->assertContains( "$site:999999", $this->rows() );
		if ( $older ) {
			update_site_option( Index::DB_OPTION, '1' );
		}

		Plugin::activate();
		Index::fill_queued( 0 );

		$this->assertNotContains( "$site:999999", $this->rows() );
		$this->assertContains( "$site:$post", $this->rows() );
		$this->assertTrue( Index::ready() );
	}
}
