<?php
/**
 * Terms in the index, and taxonomy filters of a network list matched by slug on every site.
 *
 * @package Windrose\Towlines
 */

use Windrose\Towlines\Groups;
use Windrose\Towlines\Index;
use Windrose\Towlines\Loop;

/**
 * @covers \Windrose\Towlines\Index
 * @covers \Windrose\Towlines\Loop
 */
class TermsTest extends Towlines_TestCase {

	/**
	 * A shared site read by the main site.
	 *
	 * @return array{0: int, 1: int} Shared site, group ID.
	 */
	private function shared_site(): array {
		$site  = $this->site( 'terms' );
		$saved = $this->save( array( $this->group( 'News', array( 'sites' => array( 1 ) ), array( 'sites' => array( $site ) ) ) ) );
		return array( $site, $saved[0]['id'] );
	}

	public function test_terms_follow_the_post_its_terms_their_slugs_and_their_deletion(): void {
		list( $site ) = $this->shared_site();
		$news         = $this->term( $site, 'News' );
		$post         = $this->post(
			$site,
			array(
				'post_category' => array( $news ),
				'tags_input'    => array( 'Plugins' ),
			)
		);
		$this->assertStringContainsString( ' category:news ', (string) $this->terms_of( $site, $post ) );
		$this->assertStringContainsString( ' post_tag:plugins ', (string) $this->terms_of( $site, $post ) );

		switch_to_blog( $site );
		wp_remove_object_terms( $post, 'plugins', 'post_tag' );
		restore_current_blog();
		$this->assertStringNotContainsString( 'post_tag:plugins', (string) $this->terms_of( $site, $post ), 'A removed tag goes.' );

		switch_to_blog( $site );
		wp_set_post_tags( $post, array( 'Événements' ), true );
		wp_update_term( $news, 'category', array( 'slug' => 'actualites' ) );
		restore_current_blog();
		$terms = (string) $this->terms_of( $site, $post );
		$this->assertStringContainsString( ' category:actualites ', $terms, 'A slug edit follows.' );
		$this->assertStringNotContainsString( 'category:news', $terms );
		$this->assertStringContainsString( ' post_tag:' . sanitize_title( 'Événements' ) . ' ', $terms, 'Slugs as WordPress stores them.' );

		switch_to_blog( $site );
		wp_delete_term( $news, 'category' );
		restore_current_blog();
		$this->assertStringNotContainsString( 'category:actualites', (string) $this->terms_of( $site, $post ), 'A deleted term goes.' );
	}

	public function test_counters_bump_when_terms_change_and_menus_are_left_out(): void {
		list( $site, $group ) = $this->shared_site();
		$post                 = $this->post( $site );
		$before               = Index::counters()[ $group ];
		switch_to_blog( $site );
		wp_set_post_tags( $post, array( 'Sport' ), true );
		restore_current_blog();
		$this->assertGreaterThan( $before, Index::counters()[ $group ], 'Lists reading the site are rebuilt.' );

		switch_to_blog( $site );
		$menu = wp_create_nav_menu( 'Main' );
		wp_update_nav_menu_item( (int) $menu, 0, array( 'menu-item-title' => 'Home' ) );
		restore_current_blog();
		$this->assertStringNotContainsString( 'nav_menu', (string) $this->terms_of( $site, $post ) );
	}

	public function test_fill_and_the_upgrade_from_the_first_schema_write_the_terms(): void {
		global $wpdb;
		list( $site ) = $this->shared_site();
		$news         = $this->term( $site, 'News' );
		$post         = $this->post( $site, array( 'post_category' => array( $news ) ) );
		Index::rebuild();
		Index::fill_queued( 0 );
		$this->assertStringContainsString( ' category:news ', (string) $this->terms_of( $site, $post ), 'The fill writes the terms.' );

		// A table of schema 1: rows without terms.
		$wpdb->query( 'UPDATE ' . Index::table() . " SET terms = ''" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Tests.
		update_site_option( Index::DB_OPTION, '1' );
		$this->assertFalse( Index::ready() );
		delete_site_transient( Index::UPGRADE_LOCK );
		Index::maybe_install(); // A visitor's request: upgrades an installed table.
		$this->assertTrue( Index::ready() );
		$this->assertContains( 'terms', $wpdb->get_col( 'SHOW COLUMNS FROM ' . Index::table() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Tests.
		$this->assertGreaterThanOrEqual( 1, Index::queued(), 'Every shared site is filled again.' );
		Index::fill_queued( 0 );
		$this->assertStringContainsString( ' category:news ', (string) $this->terms_of( $site, $post ) );
	}

	public function test_a_first_install_waits_for_network_admin(): void {
		delete_site_option( Index::DB_OPTION );
		Index::maybe_install();
		$this->assertFalse( get_site_option( Index::DB_OPTION ), 'Never created by a visitor.' );
		update_site_option( Index::DB_OPTION, Index::DB_VERSION );
	}

	public function test_terms_sql(): void {
		$in = static fn( string $taxonomy, string $operator, array $slugs ): array => array(
			'taxonomy' => $taxonomy,
			'operator' => $operator,
			'slugs'    => $slugs,
		);
		$this->assertSame( '', Index::terms_sql( array() ) );
		$this->assertSame(
			"((terms LIKE '% category:news %' OR terms LIKE '% category:sport %'))",
			$this->plain(
				Index::terms_sql(
					array(
						array(
							'relation' => 'AND',
							'clauses'  => array( $in( 'category', 'IN', array( 'news', 'sport' ) ) ),
						),
					)
				)
			)
		);
		$this->assertSame(
			'(0 = 1)',
			Index::terms_sql(
				array(
					array(
						'relation' => 'AND',
						'clauses'  => array( $in( 'category', 'IN', array() ) ),
					),
				)
			),
			'IN without a known term: nothing matches, as WP_Tax_Query.'
		);
		$this->assertSame(
			"((terms LIKE '% post\\\\_tag:a %'))",
			$this->plain(
				Index::terms_sql(
					array(
						array(
							'relation' => 'OR',
							'clauses'  => array( $in( 'category', 'NOT IN', array() ), $in( 'post_tag', 'IN', array( 'a' ) ) ),
						),
					)
				)
			),
			'A clause without a condition is left out of an OR group, as WP_Tax_Query does.'
		);
		$this->assertSame(
			"(terms LIKE '% genre:%' AND NOT terms LIKE '% post\\\\_tag:%')",
			$this->plain(
				Index::terms_sql(
					array(
						array(
							'relation' => 'AND',
							'clauses'  => array( $in( 'genre', 'EXISTS', array() ), $in( 'post_tag', 'NOT EXISTS', array() ), $in( 'category', 'BOGUS', array( 'x' ) ) ),
						),
					)
				)
			)
		);
		$this->assertStringContainsString( 'post\\\\_tag:50\\\\%', $this->plain( Index::terms_sql( array( array( 'relation' => 'AND', 'clauses' => array( $in( 'post_tag', 'IN', array( '50%' ) ) ) ) ) ) ), 'LIKE wildcards in a slug are escaped.' ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- One line.
	}

	/**
	 * SQL with wpdb's placeholder escape for % turned back.
	 *
	 * @param string $sql SQL.
	 * @return string
	 */
	private function plain( string $sql ): string {
		global $wpdb;
		return $wpdb->remove_placeholder_escape( $sql );
	}

	/**
	 * Query Loop markup as Advanced Query Loop saves it, reading a group.
	 *
	 * @param int                  $group Group ID.
	 * @param array<string, mixed> $query More query settings.
	 * @return string
	 */
	private function markup( int $group, array $query ): string {
		$attributes = array(
			'queryId'   => 9,
			'query'     => array_merge(
				array(
					'perPage'       => 10,
					'postType'      => 'post',
					'order'         => 'desc',
					'orderBy'       => 'date',
					'inherit'       => false,
					Loop::QUERY_KEY => array( 'groups' => array( $group ) ),
				),
				$query
			),
			'namespace' => 'advanced-query-loop',
		);
		return '<!-- wp:query ' . wp_json_encode( $attributes ) . ' --><div class="wp-block-query">'
			. '<!-- wp:post-template --><!-- wp:post-title /--><!-- /wp:post-template -->'
			. '<!-- wp:query-no-results --><!-- wp:paragraph --><p>Nothing here</p><!-- /wp:paragraph --><!-- /wp:query-no-results -->'
			. '</div><!-- /wp:query -->';
	}

	/**
	 * Titles a list shows, in order.
	 *
	 * @param string $html Rendered list.
	 * @return list<string>
	 */
	private function titles( string $html ): array {
		$titles = array();
		foreach ( \Dom\HTMLDocument::createFromString( '<!DOCTYPE html><body>' . $html, LIBXML_NOERROR )->querySelectorAll( '.wp-block-post-title' ) as $title ) {
			$titles[] = trim( (string) $title->textContent ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- A DOM property.
		}
		sort( $titles );
		return $titles;
	}

	/**
	 * Two language sites with categories, the main site reading them, and the same categories on the main site.
	 *
	 * @return array<string, int>
	 */
	private function network(): array {
		$fr = $this->site( 'tfr', 'fr_FR' );
		$ar = $this->site( 'tar', 'ar' );
		foreach ( array( $fr, $ar ) as $site ) {
			switch_to_blog( $site );
			wp_delete_post( 1, true );
			restore_current_blog();
		}
		$saved  = $this->save( array( $this->group( 'Languages', array( 'sites' => array( 1 ) ), array( 'sites' => array( $fr, $ar ) ) ) ) );
		$news   = $this->term( $fr, 'Actualités' );
		$world  = $this->term( $fr, 'Monde' );
		$europe = $this->term( $fr, 'Europe', 'category', $world );
		$this->post(
			$fr,
			array(
				'post_title'    => 'Bonjour',
				'post_category' => array( $news ),
			)
		);
		$this->post(
			$fr,
			array(
				'post_title'    => 'Both',
				'post_category' => array( $news ),
				'tags_input'    => array( 'Sport' ),
			)
		);
		$this->post(
			$fr,
			array(
				'post_title'    => 'Paris',
				'post_category' => array( $europe ),
			)
		);
		$this->post(
			$ar,
			array(
				'post_title' => 'Sport AR',
				'tags_input' => array( 'Sport' ),
			)
		);

		// The main site's own terms, with the same slugs (other names: matching is by slug).
		$news       = $this->term( 1, 'News' );
		$main_world = $this->term( 1, 'World' );
		switch_to_blog( 1 );
		wp_update_term( $news, 'category', array( 'slug' => sanitize_title( 'Actualités' ) ) );
		wp_update_term( $main_world, 'category', array( 'slug' => 'monde' ) );
		$main_europe = wp_insert_term( 'Europe', 'category', array( 'parent' => $main_world ) );
		$sport_tag   = wp_insert_term( 'Sport', 'post_tag' );
		restore_current_blog();
		return array(
			'group'  => $saved[0]['id'],
			'news'   => $news,
			'world'  => $main_world,
			'europe' => (int) $main_europe['term_id'],
			'sport'  => (int) $sport_tag['term_id'],
		);
	}

	public function test_the_query_loops_own_filters_match_by_slug_on_every_site(): void {
		$n = $this->network();
		$this->assertSame( array( 'Bonjour', 'Both' ), $this->titles( do_blocks( $this->markup( $n['group'], array( 'taxQuery' => array( 'category' => array( $n['news'] ) ) ) ) ) ), 'Old format: include.' );
		$this->assertSame(
			array( 'Paris', 'Sport AR' ),
			$this->titles(
				do_blocks(
					$this->markup(
						$n['group'],
						array(
							'taxQuery' => array(
								'include' => array(),
								'exclude' => array( 'category' => array( $n['news'] ) ),
							),
						)
					)
				)
			),
			'New format: exclude.'
		);
		$this->assertSame(
			array( 'Both' ),
			$this->titles(
				do_blocks(
					$this->markup(
						$n['group'],
						array(
							'taxQuery' => array(
								'include' => array(
									'category' => array( $n['news'] ),
									'post_tag' => array( $n['sport'] ),
								),
							),
						)
					)
				)
			),
			'Two taxonomies: both must match.'
		);
	}

	public function test_advanced_query_loop_filters_match_by_slug_on_every_site(): void {
		$n     = $this->network();
		$query = static fn( string $relation, array ...$clauses ): array => array(
			'tax_query' => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query -- A block attribute, read by the index.
				'relation' => $relation,
				'queries'  => array_map(
					static fn( array $clause, int $i ): array => array_merge(
						array(
							'id'               => 'q' . $i,
							'operator'         => 'IN',
							'include_children' => false,
						),
						$clause
					),
					$clauses,
					array_keys( $clauses )
				),
			),
		);
		$list  = fn( array $settings ): array => $this->titles( do_blocks( $this->markup( $n['group'], $settings ) ) );

		$this->assertSame(
			array( 'Bonjour', 'Both' ),
			$list(
				$query(
					'AND',
					array(
						'taxonomy' => 'category',
						'terms'    => array( 'News' ),
					)
				)
			),
			'IN, by the reading site\'s term names.'
		);
		$this->assertSame(
			array( 'Paris', 'Sport AR' ),
			$list(
				$query(
					'AND',
					array(
						'taxonomy' => 'category',
						'terms'    => array( 'News' ),
						'operator' => 'NOT IN',
					)
				)
			)
		);
		$this->assertSame(
			array( 'Both', 'Sport AR' ),
			$list(
				$query(
					'AND',
					array(
						'taxonomy' => 'post_tag',
						'terms'    => array( 'Sport' ),
						'operator' => 'AND',
					)
				)
			)
		);
		$this->assertSame(
			array( 'Bonjour', 'Both', 'Sport AR' ),
			$list(
				$query(
					'OR',
					array(
						'taxonomy' => 'category',
						'terms'    => array( 'News' ),
					),
					array(
						'taxonomy' => 'post_tag',
						'terms'    => array( 'Sport' ),
					)
				)
			),
			'OR between clauses.'
		);
		$this->assertSame(
			array( 'Both' ),
			$list(
				$query(
					'AND',
					array(
						'taxonomy' => 'category',
						'terms'    => array( 'News' ),
					),
					array(
						'taxonomy' => 'post_tag',
						'terms'    => array( 'Sport' ),
					)
				)
			)
		);
		$this->assertSame( array(), $list( $query( 'AND', array( 'taxonomy' => 'category', 'terms' => array( 'World' ) ) ) ), 'Without children: Paris is in Europe only.' ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- One line.
		$this->assertSame(
			array( 'Paris' ),
			$list(
				$query(
					'AND',
					array(
						'taxonomy'         => 'category',
						'terms'            => array( 'World' ),
						'include_children' => true,
					)
				)
			),
			'With children: the reading site\'s child terms, by slug.'
		);
		$this->assertStringContainsString( 'Nothing here', do_blocks( $this->markup( $n['group'], $query( 'AND', array( 'taxonomy' => 'category', 'terms' => array( 'Unknown' ) ) ) ) ), 'A term this site does not have: nothing, as WP_Tax_Query.' ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- One line.
		$this->assertSame(
			array( 'Bonjour', 'Both' ),
			$list(
				array_merge(
					array( 'taxQuery' => array( 'post_tag' => array( $n['sport'] ) ) ),
					$query(
						'AND',
						array(
							'taxonomy' => 'category',
							'terms'    => array( 'News' ),
						)
					)
				)
			),
			'Advanced Query Loop\'s filter replaces the Query Loop\'s, as on this site\'s posts.'
		);
	}

	public function test_a_placeholder_of_advanced_query_loop_is_a_term_this_site_does_not_have(): void {
		$clause = static fn( string $operator ): array => array(
			'tax_query' => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query -- A block attribute, read by the index.
				'queries' => array(
					array(
						'taxonomy' => 'category',
						'terms'    => array( '{aql:current_term_id}' ),
						'operator' => $operator,
					),
				),
			),
		);
		$this->assertSame( '(0 = 1)', Index::terms_sql( Loop::term_filter( $clause( 'IN' ) ) ), 'Not resolved: nothing matches.' );
		$this->assertSame( '', Index::terms_sql( Loop::term_filter( $clause( 'NOT IN' ) ) ), 'Not resolved: no condition.' );
	}

	public function test_the_total_and_pagination_count_the_filtered_list(): void {
		$n         = $this->network();
		$settings  = array(
			'perPage'  => 1,
			'taxQuery' => array( 'category' => array( $n['news'] ) ),
		);
		$selection = Loop::select(
			array_merge(
				array(
					'postType'      => 'post',
					Loop::QUERY_KEY => array( 'groups' => array( $n['group'] ) ),
				),
				$settings
			),
			1
		);
		$this->assertSame( 2, $selection['total'] );
		$this->assertCount( 1, $selection['rows'] );
		Groups::forget();
	}
}
