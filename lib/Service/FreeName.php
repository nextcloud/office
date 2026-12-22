<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Service;

use OCA\Office\Wopi\WopiFileName;
use OCP\Files\Folder;

/**
 * The name a file gets in a folder where the wanted one may be taken.
 */
final class FreeName {
	/**
	 * $name if it is free, else the next free "name (2).ext". Where that is longer than a name can be, the
	 * wanted name is shortened and looked up again, as the shorter one can be taken too.
	 */
	public static function in(Folder $folder, string $name): string {
		$free = $folder->getNonExistingName($name);
		while (($excess = strlen($free) - WopiFileName::MAX_BYTES) > 0) {
			$name = WopiFileName::shortened($name, strlen($name) - $excess);
			$free = $folder->getNonExistingName($name);
		}
		return $free;
	}
}
