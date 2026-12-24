<?php
/**
 * Shared helpers: a real index table (the test library turns CREATE TABLE into temporary tables, which other
 * connections and some statements cannot see), sites, posts and groups.
 *
 * @package Windrose\Towlines
 */

use Windrose\Towlines\Groups;
use Windrose\Towlines\Index;

/**
 * Base test case.
 */
abstract class Towlines_TestCase extends WP_UnitTestCase {

	public static function set_up_before_class(): void {
		parent::set_up_before_class();
		// A real table, created outside the tests' transactions (CREATE and ALTER TABLE commit them).
		Index::install();
	}

	public static function tear_down_after_class(): void {
		global $wpdb;
		$wpdb->query( 'DROP TABLE IF EXISTS ' . Index::table() ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Tests.
		delete_site_option( Index::DB_OPTION );
		parent::tear_down_after_class();
	}

	public function set_up(): void {
		parent::set_up();
		Groups::forget();
		Index::rebuild();
	}


	/**
	 * A new site.
	 *
	 * @param string $slug   Path part.
	 * @param string $locale WPLANG.
	 * @return int Site ID.
	 */
	protected function site( string $slug, string $locale = '' ): int {
		$id = self::factory()->blog->create( array( 'path' => '/' . $slug . '/' ) );
		if ( '' !== $locale ) {
			// Straight to the table: saving WPLANG through the options API keeps installed languages only.
			global $wpdb;
			switch_to_blog( (int) $id );
			$wpdb->replace( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Tests.
				$wpdb->options,
				array(
					'option_name'  => 'WPLANG',
					'option_value' => $locale,
					'autoload'     => 'on',
				)
			); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Tests.
			wp_cache_delete( 'alloptions', 'options' );
			wp_cache_delete( 'notoptions', 'options' );
			wp_cache_delete( 'WPLANG', 'options' );
			restore_current_blog();
		}
		return (int) $id;
	}

	/**
	 * A post on a site.
	 *
	 * @param int                  $site Site ID.
	 * @param array<string, mixed> $args Post fields.
	 * @return int Post ID.
	 */
	protected function post( int $site, array $args = array() ): int {
		switch_to_blog( $site );
		$id = self::factory()->post->create(
			array_merge(
				array(
					'post_status' => 'publish',
					'post_title'  => 'Post on ' . $site,
				),
				$args
			)
		);
		restore_current_blog();
		return (int) $id;
	}

	/**
	 * A group, as the screen sends it.
	 *
	 * @param string               $label   Name.
	 * @param array<string, mixed> $readers Readers.
	 * @param array<string, mixed> $sources Sources.
	 * @param list<string>         $types   Post types.
	 * @param int                  $id      ID (0: new).
	 * @return array<string, mixed>
	 */
	protected function group( string $label, array $readers, array $sources, array $types = array( 'post' ), int $id = 0 ): array {
		return array(
			'id'         => $id,
			'label'      => $label,
			'readers'    => $readers,
			'sources'    => $sources,
			'post_types' => $types,
		);
	}

	/**
	 * Saves groups and fills the index (as the screen does).
	 *
	 * @param list<array<string, mixed>> $groups Groups.
	 * @return list<array<string, mixed>> Saved groups.
	 */
	protected function save( array $groups ): array {
		$saved = Groups::save( $groups );
		$this->assertIsArray( $saved, is_wp_error( $saved ) ? $saved->get_error_message() : '' );
		Index::resync();
		Index::fill_queued( 0 );
		return $saved;
	}

	/**
	 * A saved group, as stored.
	 *
	 * @param int $id Group ID.
	 * @return array<string, mixed>
	 */
	protected function saved_group( int $id ): array {
		$found = array_values( array_filter( Groups::all(), static fn( array $group ): bool => $group['id'] === $id ) );
		$this->assertCount( 1, $found, 'The group exists.' );
		return $found[0];
	}

	/**
	 * Index rows as "site:post" strings.
	 *
	 * @return list<string>
	 */
	protected function rows(): array {
		global $wpdb;
		$rows = $wpdb->get_results( 'SELECT site_id, post_id FROM ' . Index::table() . ' ORDER BY site_id, post_id', ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Tests.
		return array_map( static fn( array $row ): string => $row['site_id'] . ':' . $row['post_id'], (array) $rows );
	}

	/**
	 * The post type of a post's row (null when it has no row).
	 *
	 * @param int $site Site ID.
	 * @param int $post Post ID.
	 * @return string|null
	 */
	protected function type_of( int $site, int $post ): ?string {
		global $wpdb;
		return $wpdb->get_var( $wpdb->prepare( 'SELECT post_type FROM ' . Index::table() . ' WHERE site_id = %d AND post_id = %d', $site, $post ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Tests.
	}

	/**
	 * The terms column of a post's row (null when it has no row).
	 *
	 * @param int $site Site ID.
	 * @param int $post Post ID.
	 * @return string|null
	 */
	protected function terms_of( int $site, int $post ): ?string {
		global $wpdb;
		return $wpdb->get_var( $wpdb->prepare( 'SELECT terms FROM ' . Index::table() . ' WHERE site_id = %d AND post_id = %d', $site, $post ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Tests.
	}

	/**
	 * A term on a site.
	 *
	 * @param int    $site     Site ID.
	 * @param string $name     Name.
	 * @param string $taxonomy Taxonomy.
	 * @param int    $above    Parent term ID.
	 * @return int Term ID.
	 */
	protected function term( int $site, string $name, string $taxonomy = 'category', int $above = 0 ): int {
		switch_to_blog( $site );
		$term = wp_insert_term( $name, $taxonomy, array( 'parent' => $above ) );
		restore_current_blog();
		$this->assertIsArray( $term, is_wp_error( $term ) ? $term->get_error_message() : '' );
		return (int) $term['term_id'];
	}

	/**
	 * A user with a role on the current site, made a super admin when asked.
	 *
	 * @param string $role  Role.
	 * @param bool   $super Super admin.
	 * @return int User ID.
	 */
	protected function user( string $role, bool $super = false ): int {
		$id = self::factory()->user->create( array( 'role' => $role ) );
		if ( $super ) {
			grant_super_admin( $id );
		}
		return (int) $id;
	}
}
