<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Service;

use OCA\Office\AppInfo\Application;
use OCA\Office\Db\WopiLockMapper;
use OCP\Files\File;
use OCP\Files\IRootFolder;
use OCP\Files\Lock\ILock;
use OCP\Files\Lock\ILockManager;
use OCP\Files\Lock\LockContext;
use OCP\Files\Lock\OwnerLockedException;
use OCP\PreConditionNotMetException;
use Psr\Log\LoggerInterface;

/**
 * Shows a WOPI lock in Files: while an editing session holds one on a file, the file also carries
 * a Files app lock owned by this app, so other apps and clients see it as being edited and can't
 * write over it. This app's own writes run in that lock's scope (WopiController::writeWithLock).
 *
 * The Files lock follows the WOPI lock rows: it's taken after a row is written and released after
 * one is removed. Every editing session on a file shares the one Files lock, so a release checks
 * again for a live row afterwards, in case a LOCK took the file in between, rather than ordering
 * the two with a lock of its own. Without a lock provider (files_lock disabled) nothing is done.
 */
final class FilesLockMirror {
	/** More locks of this app's than concurrent holds can leave on one file. */
	private const MAX_UNLOCKS = 5;

	private const int BATCH_SIZE = 500;

	public function __construct(
		private ILockManager $lockManager,
		private IRootFolder $rootFolder,
		private WopiLockMapper $locks,
		private LoggerInterface $logger,
	) {
	}

	/**
	 * Whether a Files lock keeps the editing user from saving. Another user's lock or another app's
	 * does; the editor's own doesn't, nor does a WebDAV token lock, which files_lock's storage
	 * wrapper lets writes through. CheckFileInfo's UserCanWrite and hold() both go by this.
	 */
	public static function stopsSaves(ILock $lock, ?string $editorUid): bool {
		return match ($lock->getType()) {
			ILock::TYPE_USER => $lock->getOwner() !== $editorUid,
			ILock::TYPE_APP => $lock->getOwner() !== Application::APP_ID,
			default => false,
		};
	}

	/**
	 * Takes this app's Files lock on the file, or extends it. A Files lock that doesn't stop the
	 * editor's saves (stopsSaves()) stays as it is, and the file goes without this app's.
	 *
	 * @param string|null $editorUid the editing user, null for a guest
	 * @return bool false when a Files lock on the file stops the editor's saves
	 */
	public function hold(File $file, ?string $editorUid): bool {
		if (!$this->lockManager->isLockProviderAvailable()) {
			return true;
		}

		try {
			$this->lockManager->lock(new LockContext($file, ILock::TYPE_APP, Application::APP_ID));
		} catch (OwnerLockedException $e) {
			return !self::stopsSaves($e->getLock(), $editorUid);
		} catch (\Throwable $e) {
			// files_lock refuses a session without Update on the file, with an exception of its own.
			// The WOPI lock is granted all the same, as it was before Files showed it.
			$this->logger->warning('Could not lock file {fileId} in Files for an editing session', ['fileId' => $file->getId(), 'exception' => $e]);
			return true;
		}

		// An UNLOCK may have ended the session between its lock row and here, and released the
		// file before this took it: let go again, or the lock would stay with no session behind it.
		// release() does the same check the other way round, so one of the two sees the other.
		try {
			$lock = $this->locks->findByFileId($file->getId());
			if ($lock === null || $lock->isExpired()) {
				$this->unlockAll($file);
			}
		} catch (\Throwable $e) {
			$this->logger->warning('Could not check the lock on file {fileId} after locking it in Files', ['fileId' => $file->getId(), 'exception' => $e]);
		}
		return true;
	}

	/**
	 * Releases this app's Files lock on the file, unless a WOPI lock on it is live again.
	 *
	 * @return bool false when the lock could not be released: a caller that can retry keeps its
	 *              WOPI lock row until it can
	 */
	public function release(int $fileId): bool {
		return $this->releaseFile($fileId, keepForLiveLock: true);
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
		do {
			$locked = $this->locks->lockedFileIds($after, self::BATCH_SIZE);
			foreach ($locked as $id => $fileId) {
				$this->releaseFile($fileId, keepForLiveLock: false);
				$after = $id;
			}
		} while (count($locked) === self::BATCH_SIZE);
	}

	private function holdsLockOn(int $fileId): bool {
		foreach ($this->lockManager->getLocks($fileId) as $lock) {
			if ($lock->getType() === ILock::TYPE_APP && $lock->getOwner() === Application::APP_ID) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Unlocks until no lock of this app's is left. files_lock reads, then inserts, with no unique
	 * index on the file, so two holds at once can leave two locks; each unlock removes one.
	 */
	private function unlockAll(File $file): bool {
		for ($i = 0; $i < self::MAX_UNLOCKS; $i++) {
			try {
				$this->lockManager->unlock(new LockContext($file, ILock::TYPE_APP, Application::APP_ID));
			} catch (PreConditionNotMetException) {
				// None left, or the file's lock is now someone else's.
				return true;
			}
		}
		return false;
	}

	private function releaseFile(int $fileId, bool $keepForLiveLock): bool {
		if (!$this->lockManager->isLockProviderAvailable()) {
			return true;
		}

		try {
			if (!$this->holdsLockOn($fileId)) {
				return true;
			}
			$file = $this->rootFolder->getFirstNodeById($fileId);
			if (!$file instanceof File) {
				// Gone for good: nothing can write to it.
				return true;
			}
			if (!$this->unlockAll($file)) {
				$this->logger->warning('The Files lock on file {fileId} is still there after {count} unlocks', ['fileId' => $fileId, 'count' => self::MAX_UNLOCKS]);
				return false;
			}
			$lock = $keepForLiveLock ? $this->locks->findByFileId($fileId) : null;
			if ($lock !== null && !$lock->isExpired()) {
				$this->hold($file, null);
			}
			return true;
		} catch (\Throwable $e) {
			// One file's failure mustn't stop the job or the listener releasing the rest.
			$this->logger->warning('Could not release the Files lock on file {fileId}', ['fileId' => $fileId, 'exception' => $e]);
			return false;
		}
	}
}
