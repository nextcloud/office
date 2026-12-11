<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\BackgroundJob;

use OCA\Office\Db\WopiLockMapper;
use OCA\Office\Db\WopiMapper;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\TimedJob;

final class CleanupJob extends TimedJob {
	private const int BATCH_SIZE = 500;
	// Seconds one run may spend deleting, as the server's own long-running jobs allow themselves.
	// Rows left over are picked up next hour.
	private const int TIME_BUDGET = 15;

	public function __construct(
		ITimeFactory $time,
		private WopiMapper $wopiMapper,
		private WopiLockMapper $wopiLockMapper,
		private int $batchSize = self::BATCH_SIZE,
		private int $timeBudget = self::TIME_BUDGET,
	) {
		parent::__construct($time);
		$this->setInterval(3600); // run hourly
		// Housekeeping: a run may take its whole time budget, so it can wait for a quiet hour.
		$this->setTimeSensitivity(self::TIME_INSENSITIVE);
	}

	#[\Override]
	protected function run(mixed $argument): void {
		$deadline = $this->time->getTime() + $this->timeBudget;

		// Locks first: there are at most as many as files being edited, so they can't starve tokens.
		$this->deleteUntilDone(
			fn (int $limit): array => $this->wopiLockMapper->getExpiredLockIds($limit),
			fn (array $ids) => $this->wopiLockMapper->deleteExpiredByIds($ids),
			$deadline,
		);
		$this->deleteUntilDone(
			fn (int $limit): array => $this->wopiMapper->getExpiredTokenIds($limit),
			fn (array $ids) => $this->wopiMapper->deleteByIds($ids),
			$deadline,
		);
	}

	/**
	 * Delete expired rows a batch at a time until none are left or the deadline has passed. Each
	 * table gets at least one batch per run.
	 *
	 * @param callable(int): int[] $expiredIds
	 * @param callable(int[]): void $delete
	 */
	private function deleteUntilDone(callable $expiredIds, callable $delete, int $deadline): void {
		do {
			$ids = $expiredIds($this->batchSize);
			if ($ids === []) {
				return;
			}
			$delete($ids);
		} while ($this->time->getTime() < $deadline);
	}
}
