<?php
/**
 * On a single site (no multisite): nothing runs. Run with phpunit-single.xml.dist.
 *
 * @package Windrose\Towlines
 */

use Windrose\Towlines\Feed;
use Windrose\Towlines\Loop;

/**
 * @coversNothing
 */
class SingleSiteTest extends WP_UnitTestCase {

	public function test_nothing_runs_on_a_single_site(): void {
		$this->assertFalse( is_multisite() );
		$this->assertFalse( has_filter( 'posts_pre_query', array( Loop::class, 'pre_query' ) ) );
		$this->assertArrayNotHasKey( '/windrose-towlines/v1/groups', rest_get_server()->get_routes() );
		$this->assertFalse( has_action( 'init', array( Feed::class, 'register' ) ), 'No feed on a single site.' );
	}
}
