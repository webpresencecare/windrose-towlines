<?php
/**
 * WP-CLI: `wp windrose-towlines rebuild` (empties the index and fills it again, every site now), `wp windrose-towlines
 * check` (index rows against published posts, per shared site), `wp windrose-towlines status`.
 *
 * @package Windrose\Towlines
 */

declare( strict_types=1 );

namespace Windrose\Towlines;

use WP_CLI;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The commands.
 */
final class Cli {

	/**
	 * Registers the commands when WP-CLI runs.
	 *
	 * @return void
	 */
	public static function init(): void {
		if ( defined( 'WP_CLI' ) && WP_CLI && class_exists( WP_CLI::class ) ) {
			WP_CLI::add_command( 'windrose-towlines rebuild', array( __CLASS__, 'rebuild' ) );
			WP_CLI::add_command( 'windrose-towlines check', array( __CLASS__, 'check' ) );
			WP_CLI::add_command( 'windrose-towlines status', array( __CLASS__, 'status' ) );
		}
	}

	/**
	 * Empties the network index and fills it again from every shared site's posts, now.
	 *
	 * ## EXAMPLES
	 *
	 *     wp windrose-towlines rebuild
	 *
	 * @return void
	 */
	public static function rebuild(): void {
		Index::rebuild();
		$sites = Index::fill_queued( 0 );
		/* translators: 1: number of sites, 2: number of rows. */
		WP_CLI::success( sprintf( __( 'Index rebuilt: %1$d sites, %2$d posts.', 'windrose-towlines' ), $sites, Index::rows() ) );
	}

	/**
	 * Compares the index with the published posts of each shared site. Exits with an error when they differ.
	 *
	 * [--format=<format>]
	 * : table, csv or json.
	 * ---
	 * default: table
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp windrose-towlines check
	 *
	 * @param array<int, string>    $args       Arguments.
	 * @param array<string, string> $assoc_args Options.
	 * @return void
	 */
	public static function check( array $args = array(), array $assoc_args = array() ): void {
		$report = Index::compare();
		$format = $assoc_args['format'] ?? 'table';
		WP_CLI\Utils\format_items( in_array( $format, array( 'table', 'csv', 'json' ), true ) ? $format : 'table', $report, array( 'site', 'indexed', 'live' ) );
		$off = array_filter( $report, static fn( array $row ): bool => $row['indexed'] !== $row['live'] );
		if ( array() !== $off ) {
			WP_CLI::error( __( 'The index differs from the posts: run wp windrose-towlines rebuild.', 'windrose-towlines' ) );
		}
		WP_CLI::success( __( 'The index matches the posts.', 'windrose-towlines' ) );
	}

	/**
	 * Shows the groups and the index's state.
	 *
	 * ## EXAMPLES
	 *
	 *     wp windrose-towlines status
	 *
	 * @return void
	 */
	public static function status(): void {
		foreach ( Groups::all() as $group ) {
			/* translators: 1: group name, 2: number of reading sites, 3: number of shared sites, 4: post types. */
			WP_CLI::log( sprintf( __( '%1$s: %2$d reading sites, %3$d shared sites, %4$s', 'windrose-towlines' ), $group['label'], count( Groups::readers( $group['id'] ) ), count( Groups::sources( $group['id'] ) ), implode( ', ', $group['post_types'] ) ) );
		}
		/* translators: 1: number of rows, 2: number of sites. */
		WP_CLI::log( sprintf( __( 'Index: %1$d posts, %2$d sites waiting.', 'windrose-towlines' ), Index::rows(), Index::queued() ) );
	}
}
