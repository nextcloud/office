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
	/** Another folder each time means someone keeps moving the document: give up. */
	private const int MAX_FOLDERS = 5;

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
		// Looked up once: after the wait, its path can lead to another folder.
		$id = self::idOf($folder);
		$this->acquire($id, $seconds * self::TRIES_PER_SECOND);
		try {
			return $work();
		} finally {
			$this->release($id);
		}
	}

	/**
	 * As whileHeld(), for work that chooses its folder by what holds once the wait is over: $choose runs
	 * while the folder is held. If it chooses another one, this one is let go and that one held, and it
	 * chooses again. Never two at a time, as two requests could then wait for each other.
	 *
	 * @template T
	 * @param Folder $first the one to hold first
	 * @param \Closure(): Folder $choose
	 * @param \Closure(Folder): T $work given the folder that was chosen, which is held
	 * @param int $seconds the whole wait, for all folders together
	 * @return T
	 * @throws WopiRequestRefused if another request holds a folder for too long, or the choice keeps changing
	 */
	public function whileHeldAsChosen(Folder $first, \Closure $choose, \Closure $work, int $seconds = 30): mixed {
		$held = self::idOf($first);
		$tries = $seconds * self::TRIES_PER_SECOND;
		for ($folders = 1; $folders <= self::MAX_FOLDERS; $folders++) {
			$tries -= $this->acquire($held, $tries) - 1;
			$id = $held;
			try {
				$chosen = $choose();
				$held = self::idOf($chosen);
				if ($held === $id) {
					return $work($chosen);
				}
			} finally {
				$this->release($id);
			}
		}
		throw WopiRequestRefused::unavailable('The folder for the file keeps changing', new LockedException(self::keyOf($held)));
	}

	private function release(int $id): void {
		$this->lockingProvider->releaseLock(self::keyOf($id), ILockingProvider::LOCK_EXCLUSIVE);
	}

	private static function keyOf(int $id): string {
		return 'office/put-relative/' . $id;
	}

	/**
	 * Not Folder::getId(): the parent of a file that is shared by itself is the recipient's folder, but
	 * core gives it the ID of the owner's. Two requests for one folder would then not see each other.
	 */
	private static function idOf(Folder $folder): int {
		$id = $folder->getStorage()->getCache()->getId($folder->getInternalPath());
		return $id !== -1 ? $id : $folder->getId();
	}

	/**
	 * @return int which try got it
	 * @throws WopiRequestRefused
	 */
	private function acquire(int $id, int $attempts): int {
		for ($attempt = 1; ; $attempt++) {
			try {
				$this->lockingProvider->acquireLock(self::keyOf($id), ILockingProvider::LOCK_EXCLUSIVE);
				return $attempt;
			} catch (LockedException $e) {
				if ($attempt >= $attempts) {
					throw WopiRequestRefused::unavailable('The folder for the file is busy', $e);
				}
				$this->sleeper->sleep(intdiv(1_000_000, self::TRIES_PER_SECOND));
			}
		}
	}
}
