<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\BackgroundJob;

use OCA\Office\AppInfo\Application;
use OCA\Office\Db\WriteCounts;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\TimedJob;
use OCP\Files\Cache\ICacheEntry;
use OCP\Files\Cache\IFileAccess;
use OCP\IAppConfig;

/**
 * Drops the write counts of files that are gone for good. Once a day, rather than when a file is
 * deleted: the server reports a file moved to another storage as removed too.
 */
final class ForgetRemovedFilesJob extends TimedJob {
	private const string CONTINUE_AFTER = 'forget_removed_files_after';
	private const int BATCH_SIZE = 500;
	/** Seconds one run may take. The next one goes on where it stopped. */
	private const int TIME_BUDGET = 15;

	public function __construct(
		ITimeFactory $time,
		private WriteCounts $writeCounts,
		private IFileAccess $fileAccess,
		private IAppConfig $appConfig,
	) {
		parent::__construct($time);
		$this->setInterval(24 * 3600);
		$this->setTimeSensitivity(self::TIME_INSENSITIVE);
	}

	#[\Override]
	protected function run(mixed $argument): void {
		$deadline = $this->time->getTime() + self::TIME_BUDGET;
		$after = $this->appConfig->getValueInt(Application::APP_ID, self::CONTINUE_AFTER, lazy: true);
		do {
			$fileIds = $this->writeCounts->fileIdsAfter($after, self::BATCH_SIZE);
			if ($fileIds === []) {
				$after = 0;
				break;
			}
			$existing = array_map(static fn (ICacheEntry $entry): int => $entry->getId(), $this->fileAccess->getByFileIds($fileIds));
			$gone = array_values(array_diff($fileIds, $existing));
			if ($gone !== []) {
				$this->writeCounts->forget($gone);
			}
			$after = $fileIds[count($fileIds) - 1];
		} while ($this->time->getTime() < $deadline);
		$this->appConfig->setValueInt(Application::APP_ID, self::CONTINUE_AFTER, $after, lazy: true);
	}
}
