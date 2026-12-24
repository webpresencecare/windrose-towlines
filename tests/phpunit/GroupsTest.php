<?php
/**
 * Reading groups: checks, members, groups of groups, who reads whom.
 *
 * @package Windrose\Towlines
 */

use Windrose\Towlines\Groups;
use Windrose\Towlines\Index;

/**
 * @covers \Windrose\Towlines\Groups
 */
class GroupsTest extends Towlines_TestCase {

	public function test_zones_headquarters_and_label_with_genres(): void {
		$hq     = $this->site( 'hq' );
		$a      = $this->site( 'zone-a' );
		$a1     = $this->site( 'branch-a1' );
		$b      = $this->site( 'zone-b' );
		$b1     = $this->site( 'branch-b1' );
		$saved  = $this->save(
			array(
				$this->group( 'Zone A', array( 'sites' => array( $a, $hq ) ), array( 'sites' => array( $a1 ) ) ),
				$this->group( 'Zone B', array( 'sites' => array( $b ) ), array( 'sites' => array( $b1 ) ) ),
			)
		);
		$zone_a = $saved[0]['id'];
		$zone_b = $saved[1]['id'];
		$saved  = $this->save( array_merge( $saved, array( $this->group( 'All zones', array( 'sites' => array( $hq ) ), array( 'groups' => array( $zone_a, $zone_b ) ) ) ) ) );
		$all    = $saved[2]['id'];

		$this->assertSame( array( $a1, $b1 ), Groups::sources( $all ) );
		$this->assertSame( array( $zone_a, $all ), array_column( Groups::readable_by( $hq ), 'id' ) );
		$this->assertSame( array( $zone_a ), array_column( Groups::readable_by( $a ), 'id' ) );
		$this->assertSame( array(), Groups::readable_by( $a1 ), 'Branches read nothing here.' );
		$this->assertSame( array( $zone_a, $all ), Groups::reading( $a1 ) );

		// A new branch in zone B shows in "All zones" too.
		$b2       = $this->site( 'branch-b2' );
		$saved[1] = $this->group( 'Zone B', array( 'sites' => array( $b ) ), array( 'sites' => array( $b1, $b2 ) ), array( 'post' ), $zone_b );
		$this->save( $saved );
		$this->assertContains( $b2, Groups::sources( $all ) );
	}

	public function test_every_site_includes_new_sites(): void {
		$saved = $this->save( array( $this->group( 'Everything', array( 'sites' => array( 1 ) ), array( 'all' => true ) ) ) );
		$new   = $this->site( 'later' );
		Groups::forget();
		$this->assertContains( $new, Groups::sources( $saved[0]['id'] ) );
		$this->assertContains( 1, Groups::sources( $saved[0]['id'] ) );
	}

	public function test_refuses_cycles_unknown_sites_and_bad_groups(): void {
		$site                          = $this->site( 'one' );
		$saved                         = $this->save(
			array(
				$this->group( 'A', array( 'sites' => array( 1 ) ), array( 'sites' => array( $site ) ) ),
				$this->group( 'B', array( 'sites' => array( 1 ) ), array( 'sites' => array( $site ) ) ),
			)
		);
		$saved[0]['sources']['groups'] = array( $saved[1]['id'] );
		$saved[1]['sources']['groups'] = array( $saved[0]['id'] );
		$this->assertSame( 'windrose_towlines_cycle', Groups::save( $saved )->get_error_code() );

		$this->assertSame( 'windrose_towlines_no_label', Groups::save( array( $this->group( '', array(), array() ) ) )->get_error_code() );
		$this->assertSame( 'windrose_towlines_no_type', Groups::save( array( $this->group( 'D', array(), array(), array() ) ) )->get_error_code() );
		$this->assertSame( 'windrose_towlines_same_label', Groups::save( array( $this->group( 'E', array(), array() ), $this->group( 'e', array(), array() ) ) )->get_error_code() );
	}

	public function test_cleans_what_it_is_sent(): void {
		$clean = Groups::clean(
			array(
				'id'         => '3',
				'label'      => ' <b>Rock</b> ',
				'readers'    => array(
					'sites'  => array( '2', 2, -1, 'x' ),
					'groups' => array( 1 ),
				),
				'sources'    => 'nonsense',
				'post_types' => array( 'Post', 'a-very-long-post-type-name-indeed', 'event' ),
			)
		);
		$this->assertSame( 3, $clean['id'] );
		$this->assertSame( 'Rock', $clean['label'] );
		$this->assertSame( array( 2 ), $clean['readers']['sites'] );
		$this->assertSame( array(), $clean['readers']['groups'], 'Readers never come from other groups.' );
		$this->assertFalse( $clean['sources']['all'] );
		$this->assertSame( array( 'post', 'event' ), $clean['post_types'] );
	}

	public function test_shared_map_joins_post_types(): void {
		$s1 = $this->site( 's1' );
		$s2 = $this->site( 's2' );
		$this->save(
			array(
				$this->group( 'News', array( 'sites' => array( 1 ) ), array( 'sites' => array( $s1, $s2 ) ) ),
				$this->group( 'Events', array( 'sites' => array( 1 ) ), array( 'sites' => array( $s2 ) ), array( 'event', 'post' ) ),
			)
		);
		$this->assertSame(
			array(
				$s1 => array( 'post' ),
				$s2 => array( 'event', 'post' ),
			),
			Groups::shared()
		);
	}

	public function test_deleting_a_read_group_or_a_site_never_blocks_saving(): void {
		$rock_site = $this->site( 'rock-band' );
		$jazz_site = $this->site( 'jazz-band' );
		$saved     = $this->save(
			array(
				$this->group( 'Rock', array( 'sites' => array( 1 ) ), array( 'sites' => array( $rock_site ) ) ),
				$this->group( 'Jazz', array( 'sites' => array( 1 ) ), array( 'sites' => array( $jazz_site ) ) ),
			)
		);
		$saved     = $this->save( array_merge( $saved, array( $this->group( 'All artists', array( 'sites' => array( 1 ) ), array( 'groups' => array( $saved[0]['id'], $saved[1]['id'] ) ) ) ) ) );

		// The screen deletes Rock by saving the list without it: All artists still reads Jazz.
		$left = Groups::save( array( $saved[1], $saved[2] ) );
		$this->assertIsArray( $left );
		$this->assertSame( array( $saved[1]['id'] ), $left[1]['sources']['groups'] );

		// A site deleted in Network Admin is dropped at the next save of any group.
		wp_delete_site( $jazz_site );
		$left[1]['label'] = 'Every artist';
		$again            = Groups::save( $left );
		$this->assertIsArray( $again );
		$this->assertSame( array(), $again[0]['sources']['sites'] );
		$this->assertSame( 'Every artist', Groups::all()[1]['label'] );
	}

	public function test_language_groups_are_kept_while_sabir_is_off(): void {
		if ( class_exists( '\Windrose\Sabir\Groups', false ) ) {
			$this->markTestSkipped( 'The stand-in for Windrose Sabir is loaded (the test below ran first): it cannot be unloaded.' );
		}
		$this->assertFalse( Groups::sabir(), 'Windrose Sabir is not loaded in these tests.' );
		$saved = Groups::save( array( $this->group( 'Languages', array( 'sites' => array( 1 ) ), array( 'languages' => array( 4 ) ) ) ) );
		$this->assertIsArray( $saved, 'Saved without Sabir, the language group is kept for when it comes back.' );
		$this->assertSame( array( 4 ), $saved[0]['sources']['languages'] );
		$this->assertSame( array(), Groups::sources( $saved[0]['id'] ), 'Ignored while Sabir is off.' );
	}

	/**
	 * Runs after the test above: from here on the stand-in for Windrose Sabir's Groups class is loaded, with no
	 * language group left at the end.
	 */
	public function test_language_groups_of_sabir_give_their_sites(): void {
		require_once __DIR__ . '/includes/class-sabir-groups-double.php';
		$fr        = $this->site( 'fr' );
		$be        = $this->site( 'be' );
		$de        = $this->site( 'de' );
		$gone      = $this->site( 'gone' );
		$hub       = $this->site( 'hub' );
		$post      = $this->post( $fr );
		$elsewhere = $this->post( $de );
		wp_delete_site( $gone );
		\Windrose\Sabir\Groups::$groups = array(
			4 => array(
				'label' => 'French',
				'sites' => array( $fr, $be, $gone, 999999 ),
			),
			7 => array(
				'label' => 'Editors',
				'sites' => array( $hub ),
			),
		);
		try {
			$this->assertTrue( Groups::sabir() );
			$this->assertSame(
				array(
					4 => 'French',
					7 => 'Editors',
				),
				Groups::language_groups()
			);

			$saved = $this->save(
				array(
					$this->group(
						'Francophone',
						array( 'languages' => array( 7 ) ),
						array(
							'languages' => array( 4, 9 ),
							'sites'     => array( $de, $fr ),
						)
					),
				)
			);
			$id    = $saved[0]['id'];
			$this->assertSame( array( 4 ), $saved[0]['sources']['languages'], 'A language group Sabir no longer has is dropped when saving.' );
			$this->assertSame( array( $fr, $be, $de ), Groups::sources( $id ), 'Chosen sites and the language group\'s sites, once each; deleted and unknown sites left out.' );
			$this->assertSame( array( $hub ), Groups::readers( $id ), 'Reading sites can come from a language group too.' );
			$this->assertContains( array( 4, false ), \Windrose\Sabir\Groups::$asked, 'Asked without the public check: shared sites are checked when a list is read.' );
			$this->assertSame( array( $id ), array_column( Groups::readable_by( $hub ), 'id' ) );
			$this->assertSame( array( $id ), Groups::reading( $be ) );
			$this->assertSame( array( $fr, $be, $de ), array_keys( Groups::shared() ) );
			$this->assertContains( "$fr:$post", $this->rows(), 'The posts of a language group\'s site are indexed.' );
			$this->assertContains( "$de:$elsewhere", $this->rows() );

			// A site leaves the language group in Sabir, another joins: the reading group follows at the next resync.
			$nl   = $this->site( 'nl' );
			$late = $this->post( $nl );
			\Windrose\Sabir\Groups::$groups[4]['sites'] = array( $be, $nl );
			Groups::forget();
			Index::resync();
			Index::fill_queued( 0 );
			$this->assertSame( array( $fr, $be, $de, $nl ), Groups::sources( $id ), 'The French site stays: it is also chosen by itself.' );
			$this->assertContains( "$nl:$late", $this->rows() );

			// Every site wins over language groups.
			$saved[0]['sources']['all'] = true;
			$saved                      = $this->save( $saved );
			$this->assertContains( $hub, Groups::sources( $id ) );
			$this->assertSame( array( 4 ), $saved[0]['sources']['languages'], 'Kept for when "every site" is switched off.' );
		} finally {
			\Windrose\Sabir\Groups::$groups = array();
			\Windrose\Sabir\Groups::$asked  = array();
			Groups::forget();
		}
	}

	public function test_a_change_of_language_group_membership_schedules_a_resync(): void {
		$site = $this->site( 'member' );
		wp_clear_scheduled_hook( Index::RESYNC_EVENT );
		add_site_meta( $site, 'some_other_meta', '1' );
		$this->assertFalse( wp_next_scheduled( Index::RESYNC_EVENT ) );
		add_site_meta( $site, 'windrose_sabir_group', '4' );
		$this->assertNotFalse( wp_next_scheduled( Index::RESYNC_EVENT ), 'Windrose Sabir keeps a site\'s language group in this site meta.' );
		wp_clear_scheduled_hook( Index::RESYNC_EVENT );
	}
}
