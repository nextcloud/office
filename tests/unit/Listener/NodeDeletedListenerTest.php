<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Tests\Unit\Listener;

use OCA\Office\Db\PostponedSaves;
use OCA\Office\Db\WopiLockMapper;
use OCA\Office\Db\WopiMapper;
use OCA\Office\Listener\NodeDeletedListener;
use OCA\Office\Service\FilesLockMirror;
use OCA\Office\Service\LogThrottle;
use OCA\Office\Service\SessionFilesInFolder;
use OCA\Office\Tests\Unit\Support\FilesLockTable;
use OCP\EventDispatcher\Event;
use OCP\Files\Cache\ICacheEntry;
use OCP\Files\Cache\IFileAccess;
use OCP\Files\Events\Node\BeforeNodeDeletedEvent;
use OCP\Files\Events\Node\NodeDeletedEvent;
use OCP\Files\File;
use OCP\Files\FileInfo;
use OCP\Files\IRootFolder;
use OCP\Files\Lock\ILockManager;
use OCP\Files\Node;
use OCP\Files\NotFoundException;
use OCP\ICacheFactory;
use OCP\IUserSession;
use OCP\PreConditionNotMetException;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

final class NodeDeletedListenerTest extends TestCase {
	use FilesLockTable;

	private WopiMapper&MockObject $wopiMapper;
	private WopiLockMapper&MockObject $wopiLockMapper;
	private PostponedSaves&MockObject $postponedSaves;
	private SessionFilesInFolder&MockObject $sessionFilesInFolder;
	private LoggerInterface&MockObject $logger;
	private NodeDeletedListener $listener;
	private ILockManager&MockObject $lockManager;
	private IRootFolder&MockObject $rootFolder;
	private IFileAccess&MockObject $fileAccess;
	/** @var list<array{string, int[]}> */
	private array $deleted = [];

	protected function setUp(): void {
		$this->wopiMapper = $this->createMock(WopiMapper::class);
		$this->wopiLockMapper = $this->createMock(WopiLockMapper::class);
		$this->postponedSaves = $this->createMock(PostponedSaves::class);
		$this->sessionFilesInFolder = $this->createMock(SessionFilesInFolder::class);
		$this->logger = $this->createMock(LoggerInterface::class);
		$this->wopiMapper->method('deleteByFileIds')->willReturnCallback(function (array $ids): void {
			$this->deleted[] = ['tokens', $ids];
		});
		$this->wopiLockMapper->method('deleteByFileIds')->willReturnCallback(function (array $ids): void {
			$this->deleted[] = ['locks', $ids];
		});
		$this->lockManager = $this->createMock(ILockManager::class);
		$this->rootFolder = $this->createMock(IRootFolder::class);
		$this->fileAccess = $this->createMock(IFileAccess::class);
		$this->listener = new NodeDeletedListener($this->wopiMapper, $this->wopiLockMapper, $this->sessionFilesInFolder, new FilesLockMirror($this->lockManager, $this->rootFolder, $this->wopiLockMapper, $this->logger, $this->createMock(IUserSession::class), $this->fileAccess, new LogThrottle($this->createMock(ICacheFactory::class))), $this->logger, $this->postponedSaves);
	}

	private function node(int $id, string $type = FileInfo::TYPE_FILE): Node&MockObject {
		$node = $this->createMock(Node::class);
		$node->method('getId')->willReturn($id);
		$node->method('getType')->willReturn($type);
		return $node;
	}

	public function testOnlyDeletedFilesWithALockAreReleasedInFilesAndNeverRetaken(): void {
		$this->lockManager->method('isLockProviderAvailable')->willReturn(true);
		$this->sessionFilesInFolder->method('find')->willReturn([11, 12]);
		$this->wopiLockMapper->method('lockedAmong')->with([10, 11, 12])->willReturn([12]);
		$file = $this->createMock(File::class);
		$file->method('getId')->willReturn(12);
		$this->rootFolder->expects($this->once())->method('getFirstNodeById')->with(12)->willReturn($file);
		$this->modelFilesLocks($this->lockManager);
		$this->wopiLockMapper->expects($this->never())->method('findByFileId');
		$this->lockManager->expects($this->never())->method('lock');
		$folder = $this->node(10, FileInfo::TYPE_FOLDER);

		$this->listener->handle(new BeforeNodeDeletedEvent($folder));
		$this->listener->handle(new NodeDeletedEvent($folder));
	}

	public function testALockThatCanNotBeReleasedKeepsItsRowExpiredForTheJob(): void {
		$this->lockManager->method('isLockProviderAvailable')->willReturn(true);
		$this->lockManager->method('getLocks')->willReturn([$this->filesLockOfThisApp()]);
		$this->sessionFilesInFolder->method('find')->willReturn([11, 12]);
		$this->wopiLockMapper->method('lockedAmong')->willReturn([11, 12]);
		$this->rootFolder->method('getFirstNodeById')->willReturn($this->createMock(File::class));
		$events = [];
		$this->wopiLockMapper->method('expireByFileIds')->willReturnCallback(function (array $ids) use (&$events): void {
			$events[] = ['expire', $ids];
		});
		// File 11's release fails; file 12's succeeds, and then it has no lock left.
		$unlocks = 0;
		$this->lockManager->method('unlock')->willReturnCallback(function () use (&$events, &$unlocks): void {
			$events[] = ['unlock'];
			match (++$unlocks) {
				1 => throw new \RuntimeException('database gone'),
				2 => null,
				default => throw new PreConditionNotMetException('no lock left'),
			};
		});
		$folder = $this->node(10, FileInfo::TYPE_FOLDER);

		$this->listener->handle(new BeforeNodeDeletedEvent($folder));
		$this->listener->handle(new NodeDeletedEvent($folder));

		$this->assertSame(['expire', [11, 12]], $events[0], 'expired before any release');
		$this->assertSame([['tokens', [10, 11, 12]], ['locks', [10, 12]]], $this->deleted);
	}

	/** A team folder's trash isn't mounted for anyone, and the file has its lock again once it is restored. */
	public function testAFileInATrashThatIsNotMountedKeepsItsRowForTheJob(): void {
		$this->lockManager->method('isLockProviderAvailable')->willReturn(true);
		$this->sessionFilesInFolder->method('find')->willReturn([11, 12]);
		$this->wopiLockMapper->method('lockedAmong')->willReturn([11, 12]);
		$this->rootFolder->method('getFirstNodeById')->willReturn(null);
		// File 11 is in the trash, file 12 is gone.
		$this->fileAccess->method('getByFileId')->willReturnCallback(fn (int $id): ?ICacheEntry => $id === 11 ? $this->createMock(ICacheEntry::class) : null);
		$folder = $this->node(10, FileInfo::TYPE_FOLDER);

		$this->listener->handle(new BeforeNodeDeletedEvent($folder));
		$this->listener->handle(new NodeDeletedEvent($folder));

		$this->assertSame([['tokens', [10, 11, 12]], ['locks', [10, 12]]], $this->deleted);
	}

	public function testEveryDeletedFileIsReleasedWhenItsLocksCanNotBeFound(): void {
		$this->lockManager->method('isLockProviderAvailable')->willReturn(true);
		$this->sessionFilesInFolder->method('find')->willReturn([11]);
		$this->wopiLockMapper->method('lockedAmong')->willThrowException(new \RuntimeException('database gone'));
		$this->modelFilesLocks($this->lockManager);
		$looked = [];
		$this->rootFolder->method('getFirstNodeById')->willReturnCallback(function (int $id) use (&$looked): null {
			$looked[] = $id;
			return null;
		});
		$folder = $this->node(10, FileInfo::TYPE_FOLDER);

		$this->listener->handle(new BeforeNodeDeletedEvent($folder));
		$this->listener->handle(new NodeDeletedEvent($folder));

		$this->assertSame([10, 11], $looked);
	}

	public function testADeleteWithoutLocksLooksNothingUpInFiles(): void {
		$this->lockManager->method('isLockProviderAvailable')->willReturn(true);
		$this->wopiLockMapper->method('lockedAmong')->willReturn([]);
		$this->rootFolder->expects($this->never())->method('getFirstNodeById');
		$file = $this->node(10);

		$this->listener->handle(new BeforeNodeDeletedEvent($file));
		$this->listener->handle(new NodeDeletedEvent($file));
	}

	public function testADeletedFileLosesItsTokensAndLock(): void {
		$this->sessionFilesInFolder->expects($this->never())->method('find');

		$this->listener->handle(new BeforeNodeDeletedEvent($this->node(42)));
		$this->listener->handle(new NodeDeletedEvent($this->node(42)));

		$this->assertSame([['tokens', [42]], ['locks', [42]]], $this->deleted);
	}

	public function testADeletedFolderTakesTheSessionsFoundUnderItBeforehand(): void {
		$this->sessionFilesInFolder->expects($this->once())->method('find')->with(7)->willReturn([71, 72]);
		$this->postponedSaves->expects($this->once())->method('deleteByFileIds')->with([7, 71, 72]);

		$this->listener->handle(new BeforeNodeDeletedEvent($this->node(7, FileInfo::TYPE_FOLDER)));
		$this->assertSame([], $this->deleted, 'nothing is dropped before the delete has happened');
		// After the delete, the node may no longer know it was a folder.
		$this->listener->handle(new NodeDeletedEvent($this->node(7)));

		$this->assertSame([['tokens', [7, 71, 72]], ['locks', [7, 71, 72]]], $this->deleted);
	}

	public function testWhatIsFoundUnderAFolderIsUsedOnce(): void {
		$this->sessionFilesInFolder->method('find')->willReturn([71]);

		$this->listener->handle(new BeforeNodeDeletedEvent($this->node(7, FileInfo::TYPE_FOLDER)));
		$this->listener->handle(new NodeDeletedEvent($this->node(7)));
		$this->deleted = [];
		$this->listener->handle(new NodeDeletedEvent($this->node(7)));

		$this->assertSame([['tokens', [7]], ['locks', [7]]], $this->deleted);
	}

	public function testAFolderDeleteThatNeverHappensDropsNothing(): void {
		$this->sessionFilesInFolder->method('find')->willReturn([71]);

		$this->listener->handle(new BeforeNodeDeletedEvent($this->node(7, FileInfo::TYPE_FOLDER)));

		$this->assertSame([], $this->deleted);
	}

	public function testANodeWithoutAnIdIsIgnored(): void {
		$node = $this->createMock(Node::class);
		$node->method('getId')->willThrowException(new NotFoundException());
		$this->sessionFilesInFolder->expects($this->never())->method('find');

		$this->listener->handle(new BeforeNodeDeletedEvent($node));
		$this->listener->handle(new NodeDeletedEvent($node));

		$this->assertSame([], $this->deleted);
	}

	public function testAFailedTokenDeleteIsLoggedAndTheLockStillGoes(): void {
		$this->wopiMapper = $this->createMock(WopiMapper::class);
		// An \Error, not an \Exception: the delete has happened and nothing may fail it now.
		$this->wopiMapper->method('deleteByFileIds')->willThrowException(new \TypeError('bad row'));
		$listener = new NodeDeletedListener($this->wopiMapper, $this->wopiLockMapper, $this->sessionFilesInFolder, new FilesLockMirror($this->createMock(ILockManager::class), $this->createMock(IRootFolder::class), $this->wopiLockMapper, $this->logger, $this->createMock(IUserSession::class), $this->createMock(IFileAccess::class), new LogThrottle($this->createMock(ICacheFactory::class))), $this->logger, $this->postponedSaves);
		$this->logger->expects($this->once())->method('error')
			->with($this->anything(), $this->callback(static fn (array $context): bool => $context['rows'] === 'tokens' && $context['fileId'] === 42 && $context['exception'] instanceof \TypeError));

		$listener->handle(new NodeDeletedEvent($this->node(42)));

		$this->assertSame([['locks', [42]]], $this->deleted);
	}

	public function testAnErrorBeforeAFolderDeleteIsLoggedAndDoesNotStopTheDelete(): void {
		$this->sessionFilesInFolder->method('find')->willThrowException(new \TypeError('bad cache entry'));
		$this->logger->expects($this->once())->method('error');

		$this->listener->handle(new BeforeNodeDeletedEvent($this->node(7, FileInfo::TYPE_FOLDER)));
	}

	public function testAFailureFindingTheFilesUnderAFolderIsLoggedAndOnlyTheFolderIsDropped(): void {
		$this->sessionFilesInFolder->method('find')->willThrowException(new \RuntimeException('database gone'));
		$this->logger->expects($this->once())->method('error');

		$this->listener->handle(new BeforeNodeDeletedEvent($this->node(7, FileInfo::TYPE_FOLDER)));
		$this->listener->handle(new NodeDeletedEvent($this->node(7)));

		$this->assertSame([['tokens', [7]], ['locks', [7]]], $this->deleted);
	}

	public function testWhatAStoppedFolderDeleteFoundIsNotUsedByTheNextOne(): void {
		$calls = 0;
		$this->sessionFilesInFolder->method('find')->willReturnCallback(static function () use (&$calls): array {
			if ($calls++ === 0) {
				return [71];
			}
			throw new \RuntimeException('database gone');
		});
		$this->logger->expects($this->once())->method('error');

		// The first delete is stopped after its before event; the second finds nothing.
		$this->listener->handle(new BeforeNodeDeletedEvent($this->node(7, FileInfo::TYPE_FOLDER)));
		$this->listener->handle(new BeforeNodeDeletedEvent($this->node(7, FileInfo::TYPE_FOLDER)));
		$this->listener->handle(new NodeDeletedEvent($this->node(7)));

		$this->assertSame([['tokens', [7]], ['locks', [7]]], $this->deleted);
	}

	public function testAnUnexpectedFailureReadingTheIdIsLoggedAndNothingIsDropped(): void {
		$node = $this->createMock(Node::class);
		$node->method('getId')->willThrowException(new \RuntimeException('storage gone'));
		$this->logger->expects($this->exactly(2))->method('error');

		$this->listener->handle(new BeforeNodeDeletedEvent($node));
		$this->listener->handle(new NodeDeletedEvent($node));

		$this->assertSame([], $this->deleted);
	}

	public function testOtherEventsAreIgnored(): void {
		$this->listener->handle(new Event());

		$this->assertSame([], $this->deleted);
	}
}
