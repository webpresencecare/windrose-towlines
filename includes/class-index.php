<?php
/**
 * The network index: one row per published, password-free post of a shared post type on a shared site (Groups::shared()),
 * in the network table TABLE ({base_prefix}windrose_towlines_index). IDs, type and dates only, never content: the posts
 * stay on their sites and are rendered from there (Loop). Lets a page of a list spanning many sites be chosen with two
 * indexed queries, whatever the number of sites or posts.
 *
 * - Writes: on every post status change and deletion on a shared site (one row replaced or deleted), and when a site
 *   is deleted.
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
 */
final class Index {

	/** The table, after the base prefix. */
	public const TABLE = 'windrose_towlines_index';

	/** The table's schema version (network option DB_OPTION). */
	public const DB_VERSION = '1';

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
		add_action( self::FILL_EVENT, array( __CLASS__, 'run_fill' ) );
		add_action( self::RESYNC_EVENT, array( __CLASS__, 'resync' ) );
		add_action( 'admin_init', array( __CLASS__, 'maybe_install' ) );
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
	 * Creates or updates the table when its version changed (network admin and activation only: never on the front).
	 *
	 * @return void
	 */
	public static function maybe_install(): void {
		if ( ( is_network_admin() || wp_doing_cron() || ( defined( 'WP_CLI' ) && WP_CLI ) ) && self::DB_VERSION !== get_site_option( self::DB_OPTION ) ) {
			self::install();
		}
	}

	/**
	 * Creates the table (dbDelta) and syncs.
	 *
	 * @return void
	 */
	public static function install(): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$table   = self::table();
		$charset = $wpdb->get_charset_collate();
		// Keys cover the queries (type, order column, site, post): the index answers a page without reading rows.
		dbDelta(
			"CREATE TABLE {$table} (
  site_id bigint(20) unsigned NOT NULL,
  post_id bigint(20) unsigned NOT NULL,
  post_type varchar(20) NOT NULL,
  post_date_gmt datetime NOT NULL,
  post_modified_gmt datetime NOT NULL,
  PRIMARY KEY  (site_id,post_id),
  KEY type_date (post_type,post_date_gmt,site_id,post_id),
  KEY type_modified (post_type,post_modified_gmt,site_id,post_id)
) {$charset};"
		);
		update_site_option( self::DB_OPTION, self::DB_VERSION );
		self::resync();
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
				),
				array( '%d', '%d', '%s', '%s', '%s' )
			);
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
		// phpcs:disable WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Table names from core; values prepared.
		$wpdb->query(
			$wpdb->prepare(
				"REPLACE INTO {$table} (site_id, post_id, post_type, post_date_gmt, post_modified_gmt)
				SELECT %d, ID, post_type,
					IF(post_date_gmt = '0000-00-00 00:00:00', post_date, post_date_gmt),
					IF(post_modified_gmt = '0000-00-00 00:00:00', post_modified, post_modified_gmt)
				FROM {$posts} WHERE post_status = 'publish' AND post_password = '' AND post_type IN ({$in})",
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
	 * @return array{rows: list<array{site: int, post: int}>, total: int}
	 */
	public static function page( array $sites_by_types, string $order_by, string $order, int $offset, int $limit ): array {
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
			return array(
				'rows'  => array(),
				'total' => 0,
			);
		}
		$table  = self::table();
		$where  = implode( ' OR ', $conditions );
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
