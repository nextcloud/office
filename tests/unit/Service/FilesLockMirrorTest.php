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
use OCA\Office\Service\SaveLock;
use OCA\Office\Service\Sleeper;
use OCA\Office\Tests\Unit\Support\LoggedErrorKind;
use OCA\Office\Tests\Unit\Support\MemoryCache;
use OCP\Files\Cache\IFileAccess;
use OCP\Files\File;
use OCP\Files\IRootFolder;
use OCP\Files\Lock\ILock;
use OCP\Files\Lock\ILockManager;
use OCP\Files\Lock\LockContext;
use OCP\Files\Lock\OwnerLockedException;
use OCP\ICacheFactory;
use OCP\IUser;
use OCP\IUserSession;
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
	private ?string $actingUid = 'alice';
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
		return new FilesLockMirror($this->lockManager, $this->rootFolder, $this->locks, $this->logger, $this->actingAs(), $this->createMock(IFileAccess::class), new LogThrottle($this->createMock(ICacheFactory::class)));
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

	public function testReleaseRemovesFiveLocksOfThisApps(): void {
		$unlocks = 0;
		$this->lockManager->method('unlock')->willReturnCallback(function () use (&$unlocks): void {
			if (++$unlocks > 5) {
				throw new PreConditionNotMetException('No lock found');
			}
		});

		$this->assertTrue($this->mirror()->release(10));
	}

	/** Its caller says so: the job once the lock has been stuck a day, so a stuck lock doesn't log every run. */
	public function testReleaseGivesUpOnALockThatNeverGoesWithoutLoggingIt(): void {
		$this->lockManager->expects($this->exactly(6))->method('unlock');
		$this->logger->expects($this->never())->method('warning');

		$this->assertFalse($this->mirror()->release(10));
	}

	/** files_lock's lock service caches a miss for the life of the process, which a job worker outlives. */
	public function testAReleaseUnlocksEvenWhenFilesReportsNoLock(): void {
		$this->noLockOn[] = 10;
		$this->recordUnlocks();

		$this->assertTrue($this->mirror()->release(10));
		$this->assertSame([10], $this->unlocked);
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
		// The error, with its cause, and then the files left locked.
		$this->logger->expects($this->exactly(2))->method('warning');

		$this->mirror()->releaseAll();

		$this->assertSame([10, 30], $this->unlocked);
	}

	public function testReleaseAllNamesTheFilesItCouldNotReleaseOnce(): void {
		$this->lockManager->method('unlock')->willReturnCallback(function (LockContext $context): void {
			if ($context->getNode()->getId() === 10 && in_array(10, $this->unlocked, true)) {
				throw new PreConditionNotMetException('No lock found');
			}
			$this->unlocked[] = $context->getNode()->getId();
		});
		$this->locks->method('lockedFileIds')->willReturn([1 => 10, 2 => 20, 3 => 30]);
		$this->logger->expects($this->once())->method('warning')->with(
			// files_lock's own unlock finds the file the same way, so it fails while the storage is gone.
			$this->stringContains('once its storage is available: occ files:lock --unlock <file_id>'),
			$this->callback(static fn (array $context): bool => $context['count'] === 2 && $context['fileIds'] === '20, 30'),
		);

		$this->mirror()->releaseAll();
	}

	/** For a caller that tries again soon: its error goes to the debug log, not the warnings. */
	public function testAReleaseThatIsToldNotToLogItsErrorLogsItAtDebug(): void {
		$this->recordUnlocks(failingFileId: 10);
		$this->logger->expects($this->never())->method('warning');
		$this->logger->expects($this->once())->method('debug');

		$this->assertFalse($this->mirror()->release(10, logErrors: false));
	}

	public function testAFileWithoutALockOfThisAppsIsNotAnError(): void {
		$this->lockManager->method('unlock')->willThrowException(new PreConditionNotMetException('No lock found'));
		$this->locks->method('findByFileId')->willReturn(null);
		$this->logger->expects($this->never())->method('warning');

		$this->assertTrue($this->mirror()->release(10));
	}

	public function testAReleaseThatFailsSaysSo(): void {
		$this->recordUnlocks(failingFileId: 10);
		$this->logger->expects($this->once())->method('warning')->with($this->stringContains('release'), LoggedErrorKind::with(['fileId' => 10], \Error::class));

		$this->assertFalse($this->mirror()->release(10));
	}

	public function testWithoutALockProviderNothingIsLookedUp(): void {
		$lockManager = $this->createMock(ILockManager::class);
		$lockManager->method('isLockProviderAvailable')->willReturn(false);
		$this->locks->expects($this->never())->method('lockedFileIds');
		$this->rootFolder->expects($this->never())->method('getFirstNodeById');
		$mirror = new FilesLockMirror($lockManager, $this->rootFolder, $this->locks, $this->logger, $this->actingAs(), $this->createMock(IFileAccess::class), new LogThrottle($this->createMock(ICacheFactory::class)));

		$mirror->releaseAll();
		$this->assertTrue($mirror->release(10));
		$this->assertTrue($mirror->hold($this->createMock(File::class)));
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

		$this->assertTrue($this->mirror()->hold($this->file(10)));
	}

	public function testAHoldLetsGoAgainWhenAnUnlockEndedTheSessionMeanwhile(): void {
		$ended = new WopiLock();
		$ended->setExpiry(time() - 1);
		$this->locks->method('findByFileId')->willReturn($ended);
		$this->recordUnlocks();

		$this->assertTrue($this->mirror()->hold($this->file(10)));
		$this->assertSame([10], $this->unlocked);
	}

	public function testTheLockOfASaveDoesNotTakeTheFilesLockBack(): void {
		$noLocks = $this->createMock(WopiLockMapper::class);
		$noLocks->method('lock')->willReturn(null);
		$save = new WopiLock();
		$save->setLockId((string)(new SaveLock($noLocks, $this->createMock(Sleeper::class), $this->logger))->take(10));
		$save->setExpiry(time() + 60);
		$this->locks->method('findByFileId')->willReturn($save);
		$this->recordUnlocks();
		$this->lockManager->expects($this->never())->method('lock');

		$this->assertTrue($this->mirror()->release(10));
		$this->assertSame([10], $this->unlocked);
	}

	public function testAHoldThatCanNotLetGoSaysSo(): void {
		$ended = new WopiLock();
		$ended->setExpiry(time() - 1);
		$this->locks->method('findByFileId')->willReturn($ended);
		$this->lockManager->expects($this->exactly(6))->method('unlock');
		$this->logger->expects($this->once())->method('warning')->with($this->stringContains('still there'));

		$this->assertTrue($this->mirror()->hold($this->file(10)));
	}

	public function testAHoldThatCanNotTakeTheLockBackSaysSo(): void {
		$live = new WopiLock();
		$live->setExpiry(time() + 600);
		$this->locks->method('findByFileId')->willReturnOnConsecutiveCalls(null, $live);
		$this->recordUnlocks();
		$calls = 0;
		$this->lockManager->method('lock')->willReturnCallback(function () use (&$calls): ILock {
			if (++$calls === 2) {
				$bobs = $this->createMock(ILock::class);
				$bobs->method('getType')->willReturn(ILock::TYPE_USER);
				$bobs->method('getOwner')->willReturn('bob');
				throw new OwnerLockedException($bobs);
			}
			return $this->createMock(ILock::class);
		});
		$this->logger->expects($this->once())->method('warning')->with($this->stringContains('take back'));

		$this->assertTrue($this->mirror()->hold($this->file(10)));
	}

	private function file(int $id): File {
		$file = $this->createMock(File::class);
		$file->method('getId')->willReturn($id);
		return $file;
	}

	/** The session that ended had a Files lock other office sessions share: a session that began meanwhile keeps it. */
	public function testAHoldThatLetsGoTakesTheLockBackForASessionThatBeganMeanwhile(): void {
		$live = new WopiLock();
		$live->setExpiry(time() + 600);
		// The take-back is a hold of its own, so it checks the lock row once more.
		$this->locks->method('findByFileId')->willReturnOnConsecutiveCalls(null, $live, $live);
		$this->recordUnlocks();
		$this->lockManager->expects($this->exactly(2))->method('lock');
		$this->logger->expects($this->never())->method('warning');

		$this->assertTrue($this->mirror()->hold($this->file(10)));
		$this->assertSame([10], $this->unlocked);
	}

	/** The session's user: the one the request acts as, which files_lock checks saves against. */
	private function actingAs(): IUserSession {
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturnCallback(function (): ?IUser {
			if ($this->actingUid === null) {
				return null;
			}
			$user = $this->createMock(IUser::class);
			$user->method('getUID')->willReturn($this->actingUid);
			return $user;
		});
		return $session;
	}

	public function testAnErrorInFilesIsLoggedAndTheLockGranted(): void {
		$this->lockManager->method('lock')->willThrowException(new \Error('Call to a member function getUID() on null'));
		$this->logger->expects($this->once())->method('warning')->with($this->stringContains('lock file'), LoggedErrorKind::with(['fileId' => 10], \Error::class));

		$this->assertTrue($this->mirror()->hold($this->file(10)));
	}

	public function testAnErrorAfterLockingInFilesIsLoggedAndTheLockGranted(): void {
		$this->locks->method('findByFileId')->willThrowException(new \RuntimeException('database gone'));
		$this->logger->expects($this->once())->method('warning')->with($this->stringContains('after locking it in Files'), LoggedErrorKind::with(['fileId' => 10], \RuntimeException::class));

		$this->assertTrue($this->mirror()->hold($this->file(10)));
	}

	/** An editor renews its lock every few minutes, and each line would carry its access token. */
	public function testAnErrorInFilesIsAWarningOnceADayPerFile(): void {
		$caches = $this->createMock(ICacheFactory::class);
		$caches->method('createLocal')->willReturn(new MemoryCache());
		$this->lockManager->method('lock')->willThrowException(new \Error('Call to a member function getUID() on null'));
		$warned = [];
		$this->logger->method('warning')->willReturnCallback(static function (string $message, array $context) use (&$warned): void {
			$warned[] = $context['fileId'];
		});
		$this->logger->expects($this->once())->method('debug');
		$mirror = new FilesLockMirror($this->lockManager, $this->rootFolder, $this->locks, $this->logger, $this->actingAs(), $this->createMock(IFileAccess::class), new LogThrottle($caches));

		$mirror->hold($this->file(10));
		$mirror->hold($this->file(10));
		$mirror->hold($this->file(20));

		$this->assertSame([10, 20], $warned);
	}

	public function testHoldingAFileTheEditorHasLockedThemselvesSucceedsWithoutALockOfItsOwn(): void {
		$own = $this->createMock(ILock::class);
		$own->method('getType')->willReturn(ILock::TYPE_USER);
		$own->method('getOwner')->willReturn('alice');
		$this->lockManager->method('lock')->willThrowException(new OwnerLockedException($own));

		$this->assertTrue($this->mirror()->hold($this->createMock(File::class)));
		$this->actingUid = 'bob';
		$this->assertFalse($this->mirror()->hold($this->createMock(File::class)));
		$this->actingUid = null;
		$this->assertFalse($this->mirror()->hold($this->createMock(File::class)), 'a request acting as no one is held to the lock too');
	}
}
