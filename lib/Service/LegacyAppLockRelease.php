<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Service;

use OCA\Office\Db\LegacyAppHolds;
use OCP\Files\IRootFolder;
use OCP\Files\Lock\ILock;
use OCP\Files\Lock\ILockManager;
use OCP\Files\Lock\LockContext;
use Psr\Log\LoggerInterface;

/**
 * Releases the Files locks a disabled legacy app still holds. richdocuments takes one on a
 * document's WOPI LOCK, eurooffice on its editing callback; each releases it from a route that is
 * gone once the app is disabled. files_lock's app locks don't expire by default, so the file would
 * stay locked against every other save, ours included.
 *
 * Unlocking goes through the lock provider, as the app itself: files_lock lets the owner of an
 * app lock, with the same lock type, release it.
 */
final class LegacyAppLockRelease {
	public function __construct(
		private LegacyAppHolds $holds,
		private IRootFolder $rootFolder,
		private ILockManager $lockManager,
		private LoggerInterface $logger,
	) {
	}

	/**
	 * Never throws: it runs once the switch is made. A lock that is gone by the end counts as
	 * released, whoever released it.
	 *
	 * @return array{released: int, not_released: list<int>|null} files the app still holds a lock
	 *                                                            on, null if they couldn't be read
	 */
	public function release(string $appId): array {
		$held = $this->held($appId);
		if ($held === null || $held === [] || !$this->lockManager->isLockProviderAvailable()) {
			// With files_lock disabled its locks stay stored, and count again once it is enabled.
			return ['released' => 0, 'not_released' => $held];
		}

		$failed = [];
		foreach ($held as $fileId) {
			try {
				$node = $this->rootFolder->getFirstNodeById($fileId);
				if ($node === null) {
					throw new \RuntimeException('The file is on no mounted storage');
				}
				$this->lockManager->unlock(new LockContext($node, ILock::TYPE_APP, $appId));
			} catch (\Throwable $e) {
				$failed[] = $fileId;
				$this->logger->warning("Could not release $appId's Files lock on file {fileId}", ['fileId' => $fileId, 'exception' => $e]);
			}
		}
		$notReleased = $failed === [] ? [] : array_values(array_intersect($failed, $this->held($appId) ?? $failed));
		return ['released' => count($held) - count($notReleased), 'not_released' => $notReleased];
	}

	/** @return list<int>|null null if they couldn't be read */
	private function held(string $appId): ?array {
		try {
			return $this->holds->appLockedFileIds($appId);
		} catch (\Throwable $e) {
			$this->logger->error("Could not read which files $appId holds a Files lock on", ['exception' => $e]);
			return null;
		}
	}
}
