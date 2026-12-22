<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\BackgroundJob;

use OCA\Office\Service\ExpiredLocks;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\TimedJob;
use Psr\Log\LoggerInterface;

/**
 * Retries, once a day, the expired locks ReleaseExpiredLocksJob couldn't release in Files for a
 * day: a lock stuck that long has failed every release since (its storage gone, say). Its row
 * stays, so that it is released once the cause clears. A lock that became stuck since the last
 * retry is reported once, here.
 */
final class RetryStuckLocksJob extends TimedJob {
	/** File IDs named in the stuck-lock error; the rest are counted. */
	private const int LOGGED_FILES = 100;

	public function __construct(
		ITimeFactory $time,
		private ExpiredLocks $expiredLocks,
		private LoggerInterface $logger,
	) {
		parent::__construct($time);
		$this->setInterval(ExpiredLocks::STUCK_AFTER);
		$this->setTimeSensitivity(self::TIME_INSENSITIVE);
	}

	#[\Override]
	protected function run(mixed $argument): void {
		$stuckBefore = $this->time->getTime() - ExpiredLocks::STUCK_AFTER;
		// The job list records a run as it starts, so this is the previous retry's start (0 for none).
		$reportedBefore = $this->getLastRun() - ExpiredLocks::STUCK_AFTER;

		// Stuck since the last retry: reported once, here. First, as the next retry counts them as
		// reported whether or not this one gets to the end.
		$newlyStuck = $this->expiredLocks->release(expiredBefore: $stuckBefore, expiredSince: $reportedBefore);
		if ($newlyStuck !== []) {
			$this->logger->error('Could not release the Files lock on {count} files for a day, among them {fileIds}; retrying once a day. A lock usually goes by itself once its storage is available again; if its storage is available, occ files:lock --unlock <file_id> removes it', [
				// As text: the server puts a context value into the message as it is.
				'fileIds' => implode(', ', array_slice($newlyStuck, 0, self::LOGGED_FILES)),
				'count' => count($newlyStuck),
			]);
		}
		// Stuck before: already reported. Not when the time ran out above: ReleaseExpiredLocksJob goes on
		// with one call only.
		if (!$this->expiredLocks->hasLeftOver()) {
			$this->expiredLocks->release(expiredBefore: $reportedBefore, expiredSince: null);
		}
	}
}
