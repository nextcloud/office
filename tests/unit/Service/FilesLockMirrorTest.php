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
use OCP\Files\File;
use OCP\Files\IRootFolder;
use OCP\Files\Lock\ILock;
use OCP\Files\Lock\ILockManager;
use OCP\Files\Lock\LockContext;
use OCP\Files\Lock\OwnerLockedException;
use OCP\PreConditionNotMetException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

final class FilesLockMirrorTest extends TestCase {
	private WopiLockMapper&MockObject $locks;
	private ILockManager&MockObject $lockManager;
	private IRootFolder&MockObject $rootFolder;
	private LoggerInterface&MockObject $logger;
	/** @var list<int> */
	private array $unlocked = [];
	/** @var list<int> files with no Files lock of this app's */
	private array $noLockOn = [];

	protected function setUp(): void {
		$this->locks = $this->createMock(WopiLockMapper::class);
		$this->lockManager = $this->createMock(ILockManager::class);
		$this->lockManager->method('isLockProviderAvailable')->willReturn(true);
		$this->rootFolder = $this->createMock(IRootFolder::class);
		$this->rootFolder->method('getFirstNodeById')->willReturnCallback(function (int $id): File {
			$file = $this->createMock(File::class);
			$file->method('getId')->willReturn($id);
			return $file;
		});
		$this->logger = $this->createMock(LoggerInterface::class);
		$this->lockManager->method('getLocks')->willReturnCallback(fn (int $id): array => in_array($id, $this->noLockOn, true) ? [] : [$this->officeLock()]);
	}

	private function mirror(): FilesLockMirror {
		return new FilesLockMirror($this->lockManager, $this->rootFolder, $this->locks, $this->logger);
	}

	/** Like files_lock: each file has one lock of this app's, and unlocking a file without one throws. */
	private function recordUnlocks(?int $failingFileId = null): void {
		$this->lockManager->method('unlock')->willReturnCallback(function (LockContext $context) use ($failingFileId): void {
			$id = $context->getNode()->getId();
			if ($id === $failingFileId) {
				throw new \Error('getUID() on null');
			}
			if (in_array($id, $this->unlocked, true)) {
				throw new PreConditionNotMetException('No lock found');
			}
			$this->unlocked[] = $id;
		});
	}

	private function officeLock(): ILock {
		$lock = $this->createMock(ILock::class);
		$lock->method('getType')->willReturn(ILock::TYPE_APP);
		$lock->method('getOwner')->willReturn('office');
		return $lock;
	}

	public function testReleaseRemovesEveryLockOfThisAppsOnTheFile(): void {
		// Two concurrent holds can both insert: files_lock has no unique index on the file.
		$unlocks = 0;
		$this->lockManager->method('unlock')->willReturnCallback(function () use (&$unlocks): void {
			if (++$unlocks > 2) {
				throw new PreConditionNotMetException('No lock found');
			}
		});

		$this->assertTrue($this->mirror()->release(10));
		$this->assertSame(3, $unlocks);
	}

	public function testReleaseGivesUpOnALockThatNeverGoesAndSaysSo(): void {
		$this->lockManager->expects($this->exactly(5))->method('unlock');
		$this->logger->expects($this->once())->method('warning');

		$this->assertFalse($this->mirror()->release(10));
	}

	public function testAFileWithoutALockOfThisAppsInFilesIsNotLookedUp(): void {
		$this->noLockOn[] = 10;
		$this->rootFolder->expects($this->never())->method('getFirstNodeById');

		$this->assertTrue($this->mirror()->release(10));
	}

	public function testReleaseAllReleasesEveryLockedFilePageByPage(): void {
		$this->recordUnlocks();
		$this->locks->expects($this->exactly(2))->method('lockedFileIds')
			->willReturnCallback(fn (int $after, int $limit): array => $after === 0 ? array_combine(range(1, $limit), range(1001, 1000 + $limit)) : [$limit + 1 => 5000]);

		$this->mirror()->releaseAll();

		$this->assertCount(501, $this->unlocked);
		$this->assertSame(5000, end($this->unlocked));
	}

	public function testReleaseAllReleasesFilesWithALiveSessionWithoutTakingThemBack(): void {
		// Disabling office keeps its WOPI locks; their Files locks go all the same.
		$this->recordUnlocks();
		$live = new WopiLock();
		$live->setExpiry(time() + 600);
		$this->locks->method('findByFileId')->willReturn($live);
		$this->locks->method('lockedFileIds')->willReturn([1 => 10]);
		$this->lockManager->expects($this->never())->method('lock');

		$this->mirror()->releaseAll();

		$this->assertSame([10], $this->unlocked);
	}

	public function testOneFileFailingDoesNotStopTheRest(): void {
		$this->recordUnlocks(failingFileId: 20);
		$this->locks->method('lockedFileIds')->willReturn([1 => 10, 2 => 20, 3 => 30]);
		$this->logger->expects($this->once())->method('warning');

		$this->mirror()->releaseAll();

		$this->assertSame([10, 30], $this->unlocked);
	}

	public function testAFileWithoutALockOfThisAppsIsNotAnError(): void {
		$this->lockManager->method('unlock')->willThrowException(new PreConditionNotMetException('No lock found'));
		$this->locks->method('findByFileId')->willReturn(null);
		$this->logger->expects($this->never())->method('warning');

		$this->assertTrue($this->mirror()->release(10));
	}

	public function testAReleaseThatFailsSaysSo(): void {
		$this->recordUnlocks(failingFileId: 10);
		$this->logger->expects($this->once())->method('warning');

		$this->assertFalse($this->mirror()->release(10));
	}

	public function testWithoutALockProviderNothingIsLookedUp(): void {
		$lockManager = $this->createMock(ILockManager::class);
		$lockManager->method('isLockProviderAvailable')->willReturn(false);
		$this->locks->expects($this->never())->method('lockedFileIds');
		$this->rootFolder->expects($this->never())->method('getFirstNodeById');
		$mirror = new FilesLockMirror($lockManager, $this->rootFolder, $this->locks, $this->logger);

		$mirror->releaseAll();
		$this->assertTrue($mirror->release(10));
		$this->assertTrue($mirror->hold($this->createMock(File::class), 'alice'));
	}

	/** @return array<string, array{int, string, ?string, bool}> */
	public static function filesLocks(): array {
		return [
			'the editor\'s own lock' => [ILock::TYPE_USER, 'alice', 'alice', false],
			'another user\'s lock' => [ILock::TYPE_USER, 'bob', 'alice', true],
			'a user\'s lock, for a guest' => [ILock::TYPE_USER, 'bob', null, true],
			'this app\'s lock' => [ILock::TYPE_APP, 'office', 'alice', false],
			'another app\'s lock' => [ILock::TYPE_APP, 'richdocuments', 'alice', true],
			// files_lock's storage wrapper lets writes through a WebDAV token lock.
			'a WebDAV token lock' => [ILock::TYPE_TOKEN, 'bob', 'alice', false],
		];
	}

	#[DataProvider('filesLocks')]
	public function testAFilesLockStopsSavesOnlyWhenSomeoneElseHoldsIt(int $type, string $owner, ?string $editorUid, bool $stops): void {
		$lock = $this->createMock(ILock::class);
		$lock->method('getType')->willReturn($type);
		$lock->method('getOwner')->willReturn($owner);

		$this->assertSame($stops, FilesLockMirror::stopsSaves($lock, $editorUid));
	}

	public function testAHoldKeepsTheLockForASessionStillGoing(): void {
		$live = new WopiLock();
		$live->setExpiry(time() + 600);
		$this->locks->method('findByFileId')->willReturn($live);
		$this->lockManager->expects($this->once())->method('lock');
		$this->lockManager->expects($this->never())->method('unlock');

		$this->assertTrue($this->mirror()->hold($this->file(10), 'alice'));
	}

	public function testAHoldLetsGoAgainWhenAnUnlockEndedTheSessionMeanwhile(): void {
		$ended = new WopiLock();
		$ended->setExpiry(time() - 1);
		$this->locks->method('findByFileId')->willReturn($ended);
		$this->recordUnlocks();

		$this->assertTrue($this->mirror()->hold($this->file(10), 'alice'));
		$this->assertSame([10], $this->unlocked);
	}

	private function file(int $id): File {
		$file = $this->createMock(File::class);
		$file->method('getId')->willReturn($id);
		return $file;
	}

	public function testAnErrorInFilesIsLoggedAndTheLockGranted(): void {
		$this->lockManager->method('lock')->willThrowException(new \Error('Call to a member function getUID() on null'));
		$this->logger->expects($this->once())->method('warning');

		$this->assertTrue($this->mirror()->hold($this->createMock(File::class), 'alice'));
	}

	public function testHoldingAFileTheEditorHasLockedThemselvesSucceedsWithoutALockOfItsOwn(): void {
		$own = $this->createMock(ILock::class);
		$own->method('getType')->willReturn(ILock::TYPE_USER);
		$own->method('getOwner')->willReturn('alice');
		$this->lockManager->method('lock')->willThrowException(new OwnerLockedException($own));

		$this->assertTrue($this->mirror()->hold($this->createMock(File::class), 'alice'));
		$this->assertFalse($this->mirror()->hold($this->createMock(File::class), 'bob'));
	}
}
