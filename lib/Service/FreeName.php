<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Service;

use OCA\Office\Exception\FreeNameNotAllowedException;
use OCA\Office\Wopi\WopiFileName;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IFilenameValidator;

/**
 * The name a file gets in a folder where the wanted one may be taken.
 */
final class FreeName {
	/**
	 * $name if it is free, else the next free "name (2).ext". Where that is longer than a name can be, the
	 * wanted name is shortened and looked up again, as the shorter one can be taken too.
	 *
	 * @param string $name one Nextcloud allows
	 * @throws FreeNameNotAllowedException
	 */
	public static function in(IFilenameValidator $validator, Folder $folder, string $name): string {
		$wanted = $name;
		$free = self::next($folder, $name);
		while (($excess = strlen($free) - WopiFileName::MAX_BYTES) > 0) {
			$name = WopiFileName::shortened($name, strlen($name) - $excess);
			$free = self::next($folder, $name);
		}
		if ($free !== $wanted && !WopiFileName::isAllowed($validator, $free)) {
			throw new FreeNameNotAllowedException();
		}
		return $free;
	}

	/**
	 * Whether $name in the folder leads to $file itself: its own name, the same name in another Unicode
	 * spelling, or, on storage that ignores case, in another case.
	 */
	public static function isTakenBy(File $file, Folder $folder, string $name): bool {
		if ($name === $file->getName()) {
			return true;
		}
		$path = ltrim($folder->getInternalPath() . '/' . $name, '/');
		$storage = $folder->getStorage();
		// Asked of the file cache and the storage: getting the node would add a second entry for the file.
		$known = $storage->getCache()->getId($path);
		if ($known !== -1) {
			return $known === $file->getId();
		}
		return mb_strtolower($name) === mb_strtolower($file->getName()) && $storage->file_exists($path);
	}

	/**
	 * Core counts up the last number in brackets before the last period, and one too long for an integer
	 * never gets anywhere.
	 */
	private static function next(Folder $folder, string $name): string {
		$period = (int)strrpos($name, '.');
		$base = $period > 0 ? substr($name, 0, $period) : $name;
		if (preg_match('/\(\d{16,}\)(?!.*\(\d+\))/', $base) === 1 && $folder->nodeExists($name)) {
			$name = $base . ' (2)' . substr($name, strlen($base));
		}
		return $folder->getNonExistingName($name);
	}
}
