<?php
/**
 * The block editor: a "Network content" control in Advanced Query Loop's Extensions panel (its AQLControls slot), for
 * sites that may read others. The groups this site may read and their sites' addresses are passed to the script; the
 * choice is saved in the Query Loop's `query` attribute (Loop::QUERY_KEY).
 *
 * @package Windrose\Towlines
 */

declare( strict_types=1 );

namespace Windrose\Towlines;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Editor script.
 */
final class Editor {

	/** Advanced Query Loop's editor script handle (it defines window.aql). */
	public const AQL_HANDLE = 'advanced-query-loop';

	/**
	 * Hooks.
	 *
	 * @return void
	 */
	public static function init(): void {
		// After Advanced Query Loop's own script (priority 10).
		add_action( 'enqueue_block_editor_assets', array( __CLASS__, 'enqueue' ), 20 );
	}

	/**
	 * The groups the current site may read, as the control shows them.
	 *
	 * @return list<array{id: int, label: string, postTypes: list<string>, sites: list<array{id: int, address: string}>}>
	 */
	public static function readable(): array {
		$groups = array();
		foreach ( Groups::readable_by( get_current_blog_id() ) as $group ) {
			$sites = array();
			foreach ( Rest::sites( Groups::public_sites( Groups::sources( $group['id'] ) ) ) as $site ) {
				$sites[] = array(
					'id'      => $site['id'],
					'address' => $site['address'],
				);
			}
			$groups[] = array(
				'id'        => $group['id'],
				'label'     => $group['label'],
				'postTypes' => $group['post_types'],
				'sites'     => $sites,
			);
		}
		return $groups;
	}

	/**
	 * Loads the control where Advanced Query Loop's script is loaded and the site may read others.
	 *
	 * @return void
	 */
	public static function enqueue(): void {
		if ( ! wp_script_is( self::AQL_HANDLE, 'enqueued' ) && ! wp_script_is( self::AQL_HANDLE, 'registered' ) ) {
			return;
		}
		$groups = self::readable();
		if ( array() === $groups ) {
			return;
		}
		$asset = Admin::asset( 'editor' );
		wp_enqueue_script( 'windrose-towlines-editor', plugins_url( 'build/admin/editor.js', WINDROSE_TOWLINES_FILE ), array_merge( $asset['dependencies'], array( self::AQL_HANDLE ) ), $asset['version'], array( 'in_footer' => true ) );
		wp_set_script_translations( 'windrose-towlines-editor', 'windrose-towlines', WINDROSE_TOWLINES_DIR . '/languages' );
		wp_add_inline_script(
			'windrose-towlines-editor',
			'window.windroseTowlinesEditor = ' . wp_json_encode(
				array(
					'key'    => Loop::QUERY_KEY,
					'groups' => $groups,
				)
			) . ';',
			'before'
		);
	}
}
