<?php
/**
 * The network index follows the posts of shared sites, and the groups.
 *
 * @package Windrose\Towlines
 */

use Windrose\Towlines\Groups;
use Windrose\Towlines\Index;

/**
 * @covers \Windrose\Towlines\Index
 */
class IndexTest extends Towlines_TestCase {

	/**
	 * A shared site and a reader, with one group.
	 *
	 * @return array{0: int, 1: int} Shared site, group ID.
	 */
	private function shared_site(): array {
		$site  = $this->site( 'shared' );
		$saved = $this->save( array( $this->group( 'News', array( 'sites' => array( 1 ) ), array( 'sites' => array( $site ) ) ) ) );
		return array( $site, $saved[0]['id'] );
	}

	public function test_follows_publish_update_unpublish_trash_delete_and_password(): void {
		list( $site ) = $this->shared_site();
		$post         = $this->post( $site, array( 'post_status' => 'draft' ) );
		$this->assertNotContains( "$site:$post", $this->rows() );

		switch_to_blog( $site );
		wp_publish_post( $post );
		$this->assertContains( "$site:$post", $this->rows() );
		wp_update_post(
			array(
				'ID'            => $post,
				'post_password' => 'secret',
			)
		);
		$this->assertNotContains( "$site:$post", $this->rows(), 'Password-protected posts are never listed.' );
		wp_update_post(
			array(
				'ID'            => $post,
				'post_password' => '',
			)
		);
		$this->assertContains( "$site:$post", $this->rows() );
		wp_trash_post( $post );
		$this->assertNotContains( "$site:$post", $this->rows() );
		wp_untrash_post( $post );
		wp_publish_post( $post );
		$this->assertContains( "$site:$post", $this->rows() );
		wp_delete_post( $post, true );
		$this->assertNotContains( "$site:$post", $this->rows() );
		$private = self::factory()->post->create( array( 'post_status' => 'private' ) );
		$page    = self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_status' => 'publish',
			)
		);
		restore_current_blog();
		$this->assertNotContains( "$site:$private", $this->rows() );
		$this->assertNotContains( "$site:$page", $this->rows(), 'Only the group\'s post types.' );
	}

	public function test_sites_not_shared_are_never_indexed(): void {
		$this->shared_site();
		$other = $this->site( 'other' );
		$post  = $this->post( $other );
		$this->assertNotContains( "$other:$post", $this->rows() );
		$this->assertNotContains( '1:1', $this->rows(), 'The reader is not a shared site.' );
	}

	public function test_counters_bump_only_for_groups_reading_the_site(): void {
		list( $site, $news ) = $this->shared_site();
		$other               = $this->site( 'zone-b' );
		$saved               = $this->save(
			array(
				$this->saved_group( $news ),
				$this->group( 'Zone B', array( 'sites' => array( 1 ) ), array( 'sites' => array( $other ) ) ),
			)
		);
		$zone_b              = $saved[1]['id'];
		$before              = Index::counters();
		$this->post( $site );
		$after = Index::counters();
		$this->assertSame( $before[ $news ] + 1, $after[ $news ] );
		$this->assertSame( $before[ $zone_b ], $after[ $zone_b ] );
	}

	public function test_group_changes_add_and_remove_rows(): void {
		list( $site, $news ) = $this->shared_site();
		$post                = $this->post( $site );
		$page                = $this->post(
			$site,
			array( 'post_type' => 'page' )
		);
		$this->assertNotContains( "$site:$page", $this->rows() );

		$group               = $this->saved_group( $news );
		$group['post_types'] = array( 'page', 'post' );
		$this->save( array( $group ) );
		$this->assertContains( "$site:$page", $this->rows(), 'A new post type is filled.' );

		$group['post_types'] = array( 'page' );
		$this->save( array( $group ) );
		$this->assertNotContains( "$site:$post", $this->rows(), 'A post type no longer shared goes.' );

		$this->save( array() );
		$this->assertSame( array(), $this->rows(), 'No group, no rows.' );
	}

	public function test_deleting_a_site_removes_its_rows(): void {
		list( $site ) = $this->shared_site();
		$this->post( $site );
		$this->assertNotSame( array(), $this->rows() );
		wp_delete_site( $site );
		$this->assertSame( array(), $this->rows() );
	}

	public function test_rebuild_matches_the_posts_and_pages_are_ordered(): void {
		list( $site, $news )         = $this->shared_site();
		$second                      = $this->site( 'second' );
		$group                       = $this->saved_group( $news );
		$group['sources']['sites'][] = $second;
		$this->save( array( $group ) );
		$old = $this->post( $site, array( 'post_date' => '2020-01-01 10:00:00' ) );
		$new = $this->post( $second, array( 'post_date' => current_time( 'mysql' ) ) );
		Index::rebuild();
		Index::fill_queued( 0 );
		foreach ( Index::compare() as $row ) {
			$this->assertSame( $row['live'], $row['indexed'] );
		}
		$live = array_sum( array_column( Index::compare(), 'live' ) );
		$page = Index::page( array( 'post' => array( $site, $second ) ), 'date', 'DESC', 0, 2 );
		$this->assertSame( $live, $page['total'] );
		$this->assertSame(
			array(
				'site' => $second,
				'post' => $new,
			),
			$page['rows'][0]
		);
		$last = Index::page( array( 'post' => array( $site, $second ) ), 'date', 'DESC', $live - 1, 2 );
		$this->assertSame(
			array(
				array(
					'site' => $site,
					'post' => $old,
				),
			),
			$last['rows']
		);
	}

	public function test_fill_runs_in_batches(): void {
		$sites = array();
		for ( $i = 0; $i < 3; $i++ ) {
			$sites[] = $this->site( "batch-$i" );
			$this->post( end( $sites ) );
		}
		Groups::save( array( $this->group( 'Batch', array( 'sites' => array( 1 ) ), array( 'sites' => $sites ) ) ) );
		Index::resync();
		$this->assertSame( 3, Index::queued() );
		$this->assertSame( 2, Index::fill_queued( 2 ) );
		$this->assertSame( 1, Index::queued() );
		$this->assertNotFalse( wp_next_scheduled( Index::FILL_EVENT ), 'The rest waits for the next WP-Cron run.' );
		Index::fill_queued();
		$this->assertSame( 0, Index::queued() );
		$this->assertCount( array_sum( array_column( Index::compare(), 'live' ) ), $this->rows() );
		$this->assertGreaterThanOrEqual( 3, count( $this->rows() ) );
	}

	public function test_jobs_are_scheduled_on_the_main_site_even_while_a_site_is_deleted(): void {
		$site = self::factory()->blog->create();
		switch_to_blog( $site );
		Index::schedule_resync();
		$this->assertFalse( wp_next_scheduled( Index::RESYNC_EVENT ), 'Nothing on the site being deleted.' );
		restore_current_blog();
		$this->assertNotFalse( wp_next_scheduled( Index::RESYNC_EVENT ) );
		wp_clear_scheduled_hook( Index::RESYNC_EVENT );

		// As Network Admin's delete does (wpmu_delete_blog()): switched to the site first.
		switch_to_blog( $site );
		wp_delete_site( $site );
		restore_current_blog();
		$this->assertNotFalse( wp_next_scheduled( Index::RESYNC_EVENT ), 'Deleting a site resyncs from the main site.' );
		wp_clear_scheduled_hook( Index::RESYNC_EVENT );
	}
}
