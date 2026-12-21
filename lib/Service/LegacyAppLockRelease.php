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
	 * @return array{released: int, not_released: list<int>} file ids it couldn't release
	 */
	public function release(string $appId): array {
		if (!$this->lockManager->isLockProviderAvailable()) {
			return ['released' => 0, 'not_released' => []];
		}

		$released = 0;
		$notReleased = [];
		foreach ($this->holds->appLockedFileIds($appId) as $fileId) {
			try {
				$node = $this->rootFolder->getFirstNodeById($fileId);
				if ($node === null) {
					throw new \RuntimeException('The file is gone');
				}
				$this->lockManager->unlock(new LockContext($node, ILock::TYPE_APP, $appId));
				$released++;
			} catch (\Throwable $e) {
				$notReleased[] = $fileId;
				$this->logger->warning("Could not release $appId's Files lock on file {fileId}", ['fileId' => $fileId, 'exception' => $e]);
			}
		}
		return ['released' => $released, 'not_released' => $notReleased];
	}
}
