<?php
/**
 * The front end: a Query Loop with Windrose Towlines' settings lists the posts of the sites it may read.
 *
 * @package Windrose\Towlines
 */

use Windrose\Towlines\Groups;
use Windrose\Towlines\Loop;

/**
 * @covers \Windrose\Towlines\Loop
 */
class LoopTest extends Towlines_TestCase {

	/**
	 * Query Loop markup as Advanced Query Loop saves it, with the network settings.
	 *
	 * @param list<int>            $groups Group IDs.
	 * @param array<string, mixed> $query  More query settings.
	 * @return string
	 */
	private function markup( array $groups, array $query = array() ): string {
		$attributes = array(
			'queryId'   => 7,
			'query'     => array_merge(
				array(
					'perPage'         => 2,
					'postType'        => 'post',
					'order'           => 'desc',
					'orderBy'         => 'date',
					'inherit'         => false,
					'exclude_current' => 1,
					Loop::QUERY_KEY   => array( 'groups' => $groups ),
				),
				$query
			),
			'namespace' => 'advanced-query-loop',
		);
		return '<!-- wp:query ' . wp_json_encode( $attributes ) . ' --><div class="wp-block-query">'
			. '<!-- wp:post-template --><!-- wp:post-title {"isLink":true} /--><!-- /wp:post-template -->'
			. '<!-- wp:query-pagination --><!-- wp:query-pagination-next /--><!-- /wp:query-pagination -->'
			. '<!-- wp:query-no-results --><!-- wp:paragraph --><p>Nothing here</p><!-- /wp:paragraph --><!-- /wp:query-no-results -->'
			. '</div><!-- /wp:query -->';
	}

	/**
	 * A global site reading two language sites, plus a zone it may not read.
	 *
	 * @return array<string, int>
	 */
	private function network(): array {
		$fr     = $this->site( 'fr', 'fr_FR' );
		$ar     = $this->site( 'ar', 'ar' );
		$zone   = $this->site( 'zone' );
		$branch = $this->site( 'branch' );
		foreach ( array( $fr, $ar, $branch ) as $site ) {
			switch_to_blog( $site );
			wp_delete_post( 1, true );
			restore_current_blog();
		}
		$saved = $this->save(
			array(
				$this->group( 'Languages', array( 'sites' => array( 1 ) ), array( 'sites' => array( $fr, $ar ) ) ),
				$this->group( 'Zone', array( 'sites' => array( $zone ) ), array( 'sites' => array( $branch ) ) ),
			)
		);
		return array(
			'fr'        => $fr,
			'ar'        => $ar,
			'zone'      => $zone,
			'branch'    => $branch,
			'languages' => $saved[0]['id'],
			'zone_id'   => $saved[1]['id'],
		);
	}

	public function test_lists_the_newest_posts_of_the_read_sites_with_their_language(): void {
		$n = $this->network();
		$this->post(
			$n['fr'],
			array(
				'post_title' => 'Bonjour',
				'post_date'  => '2026-01-03 10:00:00',
			)
		);
		$this->post(
			$n['ar'],
			array(
				'post_title' => 'مرحبا',
				'post_date'  => '2026-01-02 10:00:00',
			)
		);
		$this->post(
			$n['fr'],
			array(
				'post_title' => 'Ancien',
				'post_date'  => '2025-01-01 10:00:00',
			)
		);
		$this->post(
			$n['fr'],
			array(
				'post_title'  => 'Brouillon',
				'post_status' => 'draft',
			)
		);
		$this->post( $n['branch'], array( 'post_title' => 'Branch news' ) );

		$html = do_blocks( $this->markup( array( $n['languages'], $n['zone_id'] ) ) );
		$this->assertFalse( ms_is_switched() );
		$this->assertSame( 1, get_current_blog_id() );
		$this->assertStringContainsString( 'Bonjour', $html );
		$this->assertStringContainsString( 'مرحبا', $html );
		$this->assertLessThan( strpos( $html, 'مرحبا' ), strpos( $html, 'Bonjour' ), 'Newest first.' );
		$this->assertStringNotContainsString( 'Ancien', $html, 'Two per page.' );
		$this->assertStringNotContainsString( 'Brouillon', $html );
		$this->assertStringNotContainsString( 'Branch news', $html, 'The global site may not read the zone.' );
		$this->assertStringNotContainsString( 'Nothing here', $html );

		$p     = new WP_HTML_Tag_Processor( $html );
		$langs = array();
		while ( $p->next_tag( 'LI' ) ) {
			$langs[] = $p->get_attribute( 'lang' ) . '/' . $p->get_attribute( 'dir' );
		}
		$this->assertSame( array( 'fr-FR/ltr', 'ar/rtl' ), $langs );
		$this->assertStringContainsString( 'hreflang="fr-FR"', $html );
		$this->assertStringContainsString( get_home_url( $n['fr'] ), $html, 'Links open the post on its own site.' );
		$this->assertStringContainsString( 'query-7-page=2', $html, 'Pagination counts the network list (3 posts, 2 per page).' );
	}

	public function test_a_zone_main_site_reads_only_its_zone(): void {
		$n = $this->network();
		$this->post( $n['branch'], array( 'post_title' => 'Branch news' ) );
		$this->post( $n['fr'], array( 'post_title' => 'Bonjour' ) );
		switch_to_blog( $n['zone'] );
		$html = do_blocks( $this->markup( array( $n['languages'], $n['zone_id'] ) ) );
		restore_current_blog();
		$this->assertStringContainsString( 'Branch news', $html );
		$this->assertStringNotContainsString( 'Bonjour', $html, 'Choosing a group it may not read changes nothing.' );
		$this->assertStringNotContainsString( ' lang=', $html, 'Same language as the reading site: no lang attribute.' );
	}

	public function test_no_results_and_untouched_query_loops(): void {
		$n    = $this->network();
		$html = do_blocks( $this->markup( array( $n['languages'] ) ) );
		$this->assertStringContainsString( 'Nothing here', $html, 'An empty network list shows No Results.' );

		$this->post( 1, array( 'post_title' => 'Local post' ) );
		$plain = str_replace( '"' . Loop::QUERY_KEY . '"', '"other"', $this->markup( array( $n['languages'] ) ) );
		$this->assertStringContainsString( 'Local post', do_blocks( $plain ), 'Other Query Loops are rendered by core.' );
	}

	public function test_narrowing_to_some_sites_and_unshared_post_types(): void {
		$n = $this->network();
		$this->post( $n['fr'], array( 'post_title' => 'Bonjour' ) );
		$this->post( $n['ar'], array( 'post_title' => 'مرحبا' ) );
		$html = do_blocks(
			$this->markup(
				array( $n['languages'] ),
				array(
					Loop::QUERY_KEY => array(
						'groups' => array( $n['languages'] ),
						'sites'  => array( $n['ar'] ),
					),
				)
			)
		);
		$this->assertStringContainsString( 'مرحبا', $html );
		$this->assertStringNotContainsString( 'Bonjour', $html );

		$pages = do_blocks( $this->markup( array( $n['languages'] ), array( 'postType' => 'page' ) ) );
		$this->assertStringContainsString( 'Nothing here', $pages, 'Pages are not shared by the group.' );
	}

	public function test_archived_sites_are_left_out(): void {
		$n = $this->network();
		$this->post( $n['fr'], array( 'post_title' => 'Bonjour' ) );
		update_blog_status( $n['fr'], 'archived', '1' );
		Groups::forget();
		$this->assertStringNotContainsString( 'Bonjour', do_blocks( $this->markup( array( $n['languages'] ) ) ) );
		update_blog_status( $n['fr'], 'archived', '0' );
		Groups::forget();
		$this->assertStringContainsString( 'Bonjour', do_blocks( $this->markup( array( $n['languages'] ) ) ), 'Back when the site is.' );
	}

	public function test_cached_for_visitors_and_rebuilt_after_a_change(): void {
		global $wpdb;
		$n = $this->network();
		$this->post( $n['fr'], array( 'post_title' => 'Bonjour' ) );
		wp_set_current_user( 0 );
		$markup = $this->markup( array( $n['languages'] ) );
		do_blocks( $markup );
		$queries = $wpdb->num_queries;
		$again   = do_blocks( $markup );
		$this->assertStringContainsString( 'Bonjour', $again );
		$this->assertLessThan( 12, $wpdb->num_queries - $queries, 'The second render reads the cached list.' );

		$this->post( $n['fr'], array( 'post_title' => 'Nouveau' ) );
		$this->assertStringContainsString( 'Nouveau', do_blocks( $markup ), 'A new post on a read site rebuilds the list.' );
	}

	public function test_languages_and_directions(): void {
		$this->assertSame( 'en-US', Loop::language( '' ) );
		$this->assertSame( 'fr-FR', Loop::language( 'fr_FR' ) );
		$this->assertSame( 'de-DE', Loop::language( 'de_DE_formal' ) );
		$this->assertTrue( Loop::is_rtl( 'ar' ) );
		$this->assertTrue( Loop::is_rtl( 'he-IL' ) );
		$this->assertFalse( Loop::is_rtl( 'fr-FR' ) );
	}
}
