<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\BackgroundJob;

use OCA\Office\AppInfo\Application;
use OCA\Office\Db\WopiLockMapper;
use OCA\Office\Service\FilesLockMirror;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\TimedJob;
use OCP\IAppConfig;
use Psr\Log\LoggerInterface;

/**
 * Removes expired WOPI locks and releases their locks in Files. An editor that stops refreshing a
 * lock, such as one that crashed, leaves the file locked in Files until this runs.
 */
final class ReleaseExpiredLocksJob extends TimedJob {
	private const int BATCH_SIZE = 100;
	/** A lock not released this long after it expired is stuck: retried once a day, not every run. */
	private const int STUCK_AFTER = 24 * 60 * 60;
	/** When stuck locks were last retried. */
	private const string STUCK_RETRIED_AT_CONFIG = 'stuck_locks_retried_at';
	/** File IDs named in the stuck-lock error; the rest are counted. */
	private const int LOGGED_FILES = 100;

	public function __construct(
		ITimeFactory $time,
		private WopiLockMapper $locks,
		private FilesLockMirror $filesLock,
		private IAppConfig $appConfig,
		private LoggerInterface $logger,
		private int $batchSize = self::BATCH_SIZE,
	) {
		parent::__construct($time);
		$this->setInterval(5 * 60);
	}

	#[\Override]
	protected function run(mixed $argument): void {
		$now = $this->time->getTime();
		$stuckBefore = $now - self::STUCK_AFTER;
		// A release that fails with an error warns, with its cause, the first time it's tried, and
		// at the daily retry; the tries every run in between log it at debug, or the warnings for
		// one file would bury the rest. Locks that expired since the last run started (the job list
		// records the start, so this is the previous run's) are tried for the first time. A last run
		// ahead of the clock (the clock went back) or none at all: every lock is, as if for the first.
		$lastRun = $this->getLastRun();
		$firstTrySince = $lastRun <= $now ? max($lastRun, $stuckBefore) : $stuckBefore;
		$this->releaseExpired(expiredBefore: null, expiredSince: $firstTrySince);
		$this->releaseExpired(expiredBefore: $firstTrySince, expiredSince: $stuckBefore, logErrors: false);

		// A lock stuck that long has failed every release since (its storage gone, say). Its row
		// stays, so that it is released once the cause clears, but it is retried only once a day.
		$lastRetry = $this->appConfig->getValueInt(Application::APP_ID, self::STUCK_RETRIED_AT_CONFIG, lazy: true);
		if ($lastRetry > $stuckBefore && $lastRetry <= $now) {
			return;
		}
		// A last retry ahead of the clock (the clock went back) counts as now's.
		$reportedBefore = min($lastRetry, $now) - self::STUCK_AFTER;

		// Stuck before the last retry: already reported.
		$this->releaseExpired(expiredBefore: $reportedBefore, expiredSince: null);
		// Stuck since: reported once, here.
		$newlyStuck = $this->releaseExpired(expiredBefore: $stuckBefore, expiredSince: $reportedBefore);
		if ($newlyStuck !== []) {
			$this->logger->error('Could not release the Files lock on {count} files for a day, among them {fileIds}; retrying once a day. To remove one by hand: occ files:lock --unlock <file_id>', [
				// As text: the server puts a context value into the message as it is.
				'fileIds' => implode(', ', array_slice($newlyStuck, 0, self::LOGGED_FILES)),
				'count' => count($newlyStuck),
			]);
		}
		// Only once both passes are done: a run that fails part way is run again, not skipped.
		$this->appConfig->setValueInt(Application::APP_ID, self::STUCK_RETRIED_AT_CONFIG, $now, lazy: true);
	}

	/**
	 * Releases the expired locks in the given window, then removes their rows. A row is removed
	 * only once its Files lock is released; one that couldn't be is kept for the next try. Paging
	 * by row ID gets past those. There are at most as many expired locks as files being edited, so
	 * each call takes them all.
	 *
	 * @return list<int> the files whose lock could not be released
	 */
	private function releaseExpired(?int $expiredBefore, ?int $expiredSince, bool $logErrors = true): array {
		$unreleased = [];
		$after = 0;
		do {
			$expired = $this->locks->getExpiredLocks($after, $this->batchSize, $expiredBefore, $expiredSince);
			$released = [];
			foreach ($expired as $id => $fileId) {
				if ($this->filesLock->release($fileId, $logErrors)) {
					$released[] = $id;
				} else {
					$unreleased[] = $fileId;
				}
				$after = $id;
			}
			$this->locks->deleteExpiredByIds($released);
		} while (count($expired) === $this->batchSize);
		return $unreleased;
	}
}
