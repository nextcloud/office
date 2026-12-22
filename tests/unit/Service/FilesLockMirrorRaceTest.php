<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Tests\Unit\Service;

use OCA\Office\Db\WopiLock;
use OCA\Office\Db\WopiLockMapper;
use OCA\Office\Service\FilesLockMirror;
use OCA\Office\Service\LogThrottle;
use OCP\Files\Cache\IFileAccess;
use OCP\Files\File;
use OCP\Files\IRootFolder;
use OCP\Files\Lock\ILock;
use OCP\Files\Lock\ILockManager;
use OCP\ICacheFactory;
use OCP\IUserSession;
use OCP\PreConditionNotMetException;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Interleavings of a hold with another session's requests, over a model of files_lock's table as
 * the one Files lock all office sessions on a file share: lock() takes or extends it, unlock()
 * removes it, and throws when there is none.
 */
final class FilesLockMirrorRaceTest extends TestCase {
	private bool $filesLocked = false;
	private ?WopiLock $row = null;
	private int $reads = 0;
	private int $locks = 0;

	/**
	 * A hold whose session an UNLOCK has just ended lets go, then sees another session's live row
	 * and takes the lock back for it. That session's UNLOCK runs in full before the take-back lands.
	 */
	public function testAnUnlockWhileAHoldTakesTheLockBackLeavesNoFilesLock(): void {
		$file = $this->createMock(File::class);
		$file->method('getId')->willReturn(10);
		$mirror = null;

		$lockManager = $this->createMock(ILockManager::class);
		$lockManager->method('isLockProviderAvailable')->willReturn(true);
		$lockManager->method('lock')->willReturnCallback(function () use (&$mirror): ILock {
			$this->locks++;
			if ($this->locks === 2) {
				// The other session's UNLOCK: expire, release, then remove the row.
				$this->row?->setExpiry(time() - 1);
				if ($mirror->release(10)) {
					$this->row = null;
				}
			}
			$this->filesLocked = true;
			return $this->createMock(ILock::class);
		});
		$lockManager->method('unlock')->willReturnCallback(function (): void {
			if (!$this->filesLocked) {
				throw new PreConditionNotMetException('No lock found');
			}
			$this->filesLocked = false;
		});

		$locks = $this->createMock(WopiLockMapper::class);
		$locks->method('findByFileId')->willReturnCallback(function (): ?WopiLock {
			if (++$this->reads === 2) {
				// The other session's LOCK wrote its row once the hold had let go.
				$this->row = new WopiLock();
				$this->row->setExpiry(time() + 1800);
			}
			return $this->row;
		});

		$rootFolder = $this->createMock(IRootFolder::class);
		$rootFolder->method('getFirstNodeById')->willReturn($file);
		$mirror = new FilesLockMirror($lockManager, $rootFolder, $locks, $this->createMock(LoggerInterface::class), $this->createMock(IUserSession::class), $this->createMock(IFileAccess::class), new LogThrottle($this->createMock(ICacheFactory::class)));

		$mirror->hold($file);

		$this->assertSame(2, $this->locks, 'the hold took the lock, then took it back');
		$this->assertNull($this->row, 'the other session ended');
		$this->assertFalse($this->filesLocked, 'with no session left, no Files lock is left either');
	}

	/** Each check finds the session ended and another begun: the hold follows them three deep, then says so. */
	public function testAHoldFollowsSessionsThatKeepEndingThreeTakeBacksDeepThenSaysSo(): void {
		$file = $this->createMock(File::class);
		$file->method('getId')->willReturn(10);
		$lockManager = $this->createMock(ILockManager::class);
		$lockManager->method('isLockProviderAvailable')->willReturn(true);
		$lockManager->method('lock')->willReturnCallback(function (): ILock {
			$this->locks++;
			$this->filesLocked = true;
			return $this->createMock(ILock::class);
		});
		$lockManager->method('unlock')->willReturnCallback(function (): void {
			if (!$this->filesLocked) {
				throw new PreConditionNotMetException('No lock found');
			}
			$this->filesLocked = false;
		});
		$locks = $this->createMock(WopiLockMapper::class);
		$locks->method('findByFileId')->willReturnCallback(function (): ?WopiLock {
			if (++$this->reads % 2 === 1) {
				return null;
			}
			$live = new WopiLock();
			$live->setExpiry(time() + 1800);
			return $live;
		});
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('warning')->with($this->stringContains('take back'));
		$rootFolder = $this->createMock(IRootFolder::class);
		$mirror = new FilesLockMirror($lockManager, $rootFolder, $locks, $logger, $this->createMock(IUserSession::class), $this->createMock(IFileAccess::class), new LogThrottle($this->createMock(ICacheFactory::class)));

		$this->assertTrue($mirror->hold($file));
		$this->assertSame(4, $this->locks, 'the hold and three take-backs');
	}
}
