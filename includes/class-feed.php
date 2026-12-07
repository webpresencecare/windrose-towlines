<?php
/**
 * RSS feeds of reading groups: a group with its Feed setting on (Groups, `feed`) offers, on each of its reading sites,
 * the newest posts of its shared sites as an RSS 2.0 feed at /feed/towlines/<group ID>/ (with plain permalinks:
 * ?feed=towlines&windrose_towlines_feed=<group ID>).
 *
 * - The items come from the index (Index::page()) with the same rules as the lists: published, password-free posts of
 *   the group's post types on public sites. Each is written while switched to its site, with core's feed template
 *   tags (title, link, guid, date, author, categories), its excerpt only (never the full content) and its language.
 * - Number of items: the reading site's "Syndication feeds show the most recent" setting (posts_per_rss).
 * - The feed is kept in a transient of the reading site, rebuilt when the group changes (Index::counters()).
 * - Core sends the feed headers: Content-Type (feed_content_type), and Last-Modified, ETag and 304 answers from the
 *   newest modification among the group's posts (get_lastpostmodified, while this feed is asked for).
 * - The rewrite rule is added on every site; a site whose saved rules miss it gets them rebuilt once (on wp_loaded,
 *   when every plugin has added its own rules).
 *
 * @package Windrose\Towlines
 */

declare( strict_types=1 );

namespace Windrose\Towlines;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Group feeds.
 */
final class Feed {

	/** Feed name (core's `feed` query var). */
	public const FEED = 'towlines';

	/** Query var: the group ID. */
	public const QUERY_VAR = 'windrose_towlines_feed';

	/** The rewrite rule (regular expression of core's rewrite API). */
	public const RULE = 'feed/towlines/([0-9]+)/?$';

	/** Transient prefix of built feeds (under the lists' prefix, so uninstall deletes them too). */
	public const CACHE_PREFIX = Loop::CACHE_PREFIX . 'feed_';

	/**
	 * Hooks.
	 *
	 * @return void
	 */
	public static function init(): void {
		add_action( 'init', array( __CLASS__, 'register' ) );
		add_action( 'wp_loaded', array( __CLASS__, 'check_rules' ) );
		add_filter( 'query_vars', array( __CLASS__, 'query_vars' ) );
		add_filter( 'feed_content_type', array( __CLASS__, 'content_type' ), 10, 2 );
		add_filter( 'get_lastpostmodified', array( __CLASS__, 'last_modified' ), 10, 2 );
	}

	/**
	 * Registers the feed and its rewrite rule.
	 *
	 * @return void
	 */
	public static function register(): void {
		add_feed( self::FEED, array( __CLASS__, 'render' ) );
		add_rewrite_rule( self::RULE, 'index.php?feed=' . self::FEED . '&' . self::QUERY_VAR . '=$matches[1]', 'top' );
	}

	/**
	 * Rebuilds this site's rewrite rules when the saved ones miss the feed's (first request after an install or an
	 * update). Plain permalinks keep no rules: nothing to do.
	 *
	 * @return void
	 */
	public static function check_rules(): void {
		$rules = get_option( 'rewrite_rules' );
		if ( is_array( $rules ) && array() !== $rules && ! isset( $rules[ self::RULE ] ) ) {
			flush_rewrite_rules( false );
		}
	}

	/**
	 * Adds the query var.
	 *
	 * @param mixed $vars Public query vars.
	 * @return list<string>
	 */
	public static function query_vars( $vars ): array {
		$vars   = array_values( array_map( 'strval', (array) $vars ) );
		$vars[] = self::QUERY_VAR;
		return $vars;
	}

	/**
	 * The feed's content type.
	 *
	 * @param string $content_type Content type.
	 * @param string $type         Feed type.
	 * @return string
	 */
	public static function content_type( $content_type, $type ): string {
		return self::FEED === $type ? 'application/rss+xml' : (string) $content_type;
	}

	/**
	 * The feed's address on the current site.
	 *
	 * @param int $group Group ID.
	 * @return string
	 */
	public static function url( int $group ): string {
		return get_option( 'permalink_structure' )
			? home_url( user_trailingslashit( 'feed/' . self::FEED . '/' . $group, 'feed' ) )
			: add_query_arg(
				array(
					'feed'          => self::FEED,
					self::QUERY_VAR => $group,
				),
				home_url( '/' )
			);
	}

	/**
	 * The group asked for in this request, when this site may offer its feed.
	 *
	 * @return array{id: int, label: string, post_types: list<string>}|null
	 */
	public static function requested(): ?array {
		$vars = isset( $GLOBALS['wp'] ) && $GLOBALS['wp'] instanceof \WP ? $GLOBALS['wp']->query_vars : array();
		if ( self::FEED !== ( $vars['feed'] ?? '' ) || ! isset( $vars[ self::QUERY_VAR ] ) ) {
			return null;
		}
		return self::group( (int) $vars[ self::QUERY_VAR ] );
	}

	/**
	 * A group whose feed the current site offers: its Feed setting is on and the site is one of its readers.
	 *
	 * @param int $id Group ID.
	 * @return array{id: int, label: string, post_types: list<string>}|null
	 */
	public static function group( int $id ): ?array {
		foreach ( Groups::readable_by( get_current_blog_id() ) as $group ) {
			if ( $group['id'] === $id && $group['feed'] ) {
				return array(
					'id'         => $group['id'],
					'label'      => $group['label'],
					'post_types' => $group['post_types'],
				);
			}
		}
		return null;
	}

	/**
	 * While a group feed is asked for: the newest modification among its posts, for core's Last-Modified, ETag and
	 * 304 answers (WP::send_headers()).
	 *
	 * @param mixed  $date     Date core found (this site's posts).
	 * @param string $timezone Time zone asked for.
	 * @return mixed
	 */
	public static function last_modified( $date, $timezone = 'server' ) {
		$group = self::requested();
		if ( null === $group || 'gmt' !== strtolower( (string) $timezone ) ) {
			return $date;
		}
		$newest = Index::last_modified( Loop::scope( get_current_blog_id(), array( $group['id'] ), $group['post_types'] )['by_type'] );
		return '' === $newest ? $date : $newest;
	}

	/**
	 * Prints the feed (core's do_feed_towlines action), or a 404 when this site offers no such feed.
	 *
	 * @return void
	 */
	public static function render(): void {
		$group = self::requested();
		if ( null === $group ) {
			wp_die( esc_html__( 'This feed does not exist.', 'windrose-towlines' ), '', array( 'response' => 404 ) );
		}
		echo self::xml( $group ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built and escaped in xml().
	}

	/**
	 * The feed of a group on the current site (from its cache when the group has not changed).
	 *
	 * @param array{id: int, label: string, post_types: list<string>} $group Group.
	 * @return string
	 */
	public static function xml( array $group ): string {
		$limit = max( 1, (int) get_option( 'posts_per_rss', 10 ) );
		$scope = Loop::scope( get_current_blog_id(), array( $group['id'] ), $group['post_types'] );
		$key   = self::CACHE_PREFIX . $group['id'];
		$stamp = md5( (string) wp_json_encode( array( Index::counters()[ $group['id'] ] ?? 0, $scope, $group, $limit, get_locale(), home_url(), WINDROSE_TOWLINES_VERSION ) ) );
		$kept  = get_transient( $key );
		if ( is_array( $kept ) && ( $kept['stamp'] ?? '' ) === $stamp && is_string( $kept['xml'] ?? null ) ) {
			return $kept['xml'];
		}
		$found = Index::page( $scope['by_type'], 'date', 'DESC', 0, $limit );
		$xml   = self::build( $group, $found['rows'], Index::last_modified( $scope['by_type'] ) );
		set_transient(
			$key,
			array(
				'stamp' => $stamp,
				'xml'   => $xml,
			),
			DAY_IN_SECONDS
		);
		return $xml;
	}

	/**
	 * Builds the RSS 2.0 document.
	 *
	 * @param array{id: int, label: string, post_types: list<string>} $group    Group.
	 * @param list<array{site: int, post: int}>                       $rows     Items, newest first.
	 * @param string                                                  $modified Newest modification (GMT, MySQL format).
	 * @return string
	 */
	private static function build( array $group, array $rows, string $modified ): string {
		$charset = (string) get_option( 'blog_charset', 'UTF-8' );
		$name    = wp_strip_all_tags( (string) get_bloginfo( 'name' ) );
		/* translators: 1: site name, 2: reading group name. */
		$title = sprintf( __( '%1$s: %2$s', 'windrose-towlines' ), $name, $group['label'] );
		$date  = '' === $modified ? gmdate( 'D, d M Y H:i:s +0000' ) : mysql2date( 'D, d M Y H:i:s +0000', $modified, false );

		$out  = '<?xml version="1.0" encoding="' . esc_attr( $charset ) . '"?>' . "\n";
		$out .= '<rss version="2.0" xmlns:dc="http://purl.org/dc/elements/1.1/" xmlns:atom="http://www.w3.org/2005/Atom">' . "\n";
		$out .= "<channel>\n";
		$out .= '<title>' . esc_xml( $title ) . "</title>\n";
		$out .= '<atom:link href="' . esc_url( self::url( $group['id'] ) ) . '" rel="self" type="application/rss+xml" />' . "\n";
		$out .= '<link>' . esc_url( home_url( '/' ) ) . "</link>\n";
		$out .= '<description>' . esc_xml( wp_strip_all_tags( (string) get_bloginfo( 'description' ) ) ) . "</description>\n";
		$out .= '<lastBuildDate>' . esc_xml( (string) $date ) . "</lastBuildDate>\n";
		$out .= '<language>' . esc_xml( (string) get_bloginfo( 'language' ) ) . "</language>\n";
		$out .= self::items( $rows );
		$out .= "</channel>\n</rss>\n";
		return $out;
	}

	/**
	 * The items, written site by site (Loop::each_post()), in the index's order.
	 *
	 * @param list<array{site: int, post: int}> $rows Rows.
	 * @return string
	 */
	private static function items( array $rows ): string {
		return implode( '', Loop::each_post( $rows, array( __CLASS__, 'item' ) ) );
	}

	/**
	 * One item, as core's RSS 2.0 template writes it, with the excerpt only (called while switched to its site, the
	 * post set up).
	 *
	 * @param \WP_Post $post Post.
	 * @param int      $site Its site.
	 * @param string   $lang Its site's language (BCP 47).
	 * @return string
	 */
	public static function item( \WP_Post $post, int $site, string $lang ): string {
		$link = (string) apply_filters( 'the_permalink_rss', get_permalink( $post ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core's filter.
		$date = (string) get_post_time( 'Y-m-d H:i:s', true, $post );

		$out  = "<item>\n";
		$out .= '<title>' . get_the_title_rss( $post ) . "</title>\n"; // Escaped by core's the_title_rss filters.
		$out .= '<link>' . esc_url( $link ) . "</link>\n";
		$out .= '<guid isPermaLink="false">' . esc_url( get_the_guid( $post ) ) . "</guid>\n";
		$out .= '<pubDate>' . esc_xml( (string) mysql2date( 'D, d M Y H:i:s +0000', $date, false ) ) . "</pubDate>\n";
		$out .= '<dc:creator>' . self::cdata( (string) get_the_author() ) . "</dc:creator>\n";
		$out .= '<dc:language>' . esc_xml( $lang ) . "</dc:language>\n";
		$out .= get_the_category_rss( 'rss2' );
		$out .= '<description>' . self::cdata( (string) apply_filters( 'the_excerpt_rss', get_the_excerpt( $post ) ) ) . "</description>\n"; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core's filter.
		$out .= "</item>\n";
		return $out;
	}

	/**
	 * A CDATA section (a "]]>" inside is split, so it cannot end the section early).
	 *
	 * @param string $text Text.
	 * @return string
	 */
	private static function cdata( string $text ): string {
		return '<![CDATA[' . str_replace( ']]>', ']]]]><![CDATA[>', $text ) . ']]>';
	}
}
