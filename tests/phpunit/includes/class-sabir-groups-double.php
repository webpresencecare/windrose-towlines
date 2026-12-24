<?php
/**
 * A stand-in for Windrose Sabir's Groups class, with the two public methods this plugin calls when Sabir is active
 * (Windrose\Towlines\Groups::members() and ::language_groups()). Loaded by the one test that needs it; once loaded,
 * Windrose\Towlines\Groups::sabir() is true for the rest of the run, with no language group unless a test sets some.
 *
 * @package Windrose\Towlines
 */

namespace Windrose\Sabir;

/**
 * Language groups set by the test.
 */
final class Groups {

	/**
	 * Language group ID => its label and its sites.
	 *
	 * @var array<int, array{label: string, sites: list<int>}>
	 */
	public static array $groups = array();

	/**
	 * What sites() was asked: each call's language group ID and whether only public sites were wanted.
	 *
	 * @var list<array{0: int, 1: bool}>
	 */
	public static array $asked = array();

	/**
	 * Every language group.
	 *
	 * @return list<array{id: int, label: string, main: int}>
	 */
	public static function all(): array {
		$all = array();
		foreach ( self::$groups as $id => $group ) {
			$all[] = array(
				'id'    => $id,
				'label' => $group['label'],
				'main'  => $group['sites'][0] ?? 0,
			);
		}
		return $all;
	}

	/**
	 * The sites of a language group.
	 *
	 * @param int  $group_id    Language group ID.
	 * @param bool $public_only Recorded in $asked, not applied.
	 * @return list<int>
	 */
	public static function sites( int $group_id, bool $public_only = false ): array {
		self::$asked[] = array( $group_id, $public_only );
		return self::$groups[ $group_id ]['sites'] ?? array();
	}
}
