<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Service;

use OCA\Office\Exception\WopiRequestRefused;
use OCP\Files\Folder;
use OCP\Lock\ILockingProvider;
use OCP\Lock\LockedException;

/**
 * Holds a folder while office picks a name in it and puts a file there: Folder::newFile() and
 * File::move() write over a file that already has the name. Only office's own requests wait for
 * each other; other apps and sync clients don't take this lock.
 */
final class FolderLock {
	/**
	 * Requests into one folder queue behind each other: 30 s (120 tries, 250 ms apart) is a
	 * request's whole wait, not a wait per holder. Then 503, which Euro-Office reports as a failed
	 * save without retrying.
	 */
	private const int ATTEMPTS = 120;
	private const int RETRY_MICROSECONDS = 250_000;

	public function __construct(
		private ILockingProvider $lockingProvider,
		private Sleeper $sleeper,
	) {
	}

	/**
	 * @template T
	 * @param \Closure(): T $work short: other requests wait for it
	 * @return T
	 * @throws WopiRequestRefused if another request holds the folder for too long
	 */
	public function whileHeld(Folder $folder, \Closure $work): mixed {
		$key = 'office/put-relative/' . $folder->getId();
		$this->acquire($key);
		try {
			return $work();
		} finally {
			$this->lockingProvider->releaseLock($key, ILockingProvider::LOCK_EXCLUSIVE);
		}
	}

	/** @throws WopiRequestRefused */
	private function acquire(string $key): void {
		for ($attempt = 1; ; $attempt++) {
			try {
				$this->lockingProvider->acquireLock($key, ILockingProvider::LOCK_EXCLUSIVE);
				return;
			} catch (LockedException $e) {
				if ($attempt >= self::ATTEMPTS) {
					throw WopiRequestRefused::unavailable('The folder for the file is busy', $e);
				}
				$this->sleeper->sleep(self::RETRY_MICROSECONDS);
			}
		}
	}
}
