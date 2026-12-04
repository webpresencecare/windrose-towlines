<?php
/**
 * Windrose Sabir's public methods this plugin calls when Sabir is active (class-groups.php), for PHPStan.
 *
 * @package Windrose\Towlines
 */

namespace Windrose\Sabir {
	final class Groups {
		/**
		 * @return list<array{id: int, label: string, main: int}>
		 */
		public static function all(): array {}

		/**
		 * @return list<int>
		 */
		public static function sites( int $group_id, bool $public_only = false ): array {}
	}
}
