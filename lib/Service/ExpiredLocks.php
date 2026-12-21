<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Service;

use OCA\Office\Db\WopiLockMapper;

/**
 * Expired WOPI locks: their Files locks released, then their rows removed (ReleaseExpiredLocksJob
 * every few minutes, RetryStuckLocksJob once a day for the stuck ones).
 */
final class ExpiredLocks {
	/** A lock not released this long after it expired is stuck: retried once a day, not every run. */
	public const int STUCK_AFTER = 24 * 60 * 60;
	private const int BATCH_SIZE = 100;

	public function __construct(
		private WopiLockMapper $locks,
		private FilesLockMirror $filesLock,
		private int $batchSize = self::BATCH_SIZE,
	) {
	}

	/**
	 * Releases the expired locks in the given window, then removes their rows. A row is removed
	 * only once its Files lock is released; one that couldn't be is kept for the next try. Paging
	 * by row ID gets past those. There are at most as many expired locks as files being edited, so
	 * each call takes them all.
	 *
	 * @param bool $logErrors false to log a release's error at debug (FilesLockMirror::release())
	 * @return list<int> the files whose lock could not be released
	 */
	public function release(?int $expiredBefore, ?int $expiredSince, bool $logErrors = true): array {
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
