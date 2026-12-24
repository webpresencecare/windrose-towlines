<?php
/**
 * RSS feeds of reading groups on their reading sites.
 *
 * @package Windrose\Towlines
 */

use Windrose\Towlines\Feed;
use Windrose\Towlines\Groups;
use Windrose\Towlines\Index;

/**
 * @covers \Windrose\Towlines\Feed
 */
class FeedTest extends Towlines_TestCase {

	public function tear_down(): void {
		unset( $GLOBALS['wp']->query_vars['feed'], $GLOBALS['wp']->query_vars[ Feed::QUERY_VAR ] );
		parent::tear_down();
	}

	/**
	 * The main site reading /ffr/ and /far/, the feed on; a zone not read; posts of every kind.
	 *
	 * @param bool $feed Feed setting.
	 * @return array<string, int>
	 */
	private function network( bool $feed = true ): array {
		$fr   = $this->site( 'ffr', 'fr_FR' );
		$ar   = $this->site( 'far', 'ar' );
		$zone = $this->site( 'fzone' );
		foreach ( array( $fr, $ar, $zone ) as $site ) {
			switch_to_blog( $site );
			wp_delete_post( 1, true );
			restore_current_blog();
		}
		$group = array_merge( $this->group( 'Languages', array( 'sites' => array( 1 ) ), array( 'sites' => array( $fr, $ar ) ) ), array( 'feed' => $feed ) );
		$saved = $this->save( array( $group ) );
		$this->post(
			$fr,
			array(
				'post_title'   => 'Bonjour & <b>bienvenue</b>',
				'post_excerpt' => 'Un résumé ]]> court',
				'post_content' => '<p>Full content that stays on its site</p>',
				'post_date'    => '2026-01-03 10:00:00',
				'tags_input'   => array( 'Fête' ),
			)
		);
		$this->post(
			$ar,
			array(
				'post_title' => 'مرحبا',
				'post_date'  => '2026-01-02 10:00:00',
			)
		);
		$this->post(
			$fr,
			array(
				'post_title'  => 'Brouillon',
				'post_status' => 'draft',
			)
		);
		$this->post(
			$fr,
			array(
				'post_title'    => 'Secret',
				'post_password' => 'pass',
			)
		);
		$this->post( $zone, array( 'post_title' => 'Zone news' ) );
		return array(
			'fr'    => $fr,
			'ar'    => $ar,
			'zone'  => $zone,
			'group' => $saved[0]['id'],
		);
	}

	/**
	 * The group as Feed::group() gives it on the main site.
	 *
	 * @param int $id Group ID.
	 * @return array{id: int, label: string, post_types: list<string>}
	 */
	private function feed_group( int $id ): array {
		$group = Feed::group( $id );
		$this->assertIsArray( $group );
		return $group;
	}

	public function test_the_feed_lists_the_newest_public_posts_with_excerpts_only(): void {
		$n   = $this->network();
		$xml = Feed::xml( $this->feed_group( $n['group'] ) );
		$this->assertFalse( ms_is_switched() );

		$doc = new DOMDocument();
		$this->assertTrue( $doc->loadXML( $xml ), 'Well-formed XML.' );
		$rss = simplexml_load_string( $xml );
		$this->assertInstanceOf( SimpleXMLElement::class, $rss );
		$this->assertSame( '2.0', (string) $rss['version'] );
		$this->assertStringContainsString( 'Languages', (string) $rss->channel->title );

		$titles = array();
		foreach ( $rss->channel->item as $item ) {
			$titles[] = html_entity_decode( (string) $item->title, ENT_QUOTES | ENT_XML1, 'UTF-8' );
		}
		$this->assertSame( array( 'Bonjour & bienvenue', 'مرحبا' ), $titles, 'Newest first; drafts, password-protected posts and sites not read are left out.' );

		$first = $rss->channel->item[0];
		$dc    = $first->children( 'http://purl.org/dc/elements/1.1/' );
		$this->assertSame( 'fr-FR', (string) $dc->language );
		$this->assertStringStartsWith( get_home_url( $n['fr'] ), (string) $first->link, 'The link opens the post on its own site.' );
		$this->assertSame( 'Un résumé ]]> court', html_entity_decode( trim( (string) $first->description ), ENT_QUOTES | ENT_XML1, 'UTF-8' ), 'The excerpt, whole.' );
		$this->assertStringNotContainsString( 'Full content', $xml, 'Never the full content.' );
		$categories = array();
		foreach ( $first->category as $category ) {
			$categories[] = (string) $category;
		}
		$this->assertContains( 'Fête', $categories, 'Categories and tags of the post on its site.' );
		$this->assertSame( 'Sat, 03 Jan 2026 10:00:00 +0000', (string) $first->pubDate ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- An RSS element.
		$this->assertSame( 'ar', (string) $rss->channel->item[1]->children( 'http://purl.org/dc/elements/1.1/' )->language );
	}

	public function test_items_follow_the_sites_feed_setting_and_the_cache_follows_the_group(): void {
		global $wpdb;
		$n = $this->network();
		update_option( 'posts_per_rss', 1 );
		$group = $this->feed_group( $n['group'] );
		$this->assertSame( 1, substr_count( Feed::xml( $group ), '<item>' ), 'As many items as "Syndication feeds show the most recent".' );

		update_option( 'posts_per_rss', 10 );
		Feed::xml( $group );
		$queries = $wpdb->num_queries;
		$again   = Feed::xml( $group );
		$this->assertLessThan( 8, $wpdb->num_queries - $queries, 'The second request reads the kept feed.' );
		$this->assertStringNotContainsString( 'Nouveau', $again );
		$this->post(
			$n['ar'],
			array(
				'post_title' => 'Nouveau',
				'post_date'  => '2026-02-01 10:00:00',
			)
		);
		$this->assertStringContainsString( 'Nouveau', Feed::xml( $group ), 'A new post on a read site rebuilds the feed.' );
	}

	public function test_only_reading_sites_of_groups_with_the_feed_on_offer_it(): void {
		$n = $this->network( false );
		$this->assertNull( Feed::group( $n['group'] ), 'Feed setting off.' );
		$saved         = $this->saved_group( $n['group'] );
		$saved['feed'] = true;
		$this->save( array( $saved ) );
		$this->assertNotNull( Feed::group( $n['group'] ) );
		switch_to_blog( $n['zone'] );
		$this->assertNull( Feed::group( $n['group'] ), 'Not a reading site.' );
		restore_current_blog();

		$GLOBALS['wp']->query_vars['feed']            = Feed::FEED;
		$GLOBALS['wp']->query_vars[ Feed::QUERY_VAR ] = '999';
		$this->expectException( WPDieException::class );
		Feed::render();
	}

	public function test_the_address_routes_to_the_feed_and_core_sends_its_dates(): void {
		$n = $this->network();
		$this->set_permalink_structure( '/%postname%/' );
		$url = Feed::url( $n['group'] );
		$this->assertSame( home_url( '/feed/towlines/' . $n['group'] . '/' ), $url );
		$this->assertArrayHasKey( Feed::RULE, (array) get_option( 'rewrite_rules' ) );

		$this->go_to( $url );
		$this->assertTrue( is_feed() );
		$this->assertSame( $n['group'], Feed::requested()['id'] ?? 0 );
		$this->assertSame( 'application/rss+xml', feed_content_type( Feed::FEED ) );
		$newest = Index::last_modified( array( 'post' => array( $n['fr'], $n['ar'] ) ) );
		$this->assertNotSame( '', $newest );
		$this->assertSame( $newest, get_lastpostmodified( 'GMT' ), 'Last-Modified and ETag from the group\'s posts.' );

		ob_start();
		Feed::render();
		$this->assertStringContainsString( '<rss version="2.0"', (string) ob_get_clean() );

		$this->set_permalink_structure( '' );
		$this->assertSame( add_query_arg( array( 'feed' => 'towlines', Feed::QUERY_VAR => $n['group'] ), home_url( '/' ) ), Feed::url( $n['group'] ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- One line.
	}

	public function test_a_site_whose_rules_miss_the_feed_gets_them_rebuilt(): void {
		$this->set_permalink_structure( '/%postname%/' );
		$rules = (array) get_option( 'rewrite_rules' );
		unset( $rules[ Feed::RULE ] );
		update_option( 'rewrite_rules', $rules );
		Feed::check_rules();
		$this->assertArrayHasKey( Feed::RULE, (array) get_option( 'rewrite_rules' ) );
		$this->set_permalink_structure( '' );
	}
}
