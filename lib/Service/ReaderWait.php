<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Service;

use OCP\Files\File;
use OCP\Files\NotFoundException;
use OCP\Files\Storage\ISharedStorage;
use OCP\Lock\ILockingProvider;
use OCP\Lock\LockedException;

/**
 * Lets a short use of a file finish before a save to it. Core refuses to write a file while anyone
 * is reading it, a download included, and Euro-Office doesn't send a refused save again.
 */
final class ReaderWait {
	/** The first try and 20 more, 250 ms apart: 5 s at most, during which the request holds a PHP worker. */
	private const int ATTEMPTS = 21;
	private const int RETRY_MICROSECONDS = 250_000;

	public function __construct(
		private Sleeper $sleeper,
	) {
	}

	/**
	 * Run $write once $file could be written. If someone gets hold of the file between that moment and
	 * the write, wait again and run it a second time, within the same 5 s. Not more often: core lets the
	 * versions app store a version before it finds the file locked.
	 *
	 * The file and the rights to it can have changed during a wait: $write looks both up again
	 * (WopiSessionAccess::reread()).
	 *
	 * @template T
	 * @param \Closure(bool): T $write gets whether it had to wait
	 * @return T
	 * @throws LockedException if the file is still in use after the wait
	 */
	public function whenWritable(File $file, \Closure $write): mixed {
		$tries = $this->untilWritable($file, 1);
		try {
			return $write($tries > 1);
		} catch (LockedException $e) {
			if ($tries >= self::ATTEMPTS) {
				throw $e;
			}
		}
		$this->sleeper->sleep(self::RETRY_MICROSECONDS);
		$this->untilWritable($file, $tries + 1);
		return $write(true);
	}

	/**
	 * Returns once $file could be written. It asks for the lock a write takes and gives it straight
	 * back, rather than trying the write itself: core lets the versions app store a version before it
	 * finds the file locked, on every try.
	 *
	 * @param int $attempt the number of the first try
	 * @return int the number of the try that succeeded
	 * @throws LockedException if the file is still in use after the last try
	 */
	private function untilWritable(File $file, int $attempt): int {
		$file = $this->lockedAsAWhole($file);
		for (; ; $attempt++) {
			try {
				$file->lock(ILockingProvider::LOCK_EXCLUSIVE);
				$file->unlock(ILockingProvider::LOCK_EXCLUSIVE);
				return $attempt;
			} catch (LockedException $e) {
				if ($attempt >= self::ATTEMPTS) {
					throw $e;
				}
				$this->sleeper->sleep(self::RETRY_MICROSECONDS);
			}
		}
	}

	/**
	 * For a file that is shared by itself, its owner's node. Through the share, core locks the file and
	 * then its owner's folder, and keeps the first lock when the second fails: every later try would
	 * then fail on our own lock.
	 */
	private function lockedAsAWhole(File $file): File {
		$storage = $file->getStorage();
		if ($file->getInternalPath() !== '' || !$storage->instanceOfStorage(ISharedStorage::class)) {
			return $file;
		}
		try {
			$node = $storage->getShare()->getNode();
		} catch (NotFoundException) {
			return $file;
		}
		return $node instanceof File ? $node : $file;
	}
}
