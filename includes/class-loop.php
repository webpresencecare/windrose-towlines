<?php
/**
 * The front end: a Query Loop whose `query` attribute holds QUERY_KEY (set by the block's Sites control, in Advanced
 * Query Loop's Extensions panel) lists posts of other sites.
 *
 * - The Post Template's render callback is wrapped (register_block_type_args): for such a query it renders one page
 *   chosen from the index (Index::page(), two queries), site by site: one switch per site present on the page, the
 *   caches primed, each item's inner blocks rendered with its postId and postType context as core does. Every other
 *   Post Template is rendered by core, untouched.
 * - Pagination, Query Total and No Results build their own WP_Query from the block context: posts_pre_query answers
 *   it for such a query with the index's total, so they count the network list, not this site's posts.
 * - Each item carries the source site's language (lang, and dir when its direction differs) and its links an
 *   hreflang; links are built on the source site.
 * - For visitors who are not logged in, the rendered list is kept in a transient of the reading site, rebuilt when a
 *   group it reads changes (Index::counters()).
 *
 * Only what the network administrator allows is listed: the reading site's groups (Groups::readable_by()), their
 * post types, public sites; the index holds published, password-free posts only.
 *
 * @package Windrose\Towlines
 */

declare( strict_types=1 );

namespace Windrose\Towlines;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Renders network lists.
 *
 * @phpstan-type Selection array{rows: list<array{site: int, post: int}>, total: int, groups: list<int>, sites: list<int>}
 */
final class Loop {

	/** Key in the Query Loop's `query` attribute: { groups: list<int>, sites: list<int> }. */
	public const QUERY_KEY = 'windroseTowlines';

	/** Query var marking a block query answered from the index. */
	public const QUERY_VAR = 'windrose_towlines';

	/** Transient prefix of rendered lists. */
	public const CACHE_PREFIX = 'windrose_towlines_list_';

	/** Languages written right to left (first part of the locale). */
	private const RTL = array( 'ar', 'arc', 'ary', 'azb', 'ckb', 'dv', 'fa', 'haz', 'he', 'ku', 'ps', 'sd', 'skr', 'ug', 'ur', 'yi' );

	/**
	 * Selections of this request, by key.
	 *
	 * @var array<string, Selection>
	 */
	private static array $selections = array();

	/**
	 * Hooks.
	 *
	 * @return void
	 */
	public static function init(): void {
		add_filter( 'register_block_type_args', array( __CLASS__, 'wrap_post_template' ), 10, 2 );
		add_filter( 'query_loop_block_query_vars', array( __CLASS__, 'mark_query' ), 20, 2 );
		add_filter( 'posts_pre_query', array( __CLASS__, 'pre_query' ), 10, 2 );
		foreach ( array( 'wp_initialize_site', 'wp_update_site', 'wp_delete_site' ) as $hook ) {
			add_action( $hook, array( __CLASS__, 'forget' ) );
		}
	}

	/**
	 * Forgets the selections of this request (a site changed status).
	 *
	 * @return void
	 */
	public static function forget(): void {
		self::$selections = array();
	}

	/**
	 * Wraps core's Post Template render callback.
	 *
	 * @param array<string, mixed> $args Block type arguments.
	 * @param string               $name Block name.
	 * @return array<string, mixed>
	 */
	public static function wrap_post_template( $args, $name ): array {
		$args = (array) $args;
		if ( 'core/post-template' !== $name || ! isset( $args['render_callback'] ) || ! is_callable( $args['render_callback'] ) ) {
			return $args;
		}
		$core                    = $args['render_callback'];
		$args['render_callback'] = static function ( $attributes, $content, $block ) use ( $core ) {
			if ( $block instanceof \WP_Block && null !== self::settings( $block->context['query'] ?? null ) ) {
				return self::render( (array) $attributes, $block );
			}
			return $core( $attributes, $content, $block );
		};
		return $args;
	}

	/**
	 * The block's Towlines settings, or null when the query is not a network list.
	 *
	 * @param mixed $query The `query` attribute.
	 * @return array{groups: list<int>, sites: list<int>}|null
	 */
	public static function settings( $query ): ?array {
		if ( ! is_array( $query ) || ! is_multisite() || ! empty( $query['inherit'] ) || ! isset( $query[ self::QUERY_KEY ] ) || ! is_array( $query[ self::QUERY_KEY ] ) ) {
			return null;
		}
		$ids    = static fn( $values ): array => array_values( array_filter( array_map( 'intval', is_array( $values ) ? $values : array() ), static fn( int $id ): bool => $id > 0 ) );
		$groups = $ids( $query[ self::QUERY_KEY ]['groups'] ?? array() );
		if ( array() === $groups ) {
			return null;
		}
		return array(
			'groups' => $groups,
			'sites'  => $ids( $query[ self::QUERY_KEY ]['sites'] ?? array() ),
		);
	}

	/**
	 * Post types the block asks for: core's postType and Advanced Query Loop's multiple_posts.
	 *
	 * @param array<string, mixed> $query The `query` attribute.
	 * @return list<string>
	 */
	private static function requested_types( array $query ): array {
		$types = array_merge( array( $query['postType'] ?? 'post' ), (array) ( $query['multiple_posts'] ?? array() ) );
		return array_values( array_unique( array_filter( array_map( static fn( $type ): string => sanitize_key( is_scalar( $type ) ? (string) $type : '' ), $types ) ) ) );
	}

	/**
	 * Chooses the page: allowed sites and post types for the reading site, then the index.
	 *
	 * @param array<string, mixed> $query The `query` attribute.
	 * @param int                  $page  Page (1 and up).
	 * @return Selection
	 */
	public static function select( array $query, int $page ): array {
		$settings = self::settings( $query );
		$reader   = get_current_blog_id();
		$per_page = isset( $query['perPage'] ) && (int) $query['perPage'] > 0 ? (int) $query['perPage'] : (int) get_option( 'posts_per_page', 10 );
		$offset   = max( 0, (int) ( $query['offset'] ?? 0 ) );
		$order_by = is_string( $query['orderBy'] ?? null ) && isset( Index::ORDERS[ $query['orderBy'] ] ) ? $query['orderBy'] : 'date';
		$order    = is_string( $query['order'] ?? null ) && 'asc' === strtolower( $query['order'] ) ? 'ASC' : 'DESC';
		$key      = md5( (string) wp_json_encode( array( $reader, $settings, self::requested_types( $query ), $per_page, $offset, $order_by, $order, $page, Index::counters(), get_site_option( Groups::OPTION ) ) ) );
		if ( isset( self::$selections[ $key ] ) ) {
			return self::$selections[ $key ];
		}
		$empty = array(
			'rows'   => array(),
			'total'  => 0,
			'groups' => array(),
			'sites'  => array(),
		);
		if ( null === $settings ) {
			return $empty;
		}
		$wanted  = self::requested_types( $query );
		$by_type = array();
		$groups  = array();
		$all     = array();
		foreach ( Groups::readable_by( $reader ) as $group ) {
			if ( ! in_array( $group['id'], $settings['groups'], true ) ) {
				continue;
			}
			$types = array_values( array_intersect( $wanted, $group['post_types'] ) );
			$sites = Groups::public_sites( Groups::sources( $group['id'] ) );
			if ( array() !== $settings['sites'] ) {
				$sites = array_values( array_intersect( $sites, $settings['sites'] ) );
			}
			if ( array() === $types || array() === $sites ) {
				continue;
			}
			sort( $types );
			$type_key             = implode( ',', $types );
			$by_type[ $type_key ] = array_values( array_unique( array_merge( $by_type[ $type_key ] ?? array(), $sites ) ) );
			$groups[]             = $group['id'];
			$all                  = array_merge( $all, $sites );
		}
		$found = Index::page( $by_type, $order_by, $order, $offset + ( max( 1, $page ) - 1 ) * $per_page, $per_page );

		self::$selections[ $key ] = array(
			'rows'   => $found['rows'],
			'total'  => max( 0, $found['total'] - $offset ),
			'groups' => $groups,
			'sites'  => array_values( array_unique( $all ) ),
		);
		return self::$selections[ $key ];
	}

	/**
	 * The page number of a query block, as core reads it.
	 *
	 * @param \WP_Block $block Block (with the query context).
	 * @return int
	 */
	private static function page_of( \WP_Block $block ): int {
		$key = isset( $block->context['queryId'] ) ? 'query-' . $block->context['queryId'] . '-page' : 'query-page';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- A page number, as core's Post Template reads it.
		return empty( $_GET[ $key ] ) ? 1 : max( 1, (int) $_GET[ $key ] );
	}

	/**
	 * Renders the Post Template of a network list (cached for visitors who are not logged in).
	 *
	 * @param array<string, mixed> $attributes Post Template attributes.
	 * @param \WP_Block            $block      Post Template block.
	 * @return string
	 */
	public static function render( array $attributes, \WP_Block $block ): string {
		$query     = (array) $block->context['query'];
		$page      = self::page_of( $block );
		$selection = self::select( $query, $page );
		if ( array() === $selection['rows'] ) {
			return '';
		}
		$cache = ! is_user_logged_in();
		$key   = self::CACHE_PREFIX . md5( (string) wp_json_encode( array( $block->parsed_block, $query, $block->context['enhancedPagination'] ?? false, $page ) ) );
		$stamp = md5( (string) wp_json_encode( array( array_intersect_key( Index::counters(), array_flip( $selection['groups'] ) ), $selection['rows'], $selection['sites'], get_locale() ) ) );
		if ( $cache ) {
			$kept = get_transient( $key );
			if ( is_array( $kept ) && ( $kept['stamp'] ?? '' ) === $stamp && is_string( $kept['html'] ?? null ) ) {
				return $kept['html'];
			}
		}
		$html = self::render_rows( $attributes, $block, $selection['rows'] );
		if ( $cache ) {
			set_transient(
				$key,
				array(
					'stamp' => $stamp,
					'html'  => $html,
				),
				DAY_IN_SECONDS
			);
		}
		return $html;
	}

	/**
	 * Renders the items, one switch per site, in the index's order.
	 *
	 * @param array<string, mixed>              $attributes Post Template attributes.
	 * @param \WP_Block                         $block      Post Template block.
	 * @param list<array{site: int, post: int}> $rows       Page rows.
	 * @return string
	 */
	private static function render_rows( array $attributes, \WP_Block $block, array $rows ): string {
		$by_site = array();
		foreach ( $rows as $index => $row ) {
			$by_site[ $row['site'] ][ $index ] = $row['post'];
		}
		$enhanced    = (bool) ( $block->context['enhancedPagination'] ?? false );
		$reader_lang = self::language( (string) get_option( 'WPLANG', '' ) );
		$items       = array();
		foreach ( $by_site as $site => $posts ) {
			switch_to_blog( $site );
			try {
				$items += self::render_site( $block, $site, $posts, $reader_lang, $enhanced );
			} finally {
				restore_current_blog();
			}
		}
		wp_reset_postdata();
		ksort( $items );

		$classnames = '';
		if ( isset( $attributes['style']['elements']['link']['color']['text'] ) ) {
			$classnames .= ' has-link-color';
		}
		$layout = $attributes['layout'] ?? array();
		if ( is_array( $layout ) && 'grid' === ( $layout['type'] ?? '' ) && ! empty( $layout['columnCount'] ) ) {
			$classnames .= ' ' . sanitize_title( 'columns-' . $layout['columnCount'] );
			if ( ! empty( $layout['minimumColumnWidth'] ) ) {
				$classnames .= ' has-native-responsive-grid';
			}
		}
		return sprintf( '<ul %1$s>%2$s</ul>', get_block_wrapper_attributes( array( 'class' => trim( $classnames . ' windrose-towlines-list' ) ) ), implode( '', $items ) );
	}

	/**
	 * Renders one site's items (called while switched to it).
	 *
	 * @param \WP_Block       $block       Post Template block.
	 * @param int             $site        Site ID.
	 * @param array<int, int> $posts       Position => post ID.
	 * @param string          $reader_lang The reading site's language (BCP 47).
	 * @param bool            $enhanced    Enhanced pagination.
	 * @return array<int, string> Position => item HTML.
	 */
	private static function render_site( \WP_Block $block, int $site, array $posts, string $reader_lang, bool $enhanced ): array {
		_prime_post_caches( array_values( $posts ), true, true );
		$thumbnails = array();
		foreach ( $posts as $post_id ) {
			$thumbnail = (int) get_post_meta( $post_id, '_thumbnail_id', true );
			if ( $thumbnail > 0 ) {
				$thumbnails[] = $thumbnail;
			}
		}
		if ( array() !== $thumbnails ) {
			_prime_post_caches( $thumbnails, false, true );
		}
		$lang  = self::language( (string) get_option( 'WPLANG', '' ) );
		$home  = trailingslashit( home_url() );
		$items = array();
		$link  = static function ( $url, $post ) {
			// A post type not registered here (only on its own site): a plain link on its site, which redirects.
			return $post instanceof \WP_Post && ! post_type_exists( $post->post_type ) ? add_query_arg(
				array(
					'post_type' => $post->post_type,
					'p'         => $post->ID,
				),
				home_url( '/' )
			) : $url;
		};
		add_filter( 'post_type_link', $link, 10, 2 );
		try {
			foreach ( $posts as $position => $post_id ) {
				$post = get_post( $post_id );
				if ( ! $post instanceof \WP_Post || 'publish' !== $post->post_status || '' !== $post->post_password ) {
					continue;
				}
				$GLOBALS['post'] = $post; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- As core's Post Template does through the_post().
				setup_postdata( $post );
				$instance              = $block->parsed_block;
				$instance['blockName'] = 'core/null';
				$context               = static function ( $context ) use ( $post ) {
					$context['postType'] = $post->post_type;
					$context['postId']   = $post->ID;
					return $context;
				};
				add_filter( 'render_block_context', $context, 1 );
				$html = ( new \WP_Block( $instance ) )->render( array( 'dynamic' => false ) );
				remove_filter( 'render_block_context', $context, 1 );

				$item = new \WP_HTML_Tag_Processor( '<li>' . $html . '</li>' );
				$item->next_tag();
				$item->set_attribute( 'class', implode( ' ', get_post_class( 'wp-block-post windrose-towlines-item', $post ) ) );
				if ( $enhanced ) {
					$item->set_attribute( 'data-wp-key', 'post-template-item-' . $site . '-' . $post->ID );
				}
				if ( $lang !== $reader_lang ) {
					$item->set_attribute( 'lang', $lang );
					$item->set_attribute( 'dir', self::is_rtl( $lang ) ? 'rtl' : 'ltr' );
					while ( $item->next_tag( array( 'tag_name' => 'A' ) ) ) {
						$href = $item->get_attribute( 'href' );
						if ( is_string( $href ) && str_starts_with( $href, $home ) ) {
							$item->set_attribute( 'hreflang', $lang );
						}
					}
				}
				$items[ $position ] = $item->get_updated_html();
			}
		} finally {
			remove_filter( 'post_type_link', $link, 10 );
		}
		return $items;
	}

	/**
	 * A WordPress locale as a language tag (fr_FR → fr-FR; empty → en-US).
	 *
	 * @param string $locale Locale.
	 * @return string
	 */
	public static function language( string $locale ): string {
		$locale = '' === $locale ? 'en_US' : $locale;
		$parts  = explode( '_', $locale );
		return implode( '-', array_slice( $parts, 0, 2 ) );
	}

	/**
	 * Whether a language is written right to left.
	 *
	 * @param string $lang Language tag.
	 * @return bool
	 */
	public static function is_rtl( string $lang ): bool {
		return in_array( strtolower( explode( '-', $lang )[0] ), self::RTL, true );
	}

	/**
	 * Marks a network list's block query (Pagination, Query Total, No Results): answered by pre_query().
	 *
	 * @param array<string, mixed> $query_vars Query vars.
	 * @param \WP_Block            $block      Block.
	 * @return array<string, mixed>
	 */
	public static function mark_query( $query_vars, $block ): array {
		$query_vars = (array) $query_vars;
		if ( $block instanceof \WP_Block && null !== self::settings( $block->context['query'] ?? null ) ) {
			$query_vars[ self::QUERY_VAR ]        = array(
				'query' => (array) $block->context['query'],
				'page'  => self::page_of( $block ),
			);
			$query_vars['cache_results']          = false;
			$query_vars['update_post_meta_cache'] = false;
			$query_vars['update_post_term_cache'] = false;
		}
		return $query_vars;
	}

	/**
	 * Answers a marked query with the network list's total: no posts table query on this site. The posts are
	 * placeholders (the Post Template renders the real items): only their number and the totals are read.
	 *
	 * @param array<int, mixed>|null $posts Posts, or null.
	 * @param \WP_Query              $query Query.
	 * @return array<int, mixed>|null
	 */
	public static function pre_query( $posts, $query ) {
		if ( null !== $posts || ! $query instanceof \WP_Query ) {
			return $posts;
		}
		$marked = $query->get( self::QUERY_VAR );
		if ( ! is_array( $marked ) || ! is_array( $marked['query'] ?? null ) ) {
			return $posts;
		}
		$selection          = self::select( $marked['query'], (int) ( $marked['page'] ?? 1 ) );
		$per_page           = max( 1, (int) $query->get( 'posts_per_page' ) );
		$query->found_posts = $selection['total'];
		// Kept: WP_Query counts rows itself (set_found_posts) only when it queried the posts table.
		$query->max_num_pages = (int) ceil( $selection['total'] / $per_page );
		$placeholder          = new \WP_Post(
			(object) array(
				'ID'          => 0,
				'post_type'   => 'post',
				'post_status' => 'publish',
				'filter'      => 'raw',
			)
		);
		return array() === $selection['rows'] ? array() : array_fill( 0, count( $selection['rows'] ), $placeholder );
	}
}
