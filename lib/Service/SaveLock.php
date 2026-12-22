<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Service;

use OCA\Office\Db\WopiLockMapper;
use Psr\Log\LoggerInterface;

/**
 * The WOPI lock office itself holds while it saves an empty file nobody has locked, so that no
 * editor can lock the file between the check and the write. Not held in Files, and never shown to
 * an editor, which could use its ID.
 */
final class SaveLock {
	private const string ID_PREFIX = 'office-save:';

	/**
	 * How long the lock lasts if PHP dies during the save. It is also the limit for a save that goes
	 * on: once its write takes longer, another editor can lock the file and one of the two is lost.
	 */
	private const int SECONDS = 60;

	private const int WAITS = 20;
	private const int WAIT_MICROSECONDS = 250_000;

	public function __construct(
		private WopiLockMapper $locks,
		private Sleeper $sleeper,
		private LoggerInterface $logger,
	) {
	}

	/** @return string|null the ID to release it with, or null if the file is locked */
	public function take(int $fileId): ?string {
		$lockId = self::ID_PREFIX . bin2hex(random_bytes(16));
		return $this->locks->lock($fileId, $lockId, self::SECONDS) === null ? $lockId : null;
	}

	/**
	 * Expired rather than deleted: the row may have been an ended session's, and ReleaseExpiredLocksJob
	 * needs it to release that session's lock in Files.
	 */
	public function release(int $fileId, string $lockId): void {
		try {
			if ($this->locks->expire($fileId, $lockId) !== null) {
				$this->logger->warning('The lock office held while saving file {fileId} ended before the save did: the save took longer than {seconds} seconds, or the file was deleted. Another editor may have locked or saved the file meanwhile.', ['fileId' => $fileId, 'seconds' => self::SECONDS]);
			}
		} catch (\Throwable $e) {
			// The document is saved, and the lock runs out by itself.
			$this->logger->warning('Could not release the lock office held while saving file {fileId}', ['fileId' => $fileId, 'exception' => $e]);
		}
	}

	/**
	 * WopiLockMapper::lock() for an editor, which waits up to five seconds for a save to finish: an
	 * editor refused a lock opens the document read-only.
	 *
	 * @param \Closure(): void $checkAgain throws if the editor may no longer have the lock. Called after
	 *                                     each wait and before the next try: a lock taken first would
	 *                                     have to be given back, and it can be another session's with
	 *                                     the same ID.
	 * @return string|null null when the editor has the lock, else the lock ID that holds the file
	 */
	public function lockAfterSave(int $fileId, string $lockId, \Closure $checkAgain): ?string {
		$holder = $this->locks->lock($fileId, $lockId);
		// '' when a save let go between the queries of that try: nobody holds the file.
		for ($waits = 0; $holder !== null && ($holder === '' || self::isOffices($holder)) && $waits < self::WAITS; $waits++) {
			$this->sleeper->sleep(self::WAIT_MICROSECONDS);
			$checkAgain();
			$holder = $this->locks->lock($fileId, $lockId);
		}
		return $holder;
	}

	/** The lock ID an editor may be told: '' for office's own. */
	public static function shown(string $lockId): string {
		return self::isOffices($lockId) ? '' : $lockId;
	}

	public static function isOffices(string $lockId): bool {
		return str_starts_with($lockId, self::ID_PREFIX);
	}
}
