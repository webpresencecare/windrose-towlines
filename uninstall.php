<?php
/**
 * Uninstall: the index always goes; the reading groups only when the network administrator opted in (see
 * includes/class-uninstall.php).
 *
 * @package Windrose\Towlines
 */

declare( strict_types=1 );

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

require_once __DIR__ . '/includes/class-groups.php';
require_once __DIR__ . '/includes/class-index.php';
require_once __DIR__ . '/includes/class-loop.php';
require_once __DIR__ . '/includes/class-settings.php';
require_once __DIR__ . '/includes/class-uninstall.php';

Windrose\Towlines\Uninstall::run();
