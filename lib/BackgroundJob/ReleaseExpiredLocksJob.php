<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\BackgroundJob;

use OCA\Office\Db\WopiLockMapper;
use OCA\Office\Service\FilesLockMirror;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\TimedJob;
use Psr\Log\LoggerInterface;

/**
 * Removes expired WOPI locks and releases their locks in Files. An editor that stops refreshing a
 * lock, such as one that crashed, leaves the file locked in Files until this runs.
 */
final class ReleaseExpiredLocksJob extends TimedJob {
	private const int BATCH_SIZE = 100;
	/** How long after a lock expired the job keeps trying to release it in Files. */
	private const int GIVE_UP_AFTER = 24 * 60 * 60;

	public function __construct(
		ITimeFactory $time,
		private WopiLockMapper $locks,
		private FilesLockMirror $filesLock,
		private LoggerInterface $logger,
		private int $batchSize = self::BATCH_SIZE,
	) {
		parent::__construct($time);
		$this->setInterval(5 * 60);
	}

	#[\Override]
	protected function run(mixed $argument): void {
		// A row is removed only once its Files lock is released; one that couldn't be is kept for
		// the next run. Paging by row ID gets past those. There are at most as many expired locks
		// as files being edited, so each run takes them all.
		$after = 0;
		do {
			$expired = $this->locks->getExpiredLocks($after, $this->batchSize);
			$released = [];
			foreach ($expired as $id => $fileId) {
				if ($this->filesLock->release($fileId)) {
					$released[] = $id;
				}
				$after = $id;
			}
			$this->locks->deleteExpiredByIds($released);
		} while (count($expired) === $this->batchSize);

		$this->giveUpOnLongExpiredLocks();
	}

	/**
	 * What is still there a day after it expired has failed every release since (its storage
	 * gone, say): stop retrying, and say which files may stay locked in Files.
	 */
	private function giveUpOnLongExpiredLocks(): void {
		$before = $this->time->getTime() - self::GIVE_UP_AFTER;
		do {
			$stale = $this->locks->getExpiredLocks(0, $this->batchSize, $before);
			if ($stale === []) {
				return;
			}
			$this->logger->error('Gave up releasing the Files lock on files {fileIds}: it may need removing in Files.', ['fileIds' => array_values($stale)]);
			$this->locks->deleteExpiredByIds(array_keys($stale));
		} while (count($stale) === $this->batchSize);
	}
}
