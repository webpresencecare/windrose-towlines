<?php
/**
 * Reading groups: which sites may list the posts of which sites. Kept in the network option OPTION, a list of groups:
 *
 * - id: a positive number, never reused while the group exists;
 * - label: shown in Network Admin and in the block's control;
 * - readers: the sites that may list (members, below);
 * - sources: the sites that are read (members, below, plus other groups' sources);
 * - post_types: the post types listed;
 * - feed: whether its reading sites offer an RSS feed of the newest posts (Feed).
 *
 * Members: { all: every site of the network, sites: site IDs, languages: Windrose Sabir language group IDs (when
 * Windrose Sabir is active), groups (sources only): other reading groups, whose sources are added (cycles refused) }.
 *
 * A site may be in several groups (headquarters reads every zone). Sources are resolved without the public check (the
 * index keeps archived sites' rows, so they come back when the site does); readers see public sites only.
 *
 * @package Windrose\Towlines
 */

declare( strict_types=1 );

namespace Windrose\Towlines;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Reads, checks and saves the reading groups.
 *
 * @phpstan-type Members array{all: bool, sites: list<int>, languages: list<int>, groups: list<int>}
 * @phpstan-type Group array{id: int, label: string, readers: Members, sources: Members, post_types: list<string>, feed: bool}
 */
final class Groups {

	/** The network option. */
	public const OPTION = 'windrose_towlines_groups';

	/** Longest label, in characters. */
	public const LABEL_MAX = 100;

	/**
	 * Per request, per network: resolved sources and readers of each group.
	 *
	 * @var array<int, array{sources: array<int, list<int>>, readers: array<int, list<int>>}>
	 */
	private static array $memo = array();

	/**
	 * Hooks: forget the memo when groups, sites or language groups change.
	 *
	 * @return void
	 */
	public static function init(): void {
		foreach ( array( 'add_site_option_', 'update_site_option_', 'delete_site_option_' ) as $prefix ) {
			add_action( $prefix . self::OPTION, array( __CLASS__, 'forget' ) );
		}
		foreach ( array( 'wp_initialize_site', 'wp_update_site', 'wp_delete_site', 'added_blog_meta', 'updated_blog_meta', 'deleted_blog_meta' ) as $hook ) {
			add_action( $hook, array( __CLASS__, 'forget' ) );
		}
	}

	/**
	 * Forgets the resolved groups of this request.
	 *
	 * @return void
	 */
	public static function forget(): void {
		self::$memo = array();
	}

	/**
	 * Every group, cleaned.
	 *
	 * @return list<Group>
	 */
	public static function all(): array {
		$stored = get_site_option( self::OPTION, array() );
		$groups = array();
		foreach ( is_array( $stored ) ? $stored : array() as $group ) {
			if ( is_array( $group ) && isset( $group['id'] ) && (int) $group['id'] > 0 ) {
				$groups[] = self::clean( $group );
			}
		}
		return $groups;
	}

	/**
	 * One group.
	 *
	 * @param int $id Group ID.
	 * @return Group|null
	 */
	public static function get( int $id ): ?array {
		foreach ( self::all() as $group ) {
			if ( $group['id'] === $id ) {
				return $group;
			}
		}
		return null;
	}

	/**
	 * Cleans one group as stored or sent (no checks across groups: see check()).
	 *
	 * @param array<mixed> $group Raw group.
	 * @return Group
	 */
	public static function clean( array $group ): array {
		$types = array();
		foreach ( (array) ( $group['post_types'] ?? array() ) as $type ) {
			$type = sanitize_key( is_scalar( $type ) ? (string) $type : '' );
			if ( '' !== $type && strlen( $type ) <= 20 ) {
				$types[] = $type;
			}
		}
		return array(
			'id'         => max( 0, (int) ( $group['id'] ?? 0 ) ),
			'label'      => mb_substr( trim( sanitize_text_field( is_scalar( $group['label'] ?? '' ) ? (string) ( $group['label'] ?? '' ) : '' ) ), 0, self::LABEL_MAX ),
			'readers'    => self::clean_members( $group['readers'] ?? array(), false ),
			'sources'    => self::clean_members( $group['sources'] ?? array(), true ),
			'post_types' => array_values( array_unique( $types ) ),
			'feed'       => ! empty( $group['feed'] ),
		);
	}

	/**
	 * Cleans members.
	 *
	 * @param mixed $members    Raw members.
	 * @param bool  $with_groups Whether other groups may be members (sources only).
	 * @return Members
	 */
	private static function clean_members( $members, bool $with_groups ): array {
		$members = is_array( $members ) ? $members : array();
		return array(
			'all'       => ! empty( $members['all'] ),
			'sites'     => self::ids( $members['sites'] ?? array() ),
			'languages' => self::ids( $members['languages'] ?? array() ),
			'groups'    => $with_groups ? self::ids( $members['groups'] ?? array() ) : array(),
		);
	}

	/**
	 * Positive, unique, sorted IDs.
	 *
	 * @param mixed $ids Raw list.
	 * @return list<int>
	 */
	private static function ids( $ids ): array {
		$ids = array_filter( array_map( 'intval', is_array( $ids ) ? $ids : array() ), static fn( int $id ): bool => $id > 0 );
		$ids = array_values( array_unique( $ids ) );
		sort( $ids );
		return $ids;
	}

	/**
	 * Checks a whole list of groups before saving it: unique IDs and names, post types, no group reading itself
	 * through other groups.
	 *
	 * @param array<int, Group> $groups Cleaned groups.
	 * @return true|\WP_Error
	 */
	public static function check( array $groups ) {
		$ids    = array_column( $groups, 'id' );
		$labels = array();
		if ( count( $ids ) !== count( array_unique( $ids ) ) ) {
			return new \WP_Error( 'windrose_towlines_duplicate_id', __( 'Two groups have the same ID.', 'windrose-towlines' ) );
		}
		foreach ( $groups as $group ) {
			if ( '' === $group['label'] ) {
				return new \WP_Error( 'windrose_towlines_no_label', __( 'Every group needs a name.', 'windrose-towlines' ) );
			}
			$key = mb_strtolower( $group['label'] );
			if ( isset( $labels[ $key ] ) ) {
				/* translators: %s: group name. */
				return new \WP_Error( 'windrose_towlines_same_label', sprintf( __( 'Two groups are called %s.', 'windrose-towlines' ), $group['label'] ) );
			}
			$labels[ $key ] = true;
			if ( array() === $group['post_types'] ) {
				/* translators: %s: group name. */
				return new \WP_Error( 'windrose_towlines_no_type', sprintf( __( 'Choose at least one post type for %s.', 'windrose-towlines' ), $group['label'] ) );
			}
		}
		$links = array_column( array_map( static fn( array $g ): array => array( $g['id'], $g['sources']['groups'] ), $groups ), 1, 0 );
		foreach ( $groups as $group ) {
			if ( self::reaches( $group['id'], $group['id'], $links, array() ) ) {
				/* translators: %s: group name. */
				return new \WP_Error( 'windrose_towlines_cycle', sprintf( __( '%s ends up reading itself through other groups.', 'windrose-towlines' ), $group['label'] ) );
			}
		}
		return true;
	}

	/**
	 * Whether a group reaches a target through the groups it reads.
	 *
	 * @param int                   $from   Start.
	 * @param int                   $target Target.
	 * @param array<int, list<int>> $links  Group => groups it reads.
	 * @param array<int, bool>      $seen   Visited.
	 * @return bool
	 */
	private static function reaches( int $from, int $target, array $links, array $seen ): bool {
		foreach ( $links[ $from ] ?? array() as $next ) {
			if ( $next === $target ) {
				return true;
			}
			if ( ! isset( $seen[ $next ] ) ) {
				$seen[ $next ] = true;
				if ( self::reaches( $next, $target, $links, $seen ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * Saves the list (checked), giving new groups (ID 0) the next free ID.
	 *
	 * @param array<int, array<mixed>> $raw Raw groups.
	 * @return list<Group>|\WP_Error The saved groups.
	 */
	public static function save( array $raw ) {
		$groups = array_values( array_map( array( __CLASS__, 'clean' ), $raw ) );
		$next   = (int) max( array( 0, ...array_column( self::all(), 'id' ), ...array_column( $groups, 'id' ) ) ) + 1;
		foreach ( $groups as &$group ) {
			if ( 0 === $group['id'] ) {
				$group['id'] = $next++;
			}
		}
		unset( $group );
		// What disappeared since it was chosen is dropped, not refused: a deleted site, a deleted group (the screen
		// deletes a group by saving the list without it, while others may still read it).
		$ids       = array_column( $groups, 'id' );
		$languages = self::language_groups();
		foreach ( $groups as &$group ) {
			foreach ( array( 'readers', 'sources' ) as $side ) {
				$group[ $side ]['sites'] = array_values( array_filter( $group[ $side ]['sites'], array( __CLASS__, 'is_network_site' ) ) );
				if ( self::sabir() ) {
					// Without Windrose Sabir they are kept as they are (ignored until it is active again).
					$group[ $side ]['languages'] = array_values( array_intersect( $group[ $side ]['languages'], array_keys( $languages ) ) );
				}
			}
			$group['sources']['groups'] = array_values( array_intersect( $group['sources']['groups'], $ids ) );
		}
		unset( $group );
		$checked = self::check( $groups );
		if ( is_wp_error( $checked ) ) {
			return $checked;
		}
		update_site_option( self::OPTION, $groups );
		self::forget();
		return $groups;
	}

	/**
	 * Resolved sites of each group, for this request and network.
	 *
	 * @return array{sources: array<int, list<int>>, readers: array<int, list<int>>}
	 */
	private static function resolved(): array {
		$network = get_current_network_id();
		if ( isset( self::$memo[ $network ] ) ) {
			return self::$memo[ $network ];
		}
		$groups  = self::all();
		$by_id   = array_column( $groups, null, 'id' );
		$sources = array();
		$readers = array();
		foreach ( $groups as $group ) {
			$readers[ $group['id'] ] = self::members( $group['readers'] );
			$sites                   = array();
			foreach ( self::source_groups( $group['id'], $by_id, array() ) as $id ) {
				$sites = array_merge( $sites, self::members( $by_id[ $id ]['sources'] ) );
			}
			$sites = array_values( array_unique( $sites ) );
			sort( $sites );
			$sources[ $group['id'] ] = $sites;
		}
		self::$memo[ $network ] = array(
			'sources' => $sources,
			'readers' => $readers,
		);
		return self::$memo[ $network ];
	}

	/**
	 * A group and every group it reads through others (cycles never saved, but guarded).
	 *
	 * @param int               $id    Group ID.
	 * @param array<int, Group> $by_id Groups by ID.
	 * @param array<int, bool>  $seen  Visited.
	 * @return list<int>
	 */
	private static function source_groups( int $id, array $by_id, array $seen ): array {
		if ( isset( $seen[ $id ] ) || ! isset( $by_id[ $id ] ) ) {
			return array();
		}
		$seen[ $id ] = true;
		$all         = array( $id );
		foreach ( $by_id[ $id ]['sources']['groups'] as $other ) {
			$all = array_merge( $all, self::source_groups( $other, $by_id, $seen ) );
		}
		return array_values( array_unique( $all ) );
	}

	/**
	 * Sites of members: every live site of the network (all), chosen sites, sites of Sabir language groups.
	 *
	 * @param array $members Members.
	 * @phpstan-param Members $members
	 * @return list<int>
	 */
	private static function members( array $members ): array {
		$live  = self::network_sites();
		$sites = $members['all'] ? $live : array_values( array_intersect( $members['sites'], $live ) );
		if ( ! $members['all'] && array() !== $members['languages'] && self::sabir() ) {
			foreach ( $members['languages'] as $language ) {
				$sites = array_merge( $sites, array_intersect( array_map( 'intval', \Windrose\Sabir\Groups::sites( $language, false ) ), $live ) );
			}
		}
		return array_values( array_unique( array_map( 'intval', $sites ) ) );
	}

	/**
	 * Every site of the current network that is not deleted (core caches the query).
	 *
	 * @return list<int>
	 */
	public static function network_sites(): array {
		return array_values(
			array_map(
				'intval',
				get_sites(
					array(
						'network_id' => get_current_network_id(),
						'deleted'    => 0,
						'fields'     => 'ids',
						'number'     => 0,
					)
				)
			)
		);
	}

	/**
	 * Public sites (public, not archived, spam or deleted) among some sites.
	 *
	 * @param int[] $sites Site IDs.
	 * @return list<int>
	 */
	public static function public_sites( array $sites ): array {
		if ( array() === $sites ) {
			return array();
		}
		return array_values(
			array_map(
				'intval',
				get_sites(
					array(
						'site__in' => $sites,
						'public'   => 1,
						'archived' => 0,
						'spam'     => 0,
						'deleted'  => 0,
						'fields'   => 'ids',
						'number'   => 0,
					)
				)
			)
		);
	}

	/**
	 * Whether a site exists on the current network and is not deleted.
	 *
	 * @param int $site Site ID.
	 * @return bool
	 */
	public static function is_network_site( int $site ): bool {
		$details = get_site( $site );
		return $details instanceof \WP_Site && get_current_network_id() === (int) $details->network_id && ! (int) $details->deleted;
	}

	/**
	 * Resolved sources of a group (public or not).
	 *
	 * @param int $id Group ID.
	 * @return list<int>
	 */
	public static function sources( int $id ): array {
		return self::resolved()['sources'][ $id ] ?? array();
	}

	/**
	 * Resolved readers of a group.
	 *
	 * @param int $id Group ID.
	 * @return list<int>
	 */
	public static function readers( int $id ): array {
		return self::resolved()['readers'][ $id ] ?? array();
	}

	/**
	 * The groups a site may read.
	 *
	 * @param int $site Reading site.
	 * @return list<Group>
	 */
	public static function readable_by( int $site ): array {
		return array_values( array_filter( self::all(), static fn( array $group ): bool => in_array( $site, self::readers( $group['id'] ), true ) ) );
	}

	/**
	 * The groups that read a site (it is one of their sources).
	 *
	 * @param int $site Source site.
	 * @return list<int> Group IDs.
	 */
	public static function reading( int $site ): array {
		$ids = array();
		foreach ( self::resolved()['sources'] as $id => $sites ) {
			if ( in_array( $site, $sites, true ) ) {
				$ids[] = (int) $id;
			}
		}
		return $ids;
	}

	/**
	 * Every shared site with the post types it shares (union of its groups), for the index.
	 *
	 * @return array<int, list<string>> Site => post types.
	 */
	public static function shared(): array {
		$map = array();
		foreach ( self::all() as $group ) {
			foreach ( self::sources( $group['id'] ) as $site ) {
				$map[ $site ] = array_merge( $map[ $site ] ?? array(), $group['post_types'] );
			}
		}
		foreach ( $map as $site => $types ) {
			$types = array_values( array_unique( $types ) );
			sort( $types );
			$map[ $site ] = $types;
		}
		ksort( $map );
		return $map;
	}

	/**
	 * Whether Windrose Sabir's language groups can be used.
	 *
	 * @return bool
	 */
	public static function sabir(): bool {
		return class_exists( '\Windrose\Sabir\Groups' );
	}

	/**
	 * Windrose Sabir's language groups (ID => label), when Sabir is active.
	 *
	 * @return array<int, string>
	 */
	public static function language_groups(): array {
		$groups = array();
		if ( self::sabir() ) {
			foreach ( (array) \Windrose\Sabir\Groups::all() as $group ) {
				if ( is_array( $group ) && isset( $group['id'] ) ) {
					$groups[ (int) $group['id'] ] = (string) ( $group['label'] ?? '' );
				}
			}
		}
		return $groups;
	}
}
