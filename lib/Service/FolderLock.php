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
	private const int TRIES_PER_SECOND = 4;

	public function __construct(
		private ILockingProvider $lockingProvider,
		private Sleeper $sleeper,
	) {
	}

	/**
	 * @template T
	 * @param \Closure(): T $work short: other requests wait for it
	 * @param int $seconds the request's whole wait, not a wait per request before it. Then 503, which
	 *                     Euro-Office reports as a failed save without retrying.
	 * @return T
	 * @throws WopiRequestRefused if another request holds the folder for too long
	 */
	public function whileHeld(Folder $folder, \Closure $work, int $seconds = 30): mixed {
		$key = 'office/put-relative/' . self::idOf($folder);
		$this->acquire($key, $seconds * self::TRIES_PER_SECOND);
		try {
			return $work();
		} finally {
			$this->lockingProvider->releaseLock($key, ILockingProvider::LOCK_EXCLUSIVE);
		}
	}

	/**
	 * Not Folder::getId(): the parent of a file that is shared by itself is the recipient's folder, but
	 * core gives it the ID of the owner's. Two requests for one folder would then not see each other.
	 */
	private static function idOf(Folder $folder): int {
		$id = $folder->getStorage()->getCache()->getId($folder->getInternalPath());
		return $id !== -1 ? $id : $folder->getId();
	}

	/** @throws WopiRequestRefused */
	private function acquire(string $key, int $attempts): void {
		for ($attempt = 1; ; $attempt++) {
			try {
				$this->lockingProvider->acquireLock($key, ILockingProvider::LOCK_EXCLUSIVE);
				return;
			} catch (LockedException $e) {
				if ($attempt >= $attempts) {
					throw WopiRequestRefused::unavailable('The folder for the file is busy', $e);
				}
				$this->sleeper->sleep(intdiv(1_000_000, self::TRIES_PER_SECOND));
			}
		}
	}
}
