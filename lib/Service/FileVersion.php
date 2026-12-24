<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Service;

use OCA\Office\Db\WriteCounts;
use OCP\Files\File;

/**
 * The Version WOPI gives a file. An editor keeps its copy of the document while this stays the
 * same. The modification time alone has whole seconds and can be set back, so the count of writes
 * goes with it; time and size still show a change made while office wasn't there to count it.
 */
final class FileVersion {
	public function __construct(
		private WriteCounts $writeCounts,
	) {
	}

	public function of(File $file): string {
		return implode('-', [$file->getMTime(), $file->getSize(), $this->writeCounts->of($file->getId())]);
	}

	/** Whether $after is the Version of the same file exactly one write later. */
	public static function isOneWriteLater(string $before, string $after): bool {
		return self::count($after) === self::count($before) + 1;
	}

	private static function count(string $version): int {
		return (int)substr($version, (int)strrpos($version, '-') + 1);
	}
}
