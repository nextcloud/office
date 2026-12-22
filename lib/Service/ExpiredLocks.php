<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Service;

use OCA\Office\AppInfo\Application;
use OCA\Office\Db\WopiLockMapper;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IAppConfig;

/**
 * Expired WOPI locks: their Files locks released, then their rows removed (ReleaseExpiredLocksJob
 * every few minutes, RetryStuckLocksJob once a day for the stuck ones).
 */
final class ExpiredLocks {
	/** A lock not released this long after it expired is stuck: retried once a day, not every run. */
	public const int STUCK_AFTER = 24 * 60 * 60;
	private const int BATCH_SIZE = 100;

	/** Seconds one call may take: a killed job stays reserved for hours, and nothing is released meanwhile. */
	private const int TIME_BUDGET = 15;

	/** Where a call that ran out of time stopped, and what it was called with. */
	private const string LEFT_OVER = 'release_expired_locks_left_over';

	public function __construct(
		private WopiLockMapper $locks,
		private FilesLockMirror $filesLock,
		private ITimeFactory $time,
		private IAppConfig $appConfig,
		private int $batchSize = self::BATCH_SIZE,
		private int $timeBudget = self::TIME_BUDGET,
	) {
	}

	/**
	 * Releases the expired locks in the given window, then removes their rows. A row is removed
	 * only once its Files lock is released; one that couldn't be is kept for the next try. Paging
	 * by row ID gets past those. What the time budget leaves is for releaseLeftOver().
	 *
	 * @param bool $logErrors false to log a release's error at debug (FilesLockMirror::release())
	 * @return list<int> the files whose lock could not be released
	 */
	public function release(?int $expiredBefore, ?int $expiredSince, bool $logErrors = true): array {
		return $this->releaseAfter(0, $expiredBefore, $expiredSince, $logErrors);
	}

	/**
	 * Goes on with a call that ran out of time, where it stopped. Starting again instead would never
	 * get past locks that take long to fail, or back to those whose window has passed.
	 */
	public function releaseLeftOver(): void {
		$leftOver = $this->leftOver();
		if ($leftOver === null) {
			return;
		}
		$this->releaseAfter($leftOver['after'], $leftOver['before'], $leftOver['since'], $leftOver['logErrors']);
		if ($this->leftOver() === $leftOver) {
			// It got to the end: had the time run out again, it would have moved on.
			$this->appConfig->deleteKey(Application::APP_ID, self::LEFT_OVER);
		}
	}

	public function hasLeftOver(): bool {
		return $this->leftOver() !== null;
	}

	/** @return array{after: int, before: ?int, since: ?int, logErrors: bool}|null */
	private function leftOver(): ?array {
		/** @var array{after: int, before: ?int, since: ?int, logErrors: bool}|null */
		return $this->appConfig->getValueArray(Application::APP_ID, self::LEFT_OVER, lazy: true) ?: null;
	}

	/** @return list<int> the files whose lock could not be released */
	private function releaseAfter(int $after, ?int $before, ?int $since, bool $logErrors): array {
		$deadline = $this->time->getTime() + $this->timeBudget;
		$unreleased = [];
		do {
			$expired = $this->locks->getExpiredLocks($after, $this->batchSize, $before, $since);
			foreach ($expired as $id => $fileId) {
				if ($this->filesLock->release($fileId, $logErrors)) {
					// At once: a session can begin and end on the file while the rest are released, and
					// if its release fails, the row has to stay.
					$this->locks->deleteExpiredByIds([$id]);
				} else {
					$unreleased[] = $fileId;
				}
				$after = $id;

				if ($this->time->getTime() >= $deadline) {
					$this->appConfig->setValueArray(Application::APP_ID, self::LEFT_OVER, ['after' => $after, 'before' => $before, 'since' => $since, 'logErrors' => $logErrors], lazy: true);
					return $unreleased;
				}
			}
		} while (count($expired) === $this->batchSize);

		return $unreleased;
	}
}
