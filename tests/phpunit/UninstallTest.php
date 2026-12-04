<?php
/**
 * Uninstall: the index always goes; the groups only when asked.
 *
 * @package Windrose\Towlines
 */

use Windrose\Towlines\Groups;
use Windrose\Towlines\Index;
use Windrose\Towlines\Settings;
use Windrose\Towlines\Uninstall;

/**
 * @covers \Windrose\Towlines\Uninstall
 */
class UninstallTest extends Towlines_TestCase {

	/**
	 * Whether the index table exists.
	 *
	 * @return bool
	 */
	private function table_exists(): bool {
		global $wpdb;
		return Index::table() === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', Index::table() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Tests.
	}

	public function test_keeps_groups_unless_asked(): void {
		// A real DROP TABLE (it commits the test's transaction: no site is created here).
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$this->save( array( $this->group( 'Main', array( 'sites' => array( 1 ) ), array( 'sites' => array( 1 ) ) ) ) );
		set_transient( 'windrose_towlines_list_abc', array( 'html' => 'x' ), 60 );
		Uninstall::run();
		wp_cache_flush();
		$this->assertFalse( $this->table_exists() );
		$this->assertFalse( get_site_option( Index::DB_OPTION ) );
		$this->assertFalse( get_transient( 'windrose_towlines_list_abc' ) );
		$this->assertCount( 1, Groups::all() );

		Settings::set_delete_data( true );
		Uninstall::run();
		$this->assertSame( array(), Groups::all() );
		$this->assertFalse( get_site_option( Settings::OPTION ) );
	}
}
