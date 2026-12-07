<?php
/**
 * The network index: one row per published, password-free post of a shared post type on a shared site (Groups::shared()),
 * in the network table TABLE ({base_prefix}windrose_towlines_index). IDs, type, dates and term slugs only, never content:
 * the posts stay on their sites and are rendered from there (Loop). Lets a page of a list spanning many sites be chosen
 * with two indexed queries, whatever the number of sites or posts.
 *
 * - Terms: the `terms` column holds the post's terms as " taxonomy:slug taxonomy:slug " (spaces around each token,
 *   internal taxonomies left out), so a list filtered by terms matches them by slug on every site (terms_sql()).
 * - Writes: on every post status change and deletion on a shared site (one row replaced or deleted), on term changes of
 *   a post, a term's slug edit or deletion (the terms column of its posts), and when a site is deleted.
 * - Shared sites and post types change (a group saved, a site created, a language group changed): resync() compares
 *   with the snapshot (SNAPSHOT), deletes what is no longer shared and queues what is new (QUEUE); WP-Cron fills the
 *   queued sites, a few per run (BATCH). `wp windrose-towlines rebuild` and the screen's Rebuild do everything again.
 * - Every change bumps the counters (CHANGED) of the groups reading the site, so their cached lists are rebuilt.
 *
 * @package Windrose\Towlines
 */

declare( strict_types=1 );

namespace Windrose\Towlines;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Keeps and reads the index.
 *
 * @phpstan-type TermFilter list<array{relation: string, clauses: list<array{taxonomy: string, operator: string, slugs: list<string>}>}>
 */
final class Index {

	/** The table, after the base prefix. */
	public const TABLE = 'windrose_towlines_index';

	/** The table's schema version (network option DB_OPTION). 2: the terms column. */
	public const DB_VERSION = '2';

	/** Site transient: an upgrade of the table is running (one request at a time). */
	public const UPGRADE_LOCK = 'windrose_towlines_upgrading';

	/** Taxonomies never indexed: core's internal ones (menus, links, themes, template part areas, pattern categories). */
	public const SKIPPED_TAXONOMIES = array( 'nav_menu', 'link_category', 'wp_theme', 'wp_template_part_area', 'wp_pattern_category' );

	/** Operators of a term clause, as WP_Tax_Query and Advanced Query Loop offer them. */
	public const OPERATORS = array( 'IN', 'NOT IN', 'AND', 'EXISTS', 'NOT EXISTS' );

	/** Posts refreshed per query when a term changes. */
	public const TERM_BATCH = 500;

	/** Network option: the schema version installed. */
	public const DB_OPTION = 'windrose_towlines_db';

	/** Network option: site => post types indexed, as last synced. */
	public const SNAPSHOT = 'windrose_towlines_shared';

	/** Network option: site => post types waiting to be filled. */
	public const QUEUE = 'windrose_towlines_queue';

	/** Network option: group ID => change counter. */
	public const CHANGED = 'windrose_towlines_changed';

	/** WP-Cron event: fills queued sites. */
	public const FILL_EVENT = 'windrose_towlines_fill';

	/** WP-Cron event: resyncs after shared sites may have changed. */
	public const RESYNC_EVENT = 'windrose_towlines_resync';

	/** Sites filled per WP-Cron run. */
	public const BATCH = 20;

	/** Orders the index can serve: block orderBy => column. */
	public const ORDERS = array(
		'date'     => 'post_date_gmt',
		'modified' => 'post_modified_gmt',
	);

	/**
	 * Hooks.
	 *
	 * @return void
	 */
	public static function init(): void {
		add_action( 'transition_post_status', array( __CLASS__, 'on_transition' ), 10, 3 );
		add_action( 'deleted_post', array( __CLASS__, 'on_deleted' ) );
		add_action( 'wp_delete_site', array( __CLASS__, 'on_site_deleted' ) );
		add_action( 'wp_initialize_site', array( __CLASS__, 'schedule_resync' ) );
		foreach ( array( 'added_blog_meta', 'updated_blog_meta', 'deleted_blog_meta' ) as $hook ) {
			add_action( $hook, array( __CLASS__, 'on_blog_meta' ), 10, 3 );
		}
		add_action( 'set_object_terms', array( __CLASS__, 'on_object_terms' ), 10, 4 );
		add_action( 'deleted_term_relationships', array( __CLASS__, 'on_terms_removed' ), 10, 3 );
		add_action( 'edited_term', array( __CLASS__, 'on_term_edited' ), 10, 3 );
		add_action( self::FILL_EVENT, array( __CLASS__, 'run_fill' ) );
		add_action( self::RESYNC_EVENT, array( __CLASS__, 'resync' ) );
		add_action( 'init', array( __CLASS__, 'maybe_install' ), 1 );
	}

	/**
	 * The table's full name.
	 *
	 * @return string
	 */
	public static function table(): string {
		global $wpdb;
		return $wpdb->base_prefix . self::TABLE;
	}

	/**
	 * Creates or updates the table when its version changed. A first install only from Network Admin, WP-Cron or
	 * WP-CLI (activation does it too); an upgrade of an installed table on the first request after the plugin's update,
	 * one request at a time, so lists and the index's writes do not wait for an administrator.
	 *
	 * @return void
	 */
	public static function maybe_install(): void {
		$stored = get_site_option( self::DB_OPTION );
		if ( self::DB_VERSION === $stored ) {
			return;
		}
		$upgrade = is_string( $stored ) && '' !== $stored;
		if ( ! $upgrade && ! ( is_network_admin() || wp_doing_cron() || ( defined( 'WP_CLI' ) && WP_CLI ) ) ) {
			return;
		}
		if ( get_site_transient( self::UPGRADE_LOCK ) ) {
			return;
		}
		set_site_transient( self::UPGRADE_LOCK, 1, MINUTE_IN_SECONDS );
		self::install();
		delete_site_transient( self::UPGRADE_LOCK );
	}

	/**
	 * Creates or updates the table (dbDelta) and syncs. After an upgrade from an older schema every shared site is
	 * filled again (WP-Cron, BATCH sites per run), which writes the new columns of the rows already there.
	 *
	 * @return void
	 */
	public static function install(): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$before  = get_site_option( self::DB_OPTION );
		$table   = self::table();
		$charset = $wpdb->get_charset_collate();
		// Keys cover the queries (type, order column, site, post): the index answers a page without reading rows. The
		// terms are read only for the rows those keys chose.
		dbDelta(
			"CREATE TABLE {$table} (
  site_id bigint(20) unsigned NOT NULL,
  post_id bigint(20) unsigned NOT NULL,
  post_type varchar(20) NOT NULL,
  post_date_gmt datetime NOT NULL,
  post_modified_gmt datetime NOT NULL,
  terms text NOT NULL,
  PRIMARY KEY  (site_id,post_id),
  KEY type_date (post_type,post_date_gmt,site_id,post_id),
  KEY type_modified (post_type,post_modified_gmt,site_id,post_id)
) {$charset};"
		);
		update_site_option( self::DB_OPTION, self::DB_VERSION );
		self::resync();
		if ( is_string( $before ) && '' !== $before && self::DB_VERSION !== $before ) {
			self::save_queue( array_replace( self::option_map( self::QUEUE ), Groups::shared() ) );
		}
	}

	/**
	 * Drops the table and the index's options (uninstall).
	 *
	 * @return void
	 */
	public static function drop(): void {
		global $wpdb;
		$wpdb->query( 'DROP TABLE IF EXISTS ' . self::table() ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The plugin's own table.
		foreach ( array( self::DB_OPTION, self::SNAPSHOT, self::QUEUE, self::CHANGED ) as $option ) {
			delete_site_option( $option );
		}
		wp_clear_scheduled_hook( self::FILL_EVENT );
		wp_clear_scheduled_hook( self::RESYNC_EVENT );
	}

	/**
	 * Whether the table exists in the version this code expects.
	 *
	 * @return bool
	 */
	public static function ready(): bool {
		return self::DB_VERSION === get_site_option( self::DB_OPTION );
	}

	/**
	 * A post changed status: its row follows (written, or removed when it no longer qualifies).
	 *
	 * @param string   $new_status New status.
	 * @param string   $old_status Old status.
	 * @param \WP_Post $post       Post.
	 * @return void
	 */
	public static function on_transition( $new_status, $old_status, $post ): void {
		if ( $post instanceof \WP_Post ) {
			self::sync_post( get_current_blog_id(), $post );
		}
	}

	/**
	 * A post was deleted: its row goes.
	 *
	 * @param int $post_id Post ID.
	 * @return void
	 */
	public static function on_deleted( $post_id ): void {
		$site = get_current_blog_id();
		if ( self::ready() && isset( Groups::shared()[ $site ] ) && self::delete_rows( $site, array( (int) $post_id ) ) ) {
			self::bump( Groups::reading( $site ) );
		}
	}

	/**
	 * Writes or removes one post's row.
	 *
	 * @param int      $site Site ID.
	 * @param \WP_Post $post Post (of that site).
	 * @return void
	 */
	public static function sync_post( int $site, \WP_Post $post ): void {
		if ( ! self::ready() ) {
			return;
		}
		$types = Groups::shared()[ $site ] ?? null;
		if ( null === $types ) {
			return;
		}
		global $wpdb;
		if ( in_array( $post->post_type, $types, true ) && 'publish' === $post->post_status && '' === $post->post_password ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- The plugin's own table; nothing to cache.
			$changed = $wpdb->replace(
				self::table(),
				array(
					'site_id'           => $site,
					'post_id'           => $post->ID,
					'post_type'         => $post->post_type,
					'post_date_gmt'     => self::gmt( $post->post_date_gmt, $post->post_date ),
					'post_modified_gmt' => self::gmt( $post->post_modified_gmt, $post->post_modified ),
					'terms'             => '',
				),
				array( '%d', '%d', '%s', '%s', '%s', '%s' )
			);
			self::refresh_terms( $site, array( $post->ID ) );
		} else {
			$changed = self::delete_rows( $site, array( $post->ID ) );
		}
		if ( $changed ) {
			self::bump( Groups::reading( $site ) );
		}
	}

	/**
	 * A GMT date, or the local one converted when the GMT one is empty (drafts and some imports).
	 *
	 * @param string $gmt   GMT date.
	 * @param string $local Local date.
	 * @return string
	 */
	private static function gmt( string $gmt, string $local ): string {
		return ( '' === $gmt || '0000-00-00 00:00:00' === $gmt ) ? get_gmt_from_date( $local ) : $gmt;
	}

	/**
	 * A post's terms changed (set or added): its row's terms follow.
	 *
	 * @param int    $object_id Post ID.
	 * @param mixed  $terms     Terms (unused).
	 * @param mixed  $tt_ids    Term taxonomy IDs (unused).
	 * @param string $taxonomy  Taxonomy.
	 * @return void
	 */
	public static function on_object_terms( $object_id, $terms = array(), $tt_ids = array(), $taxonomy = '' ): void {
		if ( ! in_array( (string) $taxonomy, self::SKIPPED_TAXONOMIES, true ) ) {
			self::terms_changed( array( (int) $object_id ) );
		}
	}

	/**
	 * Terms were removed from a post (deleted_term_relationships, whose third argument is the taxonomy).
	 *
	 * @param int    $object_id Post ID.
	 * @param mixed  $tt_ids    Term taxonomy IDs (unused).
	 * @param string $taxonomy  Taxonomy.
	 * @return void
	 */
	public static function on_terms_removed( $object_id, $tt_ids, $taxonomy ): void {
		self::on_object_terms( $object_id, array(), $tt_ids, $taxonomy );
	}

	/**
	 * A term was edited (its slug may have changed): its posts' rows follow. A deleted term needs nothing here: core
	 * removes it from its posts first (set_object_terms, deleted_term_relationships).
	 *
	 * @param int    $term_id  Term ID.
	 * @param int    $tt_id    Term taxonomy ID.
	 * @param string $taxonomy Taxonomy.
	 * @return void
	 */
	public static function on_term_edited( $term_id, $tt_id, $taxonomy ): void {
		if ( in_array( (string) $taxonomy, self::SKIPPED_TAXONOMIES, true ) || ! self::shares_current_site() ) {
			return;
		}
		$posts = get_objects_in_term( (int) $term_id, (string) $taxonomy );
		if ( is_array( $posts ) ) {
			self::terms_changed( array_map( 'intval', $posts ) );
		}
	}

	/**
	 * Whether the current site is a shared site of a ready index.
	 *
	 * @return bool
	 */
	private static function shares_current_site(): bool {
		return self::ready() && isset( Groups::shared()[ get_current_blog_id() ] );
	}

	/**
	 * Refreshes the terms of some posts of the current site (rows of other posts are left alone), then bumps the
	 * groups reading it when a row changed.
	 *
	 * @param int[] $posts Post IDs.
	 * @return void
	 */
	private static function terms_changed( array $posts ): void {
		$posts = array_values( array_unique( array_filter( $posts ) ) );
		if ( array() === $posts || ! self::shares_current_site() ) {
			return;
		}
		$site    = get_current_blog_id();
		$changed = false;
		foreach ( array_chunk( $posts, self::TERM_BATCH ) as $chunk ) {
			$changed = self::refresh_terms( $site, $chunk ) || $changed;
		}
		if ( $changed ) {
			self::bump( Groups::reading( $site ) );
		}
	}

	/**
	 * Writes the terms column of some rows of a site from its term tables (one query).
	 *
	 * @param int   $site  Site ID.
	 * @param int[] $posts Post IDs (not empty).
	 * @return bool Whether a row changed.
	 */
	private static function refresh_terms( int $site, array $posts ): bool {
		global $wpdb;
		$table = self::table();
		$ids   = implode( ',', array_map( 'intval', $posts ) );
		self::long_group_concat();
		// phpcs:disable WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared -- Table names from core and the plugin; IDs are integers; values prepared.
		$changed = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$table} i LEFT JOIN (" . self::terms_select( $site, " AND tr.object_id IN ({$ids})" ) . ") t ON t.object_id = i.post_id
				SET i.terms = IF(t.tokens IS NULL, '', CONCAT(' ', t.tokens, ' '))
				WHERE i.site_id = %d AND i.post_id IN ({$ids})",
				$site
			)
		);
		// phpcs:enable
		return (bool) $changed;
	}

	/**
	 * The subquery giving each post of a site its terms as "taxonomy:slug taxonomy:slug" (object_id, tokens).
	 *
	 * @param int    $site  Site ID.
	 * @param string $where More conditions on `tr` (integers only).
	 * @return string SQL.
	 */
	private static function terms_select( int $site, string $where = '' ): string {
		global $wpdb;
		$prefix  = $wpdb->get_blog_prefix( $site );
		$skipped = "'" . implode( "','", array_map( 'esc_sql', self::SKIPPED_TAXONOMIES ) ) . "'";
		return "SELECT tr.object_id, GROUP_CONCAT(DISTINCT CONCAT(tt.taxonomy, ':', te.slug) ORDER BY tt.taxonomy, te.slug SEPARATOR ' ') AS tokens
			FROM {$prefix}term_relationships tr
			INNER JOIN {$prefix}term_taxonomy tt ON tt.term_taxonomy_id = tr.term_taxonomy_id
			INNER JOIN {$prefix}terms te ON te.term_id = tt.term_id
			WHERE tt.taxonomy NOT IN ({$skipped}){$where}
			GROUP BY tr.object_id";
	}

	/**
	 * Raises GROUP_CONCAT's limit for this connection (1024 bytes by default: a post with many terms would be cut).
	 *
	 * @return void
	 */
	private static function long_group_concat(): void {
		global $wpdb;
		$wpdb->query( 'SET SESSION group_concat_max_len = 1048576' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- A session setting.
	}

	/**
	 * Deletes rows of a site (all, or some posts).
	 *
	 * @param int      $site  Site ID.
	 * @param int[]    $posts Post IDs (empty: every row of the site).
	 * @param string[] $types Only these post types (empty: any).
	 * @return bool Whether a row went.
	 */
	private static function delete_rows( int $site, array $posts = array(), array $types = array() ): bool {
		global $wpdb;
		$table = self::table();
		$where = $wpdb->prepare( 'site_id = %d', $site );
		if ( array() !== $posts ) {
			$where .= ' AND post_id IN (' . implode( ',', array_map( 'intval', $posts ) ) . ')';
		}
		if ( array() !== $types ) {
			$where .= $wpdb->prepare( ' AND post_type IN (' . implode( ',', array_fill( 0, count( $types ), '%s' ) ) . ')', ...$types ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Placeholders only; site IDs are integers.
		}
		return (bool) $wpdb->query( "DELETE FROM {$table} WHERE {$where}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The plugin's own table, prepared above.
	}

	/**
	 * A site was deleted: its rows go.
	 *
	 * @param \WP_Site $site Site.
	 * @return void
	 */
	public static function on_site_deleted( $site ): void {
		if ( $site instanceof \WP_Site && self::ready() ) {
			$groups = Groups::reading( (int) $site->blog_id );
			self::delete_rows( (int) $site->blog_id );
			self::bump( $groups );
			self::schedule_resync();
		}
	}

	/**
	 * A language group membership changed (Windrose Sabir): resync soon.
	 *
	 * @param int    $meta_id  Meta ID.
	 * @param int    $site_id  Site ID.
	 * @param string $meta_key Meta key.
	 * @return void
	 */
	public static function on_blog_meta( $meta_id, $site_id, $meta_key ): void {
		if ( 'windrose_sabir_group' === $meta_key ) {
			self::schedule_resync();
		}
	}

	/**
	 * Resync in a WP-Cron run soon (once).
	 *
	 * @return void
	 */
	public static function schedule_resync(): void {
		self::schedule( self::RESYNC_EVENT );
	}

	/**
	 * Schedules a network job once, on the main site's WP-Cron: never on the current site, which may be one being
	 * deleted (WordPress switches to a site before dropping its tables).
	 *
	 * @param string $event Event.
	 * @return void
	 */
	private static function schedule( string $event ): void {
		switch_to_blog( get_main_site_id() );
		if ( ! wp_next_scheduled( $event ) ) {
			wp_schedule_single_event( time(), $event );
		}
		restore_current_blog();
	}

	/**
	 * Compares the shared sites and post types with the snapshot: deletes rows no longer shared, queues what is new.
	 *
	 * @return void
	 */
	public static function resync(): void {
		if ( ! self::ready() ) {
			return;
		}
		$now   = Groups::shared();
		$then  = self::option_map( self::SNAPSHOT );
		$queue = self::option_map( self::QUEUE );
		foreach ( $then as $site => $types ) {
			$gone = array_values( array_diff( $types, $now[ $site ] ?? array() ) );
			if ( array() !== $gone ) {
				self::delete_rows( $site, array(), isset( $now[ $site ] ) ? $gone : array() );
			}
		}
		foreach ( $now as $site => $types ) {
			$new = array_values( array_diff( $types, $then[ $site ] ?? array() ) );
			if ( array() !== $new ) {
				$queue[ $site ] = array_values( array_unique( array_merge( $queue[ $site ] ?? array(), $new ) ) );
			}
		}
		foreach ( array_keys( $queue ) as $site ) {
			if ( ! isset( $now[ $site ] ) ) {
				unset( $queue[ $site ] );
			}
		}
		update_site_option( self::SNAPSHOT, $now );
		self::save_queue( $queue );
		self::bump( array_column( Groups::all(), 'id' ) );
	}

	/**
	 * Empties the index and queues every shared site again.
	 *
	 * @return void
	 */
	public static function rebuild(): void {
		global $wpdb;
		if ( ! self::ready() ) {
			self::install();
		}
		$wpdb->query( 'DELETE FROM ' . self::table() ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The plugin's own table.
		$now = Groups::shared();
		update_site_option( self::SNAPSHOT, $now );
		self::save_queue( $now );
		self::bump( array_column( Groups::all(), 'id' ) );
	}

	/**
	 * Saves the queue and schedules a fill run when it is not empty.
	 *
	 * @param array<int, list<string>> $queue Site => post types.
	 * @return void
	 */
	private static function save_queue( array $queue ): void {
		ksort( $queue );
		update_site_option( self::QUEUE, $queue );
		if ( array() !== $queue ) {
			self::schedule( self::FILL_EVENT );
		}
	}

	/**
	 * WP-Cron: fills the next batch of queued sites.
	 *
	 * @return void
	 */
	public static function run_fill(): void {
		self::fill_queued();
	}

	/**
	 * Fills queued sites (BATCH per run, or all), then schedules the next run while some remain.
	 *
	 * @param int $limit Sites to fill (0: all).
	 * @return int Sites filled.
	 */
	public static function fill_queued( $limit = self::BATCH ): int {
		$queue = self::option_map( self::QUEUE );
		$done  = 0;
		foreach ( $queue as $site => $types ) {
			if ( $limit > 0 && $done >= $limit ) {
				break;
			}
			self::fill_site( $site, $types );
			unset( $queue[ $site ] );
			++$done;
			// Saved after each site: a run cut short by a time limit resumes where it stopped.
			update_site_option( self::QUEUE, $queue );
		}
		if ( $done > 0 ) {
			self::bump( array_column( Groups::all(), 'id' ) );
		}
		self::save_queue( $queue );
		return $done;
	}

	/**
	 * Writes the rows of one site's shared post types, straight from its posts table (one query).
	 *
	 * @param int      $site  Site ID.
	 * @param string[] $types Post types.
	 * @return void
	 */
	public static function fill_site( int $site, array $types ): void {
		global $wpdb;
		if ( array() === $types || ! Groups::is_network_site( $site ) ) {
			return;
		}
		$posts = $wpdb->get_blog_prefix( $site ) . 'posts';
		$table = self::table();
		$in    = implode( ',', array_fill( 0, count( $types ), '%s' ) );
		self::long_group_concat();
		// phpcs:disable WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Table names from core; values prepared.
		$wpdb->query(
			$wpdb->prepare(
				"REPLACE INTO {$table} (site_id, post_id, post_type, post_date_gmt, post_modified_gmt, terms)
				SELECT %d, p.ID, p.post_type,
					IF(p.post_date_gmt = '0000-00-00 00:00:00', p.post_date, p.post_date_gmt),
					IF(p.post_modified_gmt = '0000-00-00 00:00:00', p.post_modified, p.post_modified_gmt),
					IF(t.tokens IS NULL, '', CONCAT(' ', t.tokens, ' '))
				FROM {$posts} p LEFT JOIN (" . self::terms_select( $site ) . ") t ON t.object_id = p.ID
				WHERE p.post_status = 'publish' AND p.post_password = '' AND p.post_type IN ({$in})",
				$site,
				...$types
			)
		);
		// phpcs:enable
	}

	/**
	 * A network option holding site => post types, cleaned.
	 *
	 * @param string $option Option.
	 * @return array<int, list<string>>
	 */
	private static function option_map( string $option ): array {
		$stored = get_site_option( $option, array() );
		$map    = array();
		foreach ( is_array( $stored ) ? $stored : array() as $site => $types ) {
			if ( (int) $site > 0 && is_array( $types ) ) {
				$map[ (int) $site ] = array_values( array_map( 'strval', $types ) );
			}
		}
		return $map;
	}

	/**
	 * Sites waiting to be filled.
	 *
	 * @return int
	 */
	public static function queued(): int {
		return count( self::option_map( self::QUEUE ) );
	}

	/**
	 * Rows in the index.
	 *
	 * @return int
	 */
	public static function rows(): int {
		global $wpdb;
		if ( ! self::ready() ) {
			return 0;
		}
		return (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . self::table() ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The plugin's own table, a live count.
	}

	/**
	 * Bumps the change counters of some groups (their cached lists are rebuilt).
	 *
	 * @param int[] $groups Group IDs.
	 * @return void
	 */
	public static function bump( array $groups ): void {
		if ( array() === $groups ) {
			return;
		}
		$counters = self::counters();
		foreach ( $groups as $group ) {
			$counters[ $group ] = ( $counters[ $group ] ?? 0 ) + 1;
		}
		update_site_option( self::CHANGED, $counters );
	}

	/**
	 * Change counters, group ID => number.
	 *
	 * @return array<int, int>
	 */
	public static function counters(): array {
		$stored = get_site_option( self::CHANGED, array() );
		return is_array( $stored ) ? array_map( 'intval', $stored ) : array();
	}

	/**
	 * One page of rows and the total.
	 *
	 * @param array<string, list<int>> $sites_by_types Post types joined by "," => site IDs (each type set with its sites).
	 * @param string                   $order_by       Block orderBy (date or modified).
	 * @param string                   $order          ASC or DESC.
	 * @param int                      $offset         Rows to skip.
	 * @param int                      $limit          Rows.
	 * @param array                    $terms          Term filter (terms_sql()).
	 * @phpstan-param TermFilter $terms
	 * @return array{rows: list<array{site: int, post: int}>, total: int}
	 */
	public static function page( array $sites_by_types, string $order_by, string $order, int $offset, int $limit, array $terms = array() ): array {
		global $wpdb;
		$where = self::where( $sites_by_types, $terms );
		if ( '' === $where ) {
			return array(
				'rows'  => array(),
				'total' => 0,
			);
		}
		$table  = self::table();
		$column = self::ORDERS[ $order_by ] ?? self::ORDERS['date'];
		$order  = 'ASC' === strtoupper( $order ) ? 'ASC' : 'DESC';
		// phpcs:disable WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The plugin's own table; conditions prepared above; the rendered list is cached (Loop).
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT site_id, post_id FROM {$table} WHERE {$where} ORDER BY {$column} {$order}, site_id {$order}, post_id {$order} LIMIT %d, %d", max( 0, $offset ), max( 1, $limit ) ), ARRAY_A );
		$total = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table} WHERE {$where}" );
		// phpcs:enable
		return array(
			'rows'  => array_map(
				static fn( array $row ): array => array(
					'site' => (int) $row['site_id'],
					'post' => (int) $row['post_id'],
				),
				is_array( $rows ) ? array_values( $rows ) : array()
			),
			'total' => $total,
		);
	}

	/**
	 * The WHERE clause of a list: its post types on their sites, and the term filter ('' when nothing can match).
	 *
	 * @param array<string, list<int>> $sites_by_types Post types joined by "," => site IDs.
	 * @param array                    $terms          Term filter.
	 * @phpstan-param TermFilter $terms
	 * @return string
	 */
	private static function where( array $sites_by_types, array $terms ): string {
		global $wpdb;
		$conditions = array();
		foreach ( $sites_by_types as $types => $sites ) {
			$types = array_values( array_filter( explode( ',', (string) $types ) ) );
			$sites = array_values( array_filter( array_map( 'intval', $sites ) ) );
			if ( array() !== $types && array() !== $sites ) {
				// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Placeholders only; site IDs are integers.
				$conditions[] = $wpdb->prepare( '(post_type IN (' . implode( ',', array_fill( 0, count( $types ), '%s' ) ) . ') AND site_id IN (' . implode( ',', $sites ) . '))', ...$types );
			}
		}
		if ( array() === $conditions || ! self::ready() ) {
			return '';
		}
		$where  = '(' . implode( ' OR ', $conditions ) . ')';
		$filter = self::terms_sql( $terms );
		return '' === $filter ? $where : $where . ' AND ' . $filter;
	}

	/**
	 * SQL for a term filter on the terms column: groups joined by AND, each group's clauses by its relation (AND or
	 * OR). A clause matches by slug, as WP_Tax_Query does by ID: IN (any slug; no slug: nothing matches), NOT IN (no
	 * slug; none given: no condition), AND (every slug; none given: no condition), EXISTS and NOT EXISTS (any term of
	 * the taxonomy).
	 *
	 * @param array $groups Term filter.
	 * @phpstan-param TermFilter $groups
	 * @return string SQL ('' for no condition).
	 */
	public static function terms_sql( array $groups ): string {
		global $wpdb;
		$parts = array();
		foreach ( $groups as $group ) {
			$or      = 'OR' === strtoupper( (string) ( $group['relation'] ?? 'AND' ) );
			$clauses = array();
			foreach ( $group['clauses'] ?? array() as $clause ) {
				$taxonomy = sanitize_key( (string) ( $clause['taxonomy'] ?? '' ) );
				$operator = strtoupper( (string) ( $clause['operator'] ?? 'IN' ) );
				if ( '' === $taxonomy || ! in_array( $operator, self::OPERATORS, true ) ) {
					continue;
				}
				$likes = array();
				foreach ( (array) ( $clause['slugs'] ?? array() ) as $slug ) {
					$slug = (string) $slug;
					if ( '' !== $slug && ! str_contains( $slug, ' ' ) ) {
						$likes[] = $wpdb->prepare( 'terms LIKE %s', '% ' . $wpdb->esc_like( $taxonomy . ':' . $slug ) . ' %' );
					}
				}
				$any = $wpdb->prepare( 'terms LIKE %s', '% ' . $wpdb->esc_like( $taxonomy . ':' ) . '%' );
				$sql = match ( $operator ) {
					'IN'         => array() === $likes ? '0 = 1' : '(' . implode( ' OR ', $likes ) . ')',
					'NOT IN'     => array() === $likes ? '' : 'NOT (' . implode( ' OR ', $likes ) . ')',
					'AND'        => array() === $likes ? '' : '(' . implode( ' AND ', $likes ) . ')',
					'EXISTS'     => $any,
					'NOT EXISTS' => 'NOT ' . $any,
				};
				if ( '' !== $sql ) {
					$clauses[] = $sql; // A clause without a condition is left out, as WP_Tax_Query does.
				}
			}
			if ( array() !== $clauses ) {
				$parts[] = '(' . implode( $or ? ' OR ' : ' AND ', $clauses ) . ')';
			}
		}
		return implode( ' AND ', $parts );
	}

	/**
	 * The latest modification date (GMT, MySQL format) among the rows of a list, or '' when it has none.
	 *
	 * @param array<string, list<int>> $sites_by_types Post types joined by "," => site IDs.
	 * @param array                    $terms          Term filter.
	 * @phpstan-param TermFilter $terms
	 * @return string
	 */
	public static function last_modified( array $sites_by_types, array $terms = array() ): string {
		global $wpdb;
		$where = self::where( $sites_by_types, $terms );
		if ( '' === $where ) {
			return '';
		}
		$table = self::table();
		return (string) $wpdb->get_var( "SELECT MAX(post_modified_gmt) FROM {$table} WHERE {$where}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The plugin's own table; conditions prepared in where().
	}

	/**
	 * Index rows against live posts, per shared site (for `wp windrose-towlines check`).
	 *
	 * @return list<array{site: int, indexed: int, live: int}>
	 */
	public static function compare(): array {
		global $wpdb;
		$report = array();
		$table  = self::table();
		foreach ( Groups::shared() as $site => $types ) {
			$posts = $wpdb->get_blog_prefix( $site ) . 'posts';
			$in    = implode( ',', array_fill( 0, count( $types ), '%s' ) );
			// phpcs:disable WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Table names from core; values prepared; a live check.
			$indexed = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE site_id = %d AND post_type IN ({$in})", $site, ...$types ) );
			$live    = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$posts} WHERE post_status = 'publish' AND post_password = '' AND post_type IN ({$in})", ...$types ) );
			// phpcs:enable
			$report[] = array(
				'site'    => $site,
				'indexed' => $indexed,
				'live'    => $live,
			);
		}
		return $report;
	}
}
