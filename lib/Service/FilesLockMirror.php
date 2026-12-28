<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Service;

use OCA\Office\AppInfo\Application;
use OCA\Office\Db\WopiLockMapper;
use OCP\Files\Cache\IFileAccess;
use OCP\Files\File;
use OCP\Files\IRootFolder;
use OCP\Files\Lock\ILock;
use OCP\Files\Lock\ILockManager;
use OCP\Files\Lock\LockContext;
use OCP\Files\Lock\OwnerLockedException;
use OCP\IUserSession;
use OCP\PreConditionNotMetException;
use Psr\Log\LoggerInterface;

/**
 * Shows a WOPI lock in Files: while an editing session holds one on a file, the file also carries
 * a Files app lock owned by this app, so other apps and clients see it as being edited and can't
 * write over it. This app's own writes run in that lock's scope (WopiController::writeWithLock).
 *
 * The Files lock follows the WOPI lock rows: it's taken after a row is written and released after
 * one is removed. Every editing session on a file shares the one Files lock, so a release checks
 * again for a live row afterwards, in case a LOCK took the file in between, and a hold checks
 * that its row is still live, in case an UNLOCK ended it, rather than ordering the two with a
 * lock of their own. Without a lock provider (files_lock disabled) nothing is done.
 */
final class FilesLockMirror {
	/** More locks of this app's than concurrent holds can leave on one file; one more unlock that succeeds means something keeps adding them. */
	private const MAX_UNLOCKS = 5;
	/** Sessions beginning and ending on one file faster than a hold can follow them: give up and say so. */
	private const MAX_TAKE_BACKS = 3;

	private const int BATCH_SIZE = 500;
	/** Files named in a log line, which says how many there are in all. */
	private const int LOGGED_FILES = 100;

	public function __construct(
		private ILockManager $lockManager,
		private IRootFolder $rootFolder,
		private WopiLockMapper $locks,
		private LoggerInterface $logger,
		private IUserSession $userSession,
		private IFileAccess $fileAccess,
		private LogThrottle $logThrottle,
	) {
	}

	/**
	 * Whether a Files lock keeps a save from going through. files_lock's storage wrapper checks a
	 * save against the user the request acts as ($actingUid, null for none): another user's lock
	 * or another app's stops it, that user's own lock doesn't, and a WebDAV token lock never does.
	 * CheckFileInfo's UserCanWrite and hold() both go by this, through stopsSavesNow().
	 */
	public static function stopsSaves(ILock $lock, ?string $actingUid): bool {
		return match ($lock->getType()) {
			ILock::TYPE_USER => $lock->getOwner() !== $actingUid,
			ILock::TYPE_APP => $lock->getOwner() !== Application::APP_ID,
			default => false,
		};
	}

	/** stopsSaves() for the user this request acts as, the one files_lock checks a save against. */
	public function stopsSavesNow(ILock $lock): bool {
		return self::stopsSaves($lock, $this->actingUid());
	}

	/** Share sessions and per-user encryption keys act as no one (WopiUserScope). */
	private function actingUid(): ?string {
		return $this->userSession->getUser()?->getUID();
	}

	/**
	 * Takes this app's Files lock on the file, or extends it. A Files lock that doesn't stop this
	 * request's saves (stopsSavesNow()) stays as it is, and the file goes without this app's.
	 *
	 * @return bool false when a Files lock on the file stops the editor's saves
	 */
	public function hold(File $file): bool {
		return $this->holdAt($file, 0);
	}

	/**
	 * @param int $depth how many take-backs this hold is into: each is a hold of its own, checked
	 *                   the same way, and there are at most MAX_TAKE_BACKS
	 */
	private function holdAt(File $file, int $depth): bool {
		if (!$this->lockManager->isLockProviderAvailable()) {
			return true;
		}

		try {
			$this->lockManager->lock(new LockContext($file, ILock::TYPE_APP, Application::APP_ID));
		} catch (OwnerLockedException $e) {
			return !$this->stopsSavesNow($e->getLock());
		} catch (\Throwable $e) {
			// files_lock refuses a session without Update on the file, with an exception of its own.
			// The WOPI lock is granted all the same, as it was before Files showed it.
			$context = ['fileId' => $file->getId(), 'error' => ErrorKind::of($e)];
			// An editor renewing its lock comes here every few minutes.
			if ($this->logThrottle->allows('files-lock-failed-' . $file->getId(), 86400)) {
				$this->logger->warning('Could not lock file {fileId} in Files for an editing session (repeats within a day are logged at debug level)', $context);
			} else {
				$this->logger->debug('Could not lock file {fileId} in Files for an editing session', $context);
			}
			return true;
		}

		// An UNLOCK may have ended the session between its lock row and here, and released the
		// file before this took it: let go again, or the lock would stay with no session behind it.
		// release() does the same check the other way round, so one of the two sees the other.
		try {
			if (!$this->hasLiveLock($file->getId())) {
				if (!$this->unlockAll($file)) {
					$this->logger->warning('The Files lock on file {fileId} is still there after {count} unlocks', ['fileId' => $file->getId(), 'count' => self::MAX_UNLOCKS + 1]);
				}
				// All office sessions on a file share the one Files lock: a session that began
				// meanwhile had its LOCK extend the lock just removed. Take it back for that session,
				// as a hold of its own, so that an UNLOCK ending that session too is seen as well.
				if ($this->hasLiveLock($file->getId()) && ($depth >= self::MAX_TAKE_BACKS || !$this->holdAt($file, $depth + 1))) {
					// Someone else locked the file in between, or sessions keep beginning and ending:
					// the session goes on without this app's lock.
					$this->logger->warning('Could not take back the Files lock on file {fileId} for a session that began meanwhile', ['fileId' => $file->getId()]);
				}
			}
		} catch (\Throwable $e) {
			$this->logger->warning('Could not check the lock on file {fileId} after locking it in Files', ['fileId' => $file->getId(), 'error' => ErrorKind::of($e)]);
		}
		return true;
	}

	/**
	 * Releases this app's Files lock on the file, unless a WOPI lock on it is live again.
	 *
	 * @return bool false when the lock could not be released: a caller that can retry keeps its
	 *              WOPI lock row until it can, and reports a lock that stays stuck. A lock that
	 *              won't go isn't logged here, as a retrying caller would log it every time. An
	 *              error is logged with its cause: as a warning, or with $logErrors false, for a
	 *              caller that retries often and warns only now and then, at debug.
	 */
	public function release(int $fileId, bool $logErrors = true): bool {
		return $this->releaseFile($fileId, keepForLiveLock: true, logErrors: $logErrors);
	}

	/**
	 * Releases this app's Files lock on deleted files, never taking it back: their sessions are over.
	 *
	 * @param int[] $fileIds
	 * @return list<int> the files whose lock could not be released
	 */
	public function releaseDeleted(array $fileIds): array {
		return array_values(array_filter($fileIds, fn (int $fileId): bool => !$this->releaseFile($fileId, keepForLiveLock: false)));
	}

	/**
	 * Releases this app's Files lock on every file with a WOPI lock row, expired or not, and leaves
	 * the rows. For when this app is disabled: nothing would release them later.
	 */
	public function releaseAll(): void {
		if (!$this->lockManager->isLockProviderAvailable()) {
			return;
		}

		$after = 0;
		$unreleased = 0;
		$named = [];
		do {
			$locked = $this->locks->lockedFileIds($after, self::BATCH_SIZE);
			foreach ($locked as $id => $fileId) {
				if (!$this->releaseFile($fileId, keepForLiveLock: false)) {
					$unreleased++;
					if (count($named) < self::LOGGED_FILES) {
						$named[] = $fileId;
					}
				}
				$after = $id;
			}
		} while (count($locked) === self::BATCH_SIZE);

		if ($unreleased > 0) {
			$this->logger->warning('Could not release the Files lock on {count} files, among them {fileIds}. To remove one by hand once its storage is available: occ files:lock --unlock <file_id>', [
				'count' => $unreleased,
				'fileIds' => implode(', ', $named),
			]);
		}
	}

	/** Whether an editing session holds the file. The lock office takes for a save isn't one, and is never held in Files. */
	private function hasLiveLock(int $fileId): bool {
		$lock = $this->locks->findByFileId($fileId);
		return $lock !== null && !$lock->isExpired() && !SaveLock::isOffices($lock->getLockId());
	}

	/**
	 * Unlocks until no lock of this app's is left. files_lock reads, then inserts, with no unique
	 * index on the file, so two holds at once can leave two locks; each unlock removes one.
	 */
	private function unlockAll(File $file): bool {
		for ($i = 0; $i <= self::MAX_UNLOCKS; $i++) {
			try {
				$this->lockManager->unlock(new LockContext($file, ILock::TYPE_APP, Application::APP_ID));
			} catch (PreConditionNotMetException) {
				// None left, or the file's lock is now someone else's.
				return true;
			}
		}
		return false;
	}

	private function releaseFile(int $fileId, bool $keepForLiveLock, bool $logErrors = true): bool {
		if (!$this->lockManager->isLockProviderAvailable()) {
			return true;
		}

		try {
			$file = $this->rootFolder->getFirstNodeById($fileId);
			if (!$file instanceof File) {
				// Gone for good only if the file cache doesn't know it either. A storage that is unavailable
				// or a team folder's trash isn't mounted, and the file comes back with its Files lock.
				return $this->fileAccess->getByFileId($fileId) === null;
			}
			if (!$this->unlockAll($file)) {
				return false;
			}
			if ($keepForLiveLock && $this->hasLiveLock($fileId)) {
				$this->hold($file);
			}
			return true;
		} catch (\Throwable $e) {
			// One file's failure mustn't stop the job or the listener releasing the rest.
			$context = ['fileId' => $fileId, 'error' => ErrorKind::of($e)];
			if ($logErrors) {
				$this->logger->warning('Could not release the Files lock on file {fileId}', $context);
			} else {
				$this->logger->debug('Could not release the Files lock on file {fileId}', $context);
			}
			return false;
		}
	}
}
