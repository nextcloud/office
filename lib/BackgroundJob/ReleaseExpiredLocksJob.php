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

/**
 * Removes expired WOPI locks and releases their locks in Files. An editor that stops refreshing a
 * lock, such as one that crashed, leaves the file locked in Files until this runs. A lock it can't
 * release for a day is left to RetryStuckLocksJob.
 */
final class ReleaseExpiredLocksJob extends TimedJob {
	public function __construct(
		ITimeFactory $time,
		private ExpiredLocks $expiredLocks,
	) {
		parent::__construct($time);
		$this->setInterval(5 * 60);
	}

	#[\Override]
	protected function run(mixed $argument): void {
		// Each step only once the one before is done: what is left over then goes on in the next run.
		$this->expiredLocks->releaseLeftOver();
		if ($this->expiredLocks->hasLeftOver()) {
			return;
		}

		$now = $this->time->getTime();
		$stuckBefore = $now - ExpiredLocks::STUCK_AFTER;
		// Locks that expired since the last run started (the job list records the start, so this is
		// the previous run's) are tried for the first time, however long ago that was: cron may have
		// been down for days. A last run ahead of the clock (the clock went back) counts as a day ago.
		$lastRun = $this->getLastRun();
		$firstTrySince = $lastRun <= $now ? $lastRun : $stuckBefore;
		$this->expiredLocks->release(expiredBefore: null, expiredSince: $firstTrySince);
		// The rest have been tried. A release that fails with an error warns, with its cause, the first
		// time and at the daily retry (RetryStuckLocksJob); the tries in between log it at debug, or the
		// warnings for one file would bury the rest.
		if ($firstTrySince > $stuckBefore && !$this->expiredLocks->hasLeftOver()) {
			$this->expiredLocks->release(expiredBefore: $firstTrySince, expiredSince: $stuckBefore, logErrors: false);
		}
	}
}
