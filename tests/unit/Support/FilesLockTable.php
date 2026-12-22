<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Tests\Unit\Support;

use OCP\Files\Lock\ILock;
use OCP\Files\Lock\ILockManager;
use OCP\Files\Lock\LockContext;
use OCP\PreConditionNotMetException;
use PHPUnit\Framework\MockObject\MockObject;

/**
 * A lock manager's unlock side as files_lock behaves: every file starts with one Files lock of this
 * app's, getLocks() reports it, and unlocking a file that has none left throws.
 */
trait FilesLockTable {
	/** @var list<int> files whose lock of this app's has been removed */
	private array $filesUnlocked = [];
	/** @var list<int> files whose lock of this app's is still there however often it's unlocked */
	private array $filesLocksThatStay = [];

	/**
	 * @param callable(LockContext): void|null $onUnlock runs for each lock removed; may throw
	 */
	private function modelFilesLocks(ILockManager&MockObject $lockManager, ?callable $onUnlock = null): void {
		$lockManager->method('getLocks')->willReturnCallback(
			fn (int $fileId): array => in_array($fileId, $this->filesUnlocked, true) ? [] : [$this->filesLockOfThisApp()],
		);
		$lockManager->method('unlock')->willReturnCallback(function (LockContext $context) use ($onUnlock): void {
			$fileId = $context->getNode()->getId();
			if (in_array($fileId, $this->filesUnlocked, true)) {
				throw new PreConditionNotMetException('No lock found');
			}
			if ($onUnlock !== null) {
				$onUnlock($context);
			}
			if (!in_array($fileId, $this->filesLocksThatStay, true)) {
				$this->filesUnlocked[] = $fileId;
			}
		});
	}

	private function filesLockOfThisApp(): ILock {
		$lock = $this->createMock(ILock::class);
		$lock->method('getType')->willReturn(ILock::TYPE_APP);
		$lock->method('getOwner')->willReturn('office');
		return $lock;
	}
}
