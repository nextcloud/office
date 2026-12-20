<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Tests\Unit\Listener;

use OCA\Office\Db\WopiLockMapper;
use OCA\Office\Db\WopiMapper;
use OCA\Office\Listener\NodeDeletedListener;
use OCA\Office\Service\SessionFilesInFolder;
use OCP\EventDispatcher\Event;
use OCP\Files\Events\Node\BeforeNodeDeletedEvent;
use OCP\Files\Events\Node\NodeDeletedEvent;
use OCP\Files\FileInfo;
use OCP\Files\Node;
use OCP\Files\NotFoundException;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

final class NodeDeletedListenerTest extends TestCase {
	private WopiMapper&MockObject $wopiMapper;
	private WopiLockMapper&MockObject $wopiLockMapper;
	private SessionFilesInFolder&MockObject $sessionFilesInFolder;
	private LoggerInterface&MockObject $logger;
	private NodeDeletedListener $listener;
	/** @var list<array{string, int[]}> */
	private array $deleted = [];

	protected function setUp(): void {
		$this->wopiMapper = $this->createMock(WopiMapper::class);
		$this->wopiLockMapper = $this->createMock(WopiLockMapper::class);
		$this->sessionFilesInFolder = $this->createMock(SessionFilesInFolder::class);
		$this->logger = $this->createMock(LoggerInterface::class);
		$this->wopiMapper->method('deleteByFileIds')->willReturnCallback(function (array $ids): void {
			$this->deleted[] = ['tokens', $ids];
		});
		$this->wopiLockMapper->method('deleteByFileIds')->willReturnCallback(function (array $ids): void {
			$this->deleted[] = ['locks', $ids];
		});
		$this->listener = new NodeDeletedListener($this->wopiMapper, $this->wopiLockMapper, $this->sessionFilesInFolder, $this->logger);
	}

	private function node(int $id, string $type = FileInfo::TYPE_FILE): Node&MockObject {
		$node = $this->createMock(Node::class);
		$node->method('getId')->willReturn($id);
		$node->method('getType')->willReturn($type);
		return $node;
	}

	public function testADeletedFileLosesItsTokensAndLock(): void {
		$this->sessionFilesInFolder->expects($this->never())->method('find');

		$this->listener->handle(new BeforeNodeDeletedEvent($this->node(42)));
		$this->listener->handle(new NodeDeletedEvent($this->node(42)));

		$this->assertSame([['tokens', [42]], ['locks', [42]]], $this->deleted);
	}

	public function testADeletedFolderTakesTheSessionsFoundUnderItBeforehand(): void {
		$this->sessionFilesInFolder->expects($this->once())->method('find')->with(7)->willReturn([71, 72]);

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
		$listener = new NodeDeletedListener($this->wopiMapper, $this->wopiLockMapper, $this->sessionFilesInFolder, $this->logger);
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
