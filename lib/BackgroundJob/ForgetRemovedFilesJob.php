<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\BackgroundJob;

use OCA\Office\Db\WriteCounts;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\TimedJob;
use OCP\Files\Cache\ICacheEntry;
use OCP\Files\Cache\IFileAccess;

/**
 * Drops the write counts of files that are gone for good. Once a day, rather than when a file is
 * deleted: the server reports a file moved to another storage as removed too.
 */
final class ForgetRemovedFilesJob extends TimedJob {
	private const int BATCH_SIZE = 500;

	public function __construct(
		ITimeFactory $time,
		private WriteCounts $writeCounts,
		private IFileAccess $fileAccess,
	) {
		parent::__construct($time);
		$this->setInterval(24 * 3600);
		$this->setTimeSensitivity(self::TIME_INSENSITIVE);
	}

	#[\Override]
	protected function run(mixed $argument): void {
		$after = 0;
		while (($fileIds = $this->writeCounts->fileIdsAfter($after, self::BATCH_SIZE)) !== []) {
			$existing = array_map(static fn (ICacheEntry $entry): int => $entry->getId(), $this->fileAccess->getByFileIds($fileIds));
			$gone = array_values(array_diff($fileIds, $existing));
			if ($gone !== []) {
				$this->writeCounts->forget($gone);
			}
			$after = $fileIds[count($fileIds) - 1];
		}
	}
}
