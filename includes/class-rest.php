<?php
/**
 * REST routes of the network screen (namespace windrose-towlines/v1), for network administrators only
 * (manage_network_options):
 *
 * - GET /groups: the reading groups, the post types and language groups to choose from, the addresses of the sites
 *   they name, the index's state and the uninstall setting. POST /groups { groups }: saves the whole list (checked),
 *   then resyncs the index.
 * - GET /sites?search=: up to 20 sites of this network whose address (domain or path) matches, each with its name,
 *   for the site pickers.
 * - POST /index/rebuild: empties the index, queues every shared site and fills a first batch.
 * - POST /settings { delete_data }: whether deleting the plugin deletes the groups.
 *
 * @package Windrose\Towlines
 */

declare( strict_types=1 );

namespace Windrose\Towlines;

use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Routes.
 */
final class Rest {

	/** REST namespace. */
	public const REST_NAMESPACE = 'windrose-towlines/v1';

	/** Sites returned by a search. */
	public const SEARCH_MAX = 20;

	/**
	 * Hooks.
	 *
	 * @return void
	 */
	public static function init(): void {
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
	}

	/**
	 * Registers the routes.
	 *
	 * @return void
	 */
	public static function routes(): void {
		$manage = array( __CLASS__, 'can_manage' );
		register_rest_route(
			self::REST_NAMESPACE,
			'/groups',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( __CLASS__, 'get_groups' ),
					'permission_callback' => $manage,
				),
				array(
					'methods'             => WP_REST_Server::EDITABLE,
					'callback'            => array( __CLASS__, 'save_groups' ),
					'permission_callback' => $manage,
					'args'                => array(
						'groups' => array(
							'type'     => 'array',
							'required' => true,
							'items'    => array( 'type' => 'object' ),
						),
					),
				),
			)
		);
		register_rest_route(
			self::REST_NAMESPACE,
			'/sites',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( __CLASS__, 'search_sites' ),
				'permission_callback' => $manage,
				'args'                => array(
					'search' => array(
						'type'    => 'string',
						'default' => '',
					),
				),
			)
		);
		register_rest_route(
			self::REST_NAMESPACE,
			'/index/rebuild',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'rebuild' ),
				'permission_callback' => $manage,
			)
		);
		register_rest_route(
			self::REST_NAMESPACE,
			'/settings',
			array(
				'methods'             => WP_REST_Server::EDITABLE,
				'callback'            => array( __CLASS__, 'save_settings' ),
				'permission_callback' => $manage,
				'args'                => array(
					'delete_data' => array(
						'type'     => 'boolean',
						'required' => true,
					),
				),
			)
		);
	}

	/**
	 * Permission callback: network administrators.
	 *
	 * @return bool
	 */
	public static function can_manage(): bool {
		return is_multisite() && current_user_can( 'manage_network_options' );
	}

	/**
	 * The screen's state.
	 *
	 * @return array<string, mixed>
	 */
	public static function state(): array {
		$groups = Groups::all();
		$ids    = array();
		foreach ( $groups as $group ) {
			$ids = array_merge( $ids, $group['readers']['sites'], $group['sources']['sites'] );
		}
		$resolved = array();
		foreach ( $groups as $group ) {
			$resolved[ $group['id'] ] = array(
				'readers' => count( Groups::readers( $group['id'] ) ),
				'sources' => count( Groups::sources( $group['id'] ) ),
			);
		}
		$types = array();
		foreach ( Settings::network_post_types() as $name => $label ) {
			$types[] = array(
				'name'  => $name,
				'label' => $label,
			);
		}
		$languages = array();
		foreach ( Groups::language_groups() as $id => $label ) {
			$languages[] = array(
				'id'    => $id,
				'label' => $label,
			);
		}
		return array(
			'groups'     => $groups,
			'counts'     => (object) $resolved,
			'sites'      => (object) self::sites( array_values( array_unique( $ids ) ) ),
			'postTypes'  => $types,
			'languages'  => $languages,
			'index'      => array(
				'ready'  => Index::ready(),
				'rows'   => Index::rows(),
				'queued' => Index::queued(),
			),
			'deleteData' => Settings::delete_data(),
			'feedPath'   => 'feed/' . Feed::FEED . '/%d/',
		);
	}

	/**
	 * GET /groups.
	 *
	 * @return WP_REST_Response
	 */
	public static function get_groups(): WP_REST_Response {
		return new WP_REST_Response( self::state() );
	}

	/**
	 * POST /groups: saves the list, then resyncs the index.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function save_groups( WP_REST_Request $request ) {
		$raw   = array_values( array_filter( (array) $request->get_param( 'groups' ), 'is_array' ) );
		$saved = Groups::save( $raw );
		if ( is_wp_error( $saved ) ) {
			$saved->add_data( array( 'status' => 400 ) );
			return $saved;
		}
		if ( ! Index::ready() ) {
			Index::install();
		} else {
			Index::resync();
		}
		Index::fill_queued();
		return new WP_REST_Response( self::state() );
	}

	/**
	 * POST /index/rebuild.
	 *
	 * @return WP_REST_Response
	 */
	public static function rebuild(): WP_REST_Response {
		Index::rebuild();
		Index::fill_queued();
		return new WP_REST_Response( self::state() );
	}

	/**
	 * POST /settings.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public static function save_settings( WP_REST_Request $request ): WP_REST_Response {
		Settings::set_delete_data( (bool) $request->get_param( 'delete_data' ) );
		return new WP_REST_Response( self::state() );
	}

	/**
	 * GET /sites: up to SEARCH_MAX sites whose address matches (WordPress searches the domain and the path, not the
	 * site's name), each with its name.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public static function search_sites( WP_REST_Request $request ): WP_REST_Response {
		$search = trim( (string) $request->get_param( 'search' ) );
		$args   = array(
			'network_id' => get_current_network_id(),
			'deleted'    => 0,
			'fields'     => 'ids',
			'number'     => self::SEARCH_MAX,
			'orderby'    => 'path',
		);
		if ( '' !== $search ) {
			$args['search'] = $search;
		}
		$ids = array_map( 'intval', get_sites( $args ) );
		return new WP_REST_Response( array_values( self::sites( $ids, true ) ) );
	}

	/**
	 * Sites as the screen shows them: ID, address (from the sites table) and, when asked, the name.
	 *
	 * @param int[] $ids   Site IDs.
	 * @param bool  $names With names (a few sites only: each name reads the site's options).
	 * @return array<int, array{id: int, address: string, name: string}>
	 */
	public static function sites( array $ids, bool $names = false ): array {
		$sites = array();
		if ( array() === $ids ) {
			return $sites;
		}
		foreach ( get_sites(
			array(
				'site__in' => $ids,
				'number'   => 0,
			)
		) as $site ) {
			$id           = (int) $site->blog_id;
			$sites[ $id ] = array(
				'id'      => $id,
				'address' => untrailingslashit( $site->domain . $site->path ),
				'name'    => $names ? (string) get_blog_option( $id, 'blogname', '' ) : '',
			);
		}
		return $sites;
	}
}
