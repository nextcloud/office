<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Service;

use OCA\Office\Exception\WopiRequestRefused;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Files\File;
use OCP\Files\Lock\OwnerLockedException;
use OCP\Files\NotFoundException;
use OCP\Files\Storage\ISharedStorage;
use OCP\Lock\ILockingProvider;
use OCP\Lock\LockedException;
use OCP\Lock\ManuallyLockedException;
use Psr\Log\LoggerInterface;

/**
 * Lets a short use of a file finish before a save to it. Core refuses to write a file while anyone
 * is reading it, a download included, and Euro-Office sends few refused saves again: 9.3.10 none, its
 * development version only the one on closing (read).
 */
final class ReaderWait {
	/** The first try and 20 more, 250 ms apart: about 5 s, during which the request holds a PHP worker. */
	private const int ATTEMPTS = 21;
	private const int RETRY_MICROSECONDS = 250_000;
	/**
	 * How long the closing save also waits while another save of the file is being written, as a large
	 * file on slow storage takes. With the 5 s above it stays under the 60 s after which nginx gives up
	 * on an answer by default: Euro-Office 9.3.10 would take the save for a failed one and not send it
	 * again (read). The write itself comes on top.
	 */
	private const int SECONDS_BEHIND_A_SAVE = 40;
	/**
	 * When a save gives up with tries left, because a slow database makes each of them take longer:
	 * the 5 s, and one more because the clock has whole seconds. For the closing save they start after
	 * its 40 s, so with a slow database it can wait that long for a download too.
	 */
	private const int SECONDS_FOR_THE_TRIES = 6;
	private const int SECOND = 1_000_000;
	/** A file's time comes from a clock that can lag this much behind: a write just after the turn of a second still gets the old one. */
	private const int CLOCK_LAG_MICROSECONDS = 10_000;

	public function __construct(
		private ILockingProvider $lockingProvider,
		private Sleeper $sleeper,
		private ITimeFactory $time,
		private LoggerInterface $logger,
	) {
	}

	/**
	 * Run $write once $file could be written. If someone gets hold of the file between that moment and
	 * the write, wait again and run it a second time, within the same 5 s. Not more often: core lets the
	 * versions app store a version before it finds the file locked. The closing save waits longer while
	 * another save is being written.
	 *
	 * The file and the rights to it can have changed during a wait: $write looks both up again
	 * (WopiSessionAccess::reread()). No other save of the file runs meanwhile, so that what $write finds
	 * about earlier ones still holds when it writes.
	 *
	 * One save waits for a file at a time, so that many saves of one file don't take up the PHP workers.
	 *
	 * @template T
	 * @param bool $closing whether the editor sends nothing after this save. It may wait beside another
	 *                      one: it holds the newer content, which would be lost if only the other were stored.
	 * @param \Closure(): File $lookUpAgain the same file as it is now: it can be renamed before the second wait
	 * @param \Closure(): T $write
	 * @return T
	 * @throws WopiRequestRefused if the file is still in use after the wait, or another save waits for it
	 * @throws LockedException if someone locked the file in Files: that doesn't pass within seconds
	 */
	public function whenWritable(File $file, bool $closing, \Closure $lookUpAgain, \Closure $write): mixed {
		$until = $this->time->getTime() + ($closing ? self::SECONDS_BEHIND_A_SAVE : 0);
		$tries = $this->hold($file) === null ? 1 : $this->wait($file, 1, $closing, $until);
		for ($writes = 1; ; $writes++) {
			try {
				return $write();
			} catch (LockedException $e) {
				if (self::isSetInFiles($e)) {
					throw $e;
				}
				if ($writes === 2 || $tries >= self::ATTEMPTS) {
					throw WopiRequestRefused::busy('The file is in use', $e);
				}
			} finally {
				$this->letGo($file);
			}
			$file = $lookUpAgain();
			$tries = $this->wait($file, $tries, $closing, $until);
		}
	}

	/**
	 * Waits for the next second if $file was last changed in this one: 1 s at most, for each of the two
	 * times whenWritable() can run the write.
	 *
	 * The versions app tells versions apart by the file's time, in whole seconds. When a write leaves that
	 * time as it was, what it replaces is listed as the current version, and a download of it is cut to the
	 * size of the new content or breaks off. After a wait for another writer that is the likely case.
	 *
	 * Office's own lock keeps other saves out meanwhile, but nobody else: look the file up again afterwards.
	 *
	 * @return bool whether it waited
	 */
	public function untilItsSecondIsOver(File $file): bool {
		$now = $this->time->now();
		$left = ($file->getMTime() + 1 - (int)$now->format('U')) * self::SECOND - (int)$now->format('u') + self::CLOCK_LAG_MICROSECONDS;
		// More than a second: the time is in the future, set by a client or by a server whose clock is ahead.
		// If that second begins before the write, both get the same time after all, which isn't noticed here.
		if ($left <= 0 || $left > self::SECOND + self::CLOCK_LAG_MICROSECONDS) {
			return false;
		}
		$this->sleeper->sleep($left);
		return true;
	}

	/**
	 * Returns once this save holds $file. The place is given back before the write: a save that meets
	 * this one being written may wait for it.
	 *
	 * @param int $tries how many there were before
	 * @param int $until when the closing save stops waiting longer than others for another save; for any
	 *                   other save, when it began to wait
	 * @return int the number of the try that succeeded
	 * @throws WopiRequestRefused
	 */
	private function wait(File $file, int $tries, bool $closing, int $until): int {
		$place = 'office/waiting-save/' . $file->getId() . ($closing ? '/closing' : '');
		try {
			$this->lockingProvider->acquireLock($place, ILockingProvider::LOCK_EXCLUSIVE);
		} catch (LockedException $e) {
			throw WopiRequestRefused::busy('The file is in use, and another save is waiting for it', $e);
		}
		try {
			while (true) {
				$this->sleeper->sleep(self::RETRY_MICROSECONDS);
				$inUse = $this->hold($file);
				if ($closing && $inUse?->getPath() === self::savingKey($file) && $this->time->getTime() < $until) {
					// Doesn't count towards the 5 s, so that a reader can still be waited for afterwards.
					continue;
				}
				$tries++;
				if ($inUse === null) {
					return $tries;
				}
				if ($tries >= self::ATTEMPTS || $this->time->getTime() >= $until + self::SECONDS_FOR_THE_TRIES) {
					throw WopiRequestRefused::busy('The file is in use', $inUse);
				}
			}
		} finally {
			$this->release($place, $file);
		}
	}

	/**
	 * Keeps other saves out, if nobody uses the file. Core's own lock can't do that: the write takes
	 * it itself and would find it taken.
	 *
	 * @return ?LockedException null if this save now holds the file
	 */
	private function hold(File $file): ?LockedException {
		try {
			$this->lockingProvider->acquireLock(self::savingKey($file), ILockingProvider::LOCK_EXCLUSIVE);
		} catch (LockedException $e) {
			return $e;
		}
		$held = false;
		try {
			$inUse = $this->inUse($file);
			$held = $inUse === null;
			return $inUse;
		} finally {
			if (!$held) {
				$this->letGo($file);
			}
		}
	}

	private function letGo(File $file): void {
		$this->release(self::savingKey($file), $file);
	}

	/** The save may be stored by now: that this failed must not tell the editor otherwise. */
	private function release(string $key, File $file): void {
		try {
			$this->lockingProvider->releaseLock($key, ILockingProvider::LOCK_EXCLUSIVE);
		} catch (\Throwable $e) {
			$this->logger->error('Could not release a lock office held while saving file {fileId}: other saves of it can be refused until the server clears old file locks', ['fileId' => $file->getId(), 'exception' => $e]);
		}
	}

	private static function savingKey(File $file): string {
		return 'office/saving/' . $file->getId();
	}

	/**
	 * Asks for the lock a write takes and gives it straight back, rather than trying the write itself:
	 * core lets the versions app store a version before it finds the file locked, on every try.
	 *
	 * Given back as a shared lock, as a write does. The database lock provider keeps shared locks until
	 * the request ends, the one of a write that was locked out too, and loses count when an exclusive lock
	 * on the same file is given back as such: every later write of the request is then locked out, and at
	 * its end the lock of another request can go.
	 */
	private function inUse(File $file): ?LockedException {
		$file = $this->lockedAsAWhole($file);
		try {
			$file->lock(ILockingProvider::LOCK_EXCLUSIVE);
			$file->changeLock(ILockingProvider::LOCK_SHARED);
		} catch (LockedException $e) {
			return $e;
		}
		$file->unlock(ILockingProvider::LOCK_SHARED);
		return null;
	}

	/** Set by a person or an app, as files_lock does, rather than held by a request that is using the file. */
	private static function isSetInFiles(LockedException $e): bool {
		return $e instanceof ManuallyLockedException || $e instanceof OwnerLockedException || $e->getPrevious() instanceof OwnerLockedException;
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
