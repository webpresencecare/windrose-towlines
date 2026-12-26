<?php
/**
 * The front end: a Query Loop whose `query` attribute holds QUERY_KEY (set by the block's Network content control, in
 * Advanced Query Loop's Extensions panel) lists posts of other sites.
 *
 * - The Post Template's render callback is wrapped (register_block_type_args): for such a query it renders one page
 *   chosen from the index (Index::page(), two queries), site by site: one switch per site present on the page, the
 *   caches primed, each item's inner blocks rendered with its postId and postType context as core does. Every other
 *   Post Template is rendered by core, untouched.
 * - Pagination, Query Total and No Results build their own WP_Query from the block context: posts_pre_query answers
 *   it for such a query with the index's total, so they count the network list, not this site's posts.
 * - Each item carries the source site's language (lang, and dir when its direction differs) and its links an
 *   hreflang; links are built on the source site.
 * - Term filters: Advanced Query Loop's taxonomy query (`tax_query`, terms by name) when the block has one, otherwise
 *   the Query Loop's own (`taxQuery`, terms by ID), as on a list of this site's posts. The reading site's terms are
 *   turned into slugs (with their children when asked) and matched by slug on every site (term_filter()).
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
 * @phpstan-import-type TermFilter from Index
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
		$terms    = self::term_filter( $query );
		$key      = md5( (string) wp_json_encode( array( $reader, $settings, self::requested_types( $query ), $per_page, $offset, $order_by, $order, $page, $terms, Index::counters(), get_site_option( Groups::OPTION ) ) ) );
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
		$scope = self::scope( $reader, $settings['groups'], self::requested_types( $query ), $settings['sites'] );
		$found = Index::page( $scope['by_type'], $order_by, $order, $offset + ( max( 1, $page ) - 1 ) * $per_page, $per_page, $terms );

		self::$selections[ $key ] = array(
			'rows'   => $found['rows'],
			'total'  => max( 0, $found['total'] - $offset ),
			'groups' => $scope['groups'],
			'sites'  => $scope['sites'],
		);
		return self::$selections[ $key ];
	}

	/**
	 * What a reading site may list from some groups: post types => public sites, the groups used and every site.
	 *
	 * @param int      $reader Reading site.
	 * @param int[]    $chosen Group IDs.
	 * @param string[] $wanted Post types asked for.
	 * @param int[]    $only   Only these sites (empty: every site of the groups).
	 * @return array{by_type: array<string, list<int>>, groups: list<int>, sites: list<int>}
	 */
	public static function scope( int $reader, array $chosen, array $wanted, array $only = array() ): array {
		$by_type = array();
		$groups  = array();
		$all     = array();
		foreach ( Groups::readable_by( $reader ) as $group ) {
			if ( ! in_array( $group['id'], $chosen, true ) ) {
				continue;
			}
			$types = array_values( array_intersect( $wanted, $group['post_types'] ) );
			$sites = Groups::public_sites( Groups::sources( $group['id'] ) );
			if ( array() !== $only ) {
				$sites = array_values( array_intersect( $sites, $only ) );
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
		return array(
			'by_type' => $by_type,
			'groups'  => $groups,
			'sites'   => array_values( array_unique( $all ) ),
		);
	}

	/**
	 * The block's term filter, with the reading site's terms as slugs (for Index::terms_sql()). Advanced Query Loop's
	 * `tax_query` replaces the Query Loop's `taxQuery` when the block has one, as it does for this site's posts.
	 * Terms this site does not have are left out, as WP_Tax_Query leaves out unknown IDs.
	 *
	 * @param array<string, mixed> $query The `query` attribute.
	 * @return array
	 * @phpstan-return TermFilter
	 */
	public static function term_filter( array $query ): array {
		$aql = $query['tax_query'] ?? null;
		if ( is_array( $aql ) && array() !== $aql ) {
			$queries = is_array( $aql['queries'] ?? null ) ? $aql['queries'] : array();
			$clauses = array();
			foreach ( $queries as $clause ) {
				if ( ! is_array( $clause ) || ! is_string( $clause['taxonomy'] ?? null ) || ! is_array( $clause['terms'] ?? null ) || array() === $clause['terms'] ) {
					continue;
				}
				$taxonomy = sanitize_key( $clause['taxonomy'] );
				$operator = strtoupper( is_string( $clause['operator'] ?? null ) ? $clause['operator'] : 'IN' );
				$children = filter_var( $clause['include_children'] ?? false, FILTER_VALIDATE_BOOLEAN );
				$terms    = array();
				foreach ( $clause['terms'] as $name ) {
					$term = is_scalar( $name ) ? get_term_by( 'name', (string) $name, $taxonomy ) : false;
					if ( $term instanceof \WP_Term ) {
						$terms[] = $term;
					}
				}
				$clauses[] = array(
					'taxonomy' => $taxonomy,
					'operator' => in_array( $operator, Index::OPERATORS, true ) ? $operator : 'IN',
					'slugs'    => self::slugs( $terms, $taxonomy, $children ),
				);
			}
			$relation = count( $clauses ) > 1 && 'OR' === strtoupper( is_string( $aql['relation'] ?? null ) ? $aql['relation'] : '' ) ? 'OR' : 'AND';
			return array() === $clauses ? array() : array(
				array(
					'relation' => $relation,
					'clauses'  => $clauses,
				),
			);
		}

		$core = $query['taxQuery'] ?? null;
		if ( ! is_array( $core ) || array() === $core ) {
			return array();
		}
		// Old format { taxonomy: [ IDs ] }; new format { include: { taxonomy: [ IDs ] }, exclude: { ... } }.
		$parts   = array_diff( array_keys( $core ), array( 'include', 'exclude' ) ) ? array( 'IN' => $core ) : array(
			'IN'     => is_array( $core['include'] ?? null ) ? $core['include'] : array(),
			'NOT IN' => is_array( $core['exclude'] ?? null ) ? $core['exclude'] : array(),
		);
		$clauses = array();
		foreach ( $parts as $operator => $by_taxonomy ) {
			foreach ( $by_taxonomy as $taxonomy => $ids ) {
				$taxonomy = sanitize_key( (string) $taxonomy );
				$ids      = array_filter( array_map( 'intval', is_array( $ids ) ? $ids : array() ) );
				if ( array() === $ids || ! is_taxonomy_viewable( $taxonomy ) ) {
					continue;
				}
				$terms = array();
				foreach ( $ids as $id ) {
					$term = get_term( $id, $taxonomy );
					if ( $term instanceof \WP_Term ) {
						$terms[] = $term;
					}
				}
				$clauses[] = array(
					'taxonomy' => $taxonomy,
					'operator' => (string) $operator,
					'slugs'    => self::slugs( $terms, $taxonomy, false ),
				);
			}
		}
		return array() === $clauses ? array() : array(
			array(
				'relation' => 'AND',
				'clauses'  => $clauses,
			),
		);
	}

	/**
	 * Slugs of terms, with their children's when asked (as this site knows them).
	 *
	 * @param \WP_Term[] $terms    Terms.
	 * @param string     $taxonomy Taxonomy.
	 * @param bool       $children With children.
	 * @return list<string>
	 */
	private static function slugs( array $terms, string $taxonomy, bool $children ): array {
		$slugs = array();
		foreach ( $terms as $term ) {
			$slugs[] = $term->slug;
			if ( $children && is_taxonomy_hierarchical( $taxonomy ) ) {
				$below = get_terms(
					array(
						'taxonomy'   => $taxonomy,
						'child_of'   => $term->term_id,
						'hide_empty' => false,
						'fields'     => 'slugs',
					)
				);
				if ( is_array( $below ) ) {
					$slugs = array_merge( $slugs, array_map( 'strval', $below ) );
				}
			}
		}
		$slugs = array_values( array_unique( $slugs ) );
		sort( $slugs );
		return $slugs;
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
		$enhanced    = (bool) ( $block->context['enhancedPagination'] ?? false );
		$reader_lang = self::language( (string) get_option( 'WPLANG', '' ) );
		$items       = self::each_post(
			$rows,
			static fn( \WP_Post $post, int $site, string $lang ): string => self::render_item( $block, $post, $site, $lang, $reader_lang, $enhanced ),
			true
		);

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
	 * Walks rows site by site (one switch per site, caches primed, links built on each post's own site) and renders
	 * each post that may be listed (published, without a password), in the rows' order. Used by lists and feeds.
	 *
	 * @param list<array{site: int, post: int}>       $rows       Rows.
	 * @param callable(\WP_Post, int, string): string $render     Renders a post (post, site, its language), while switched to its site.
	 * @param bool                                    $thumbnails Also prime the featured images.
	 * @return array<int, string> Position => output, sorted.
	 */
	public static function each_post( array $rows, callable $render, bool $thumbnails = false ): array {
		$by_site = array();
		foreach ( $rows as $position => $row ) {
			$by_site[ $row['site'] ][ $position ] = $row['post'];
		}
		$items = array();
		$link  = array( __CLASS__, 'source_link' );
		foreach ( $by_site as $site => $posts ) {
			switch_to_blog( $site );
			add_filter( 'post_type_link', $link, 10, 2 );
			try {
				_prime_post_caches( array_values( $posts ), true, true );
				if ( $thumbnails ) {
					$images = array_filter( array_map( static fn( int $id ): int => (int) get_post_meta( $id, '_thumbnail_id', true ), $posts ) );
					if ( array() !== $images ) {
						_prime_post_caches( array_values( $images ), false, true );
					}
				}
				$lang = self::language( (string) get_option( 'WPLANG', '' ) );
				foreach ( $posts as $position => $post_id ) {
					$post = get_post( $post_id );
					if ( ! $post instanceof \WP_Post || 'publish' !== $post->post_status || '' !== $post->post_password ) {
						continue;
					}
					$GLOBALS['post'] = $post; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- As core's loops do through the_post().
					setup_postdata( $post );
					$items[ $position ] = $render( $post, $site, $lang );
				}
			} finally {
				remove_filter( 'post_type_link', $link, 10 );
				restore_current_blog();
			}
		}
		wp_reset_postdata();
		ksort( $items );
		return $items;
	}

	/**
	 * Renders one item of a list (called while switched to its site, the post set up).
	 *
	 * @param \WP_Block $block       Post Template block.
	 * @param \WP_Post  $post        Post.
	 * @param int       $site        Its site.
	 * @param string    $lang        Its site's language (BCP 47).
	 * @param string    $reader_lang The reading site's language.
	 * @param bool      $enhanced    Enhanced pagination.
	 * @return string
	 */
	private static function render_item( \WP_Block $block, \WP_Post $post, int $site, string $lang, string $reader_lang, bool $enhanced ): string {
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
			$home = trailingslashit( home_url() );
			$item->set_attribute( 'lang', $lang );
			$item->set_attribute( 'dir', self::is_rtl( $lang ) ? 'rtl' : 'ltr' );
			while ( $item->next_tag( array( 'tag_name' => 'A' ) ) ) {
				$href = $item->get_attribute( 'href' );
				if ( is_string( $href ) && str_starts_with( $href, $home ) ) {
					$item->set_attribute( 'hreflang', $lang );
				}
			}
		}
		return $item->get_updated_html();
	}

	/**
	 * A post's link on its own site (filter post_type_link, while switched to it): a post type not registered in this
	 * request (only on its own site) gets a plain link on its site, which redirects.
	 *
	 * @param string $url  Link.
	 * @param mixed  $post Post.
	 * @return string
	 */
	public static function source_link( $url, $post ): string {
		return $post instanceof \WP_Post && ! post_type_exists( $post->post_type ) ? add_query_arg(
			array(
				'post_type' => $post->post_type,
				'p'         => $post->ID,
			),
			home_url( '/' )
		) : (string) $url;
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
		$total              = max( 0, $selection['total'] );
		$query->found_posts = $total;
		// Kept: WP_Query counts rows itself (set_found_posts) only when it queried the posts table.
		$query->max_num_pages = max( 0, (int) ceil( $total / $per_page ) );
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
