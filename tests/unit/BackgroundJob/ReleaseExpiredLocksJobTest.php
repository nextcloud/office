<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Tests\Unit\BackgroundJob;

use OCA\Office\BackgroundJob\ReleaseExpiredLocksJob;
use OCA\Office\Db\WopiLock;
use OCA\Office\Db\WopiLockMapper;
use OCA\Office\Service\FilesLockMirror;
use OCA\Office\Tests\Unit\Support\FilesLockTable;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Files\File;
use OCP\Files\IRootFolder;
use OCP\Files\Lock\ILockManager;
use OCP\Files\Lock\LockContext;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

final class ReleaseExpiredLocksJobTest extends TestCase {
	use FilesLockTable;

	private WopiLockMapper&MockObject $locks;
	private ILockManager&MockObject $lockManager;
	private const int NOW = 1_800_000_000;

	private LoggerInterface&MockObject $logger;
	/** @var list<string> */
	private array $events = [];

	protected function setUp(): void {
		$this->logger = $this->createMock(LoggerInterface::class);
		$this->locks = $this->createMock(WopiLockMapper::class);
		$this->lockManager = $this->createMock(ILockManager::class);
		$this->lockManager->method('isLockProviderAvailable')->willReturn(true);
		$this->modelFilesLocks($this->lockManager, function (LockContext $context): void {
			$fileId = $context->getNode()->getId();
			$this->events[] = 'unlock ' . $fileId;
		});
		// Deleting no rows is no event: the mapper returns straight away.
		$this->locks->method('deleteExpiredByIds')->willReturnCallback(function (array $ids): void {
			if ($ids !== []) {
				$this->events[] = 'delete ' . implode(',', $ids);
			}
		});
	}

	private function runJob(int $batchSize = 100): void {
		$rootFolder = $this->createMock(IRootFolder::class);
		$rootFolder->method('getFirstNodeById')->willReturnCallback(function (int $id): File {
			$file = $this->createMock(File::class);
			$file->method('getId')->willReturn($id);
			return $file;
		});
		$filesLock = new FilesLockMirror($this->lockManager, $rootFolder, $this->locks, $this->createMock(LoggerInterface::class));
		$time = $this->createMock(ITimeFactory::class);
		$time->method('getTime')->willReturn(self::NOW);
		$job = new ReleaseExpiredLocksJob($time, $this->locks, $filesLock, $this->logger, $batchSize);
		(new \ReflectionMethod($job, 'run'))->invoke($job, null);
	}

	public function testReleasesExpiredLocksInFilesThenRemovesThem(): void {
		$expired = new WopiLock();
		$expired->setExpiry(time() - 1);
		$this->locks->method('findByFileId')->willReturn($expired);
		$this->lockManager->expects($this->never())->method('lock');
		$this->locks->method('getExpiredLocks')->willReturnCallback(fn (int $after, int $limit, ?int $expiredBefore = null): array => $expiredBefore === null ? [7 => 70, 8 => 80] : []);

		$this->runJob();

		$this->assertSame(['unlock 70', 'unlock 80', 'delete 7,8'], $this->events);
	}

	public function testTakesBatchesInRowOrderUntilNoneAreLeft(): void {
		$pages = [0 => [7 => 70, 8 => 80], 8 => [9 => 90, 10 => 100], 10 => [11 => 110]];
		$this->locks->expects($this->exactly(4))->method('getExpiredLocks')
			->willReturnCallback(fn (int $after, int $limit, ?int $expiredBefore = null): array => $expiredBefore === null ? $pages[$after] : []);

		$this->runJob(batchSize: 2);

		$this->assertSame(['unlock 70', 'unlock 80', 'delete 7,8', 'unlock 90', 'unlock 100', 'delete 9,10', 'unlock 110', 'delete 11'], $this->events);
	}

	public function testKeepsALockItCouldNotReleaseForTheNextRun(): void {
		$this->lockManager = $this->createMock(ILockManager::class);
		$this->lockManager->method('isLockProviderAvailable')->willReturn(true);
		$this->modelFilesLocks($this->lockManager, function (LockContext $context): void {
			$fileId = $context->getNode()->getId();
			if ($fileId === 70) {
				throw new \RuntimeException('storage not available');
			}
			$this->events[] = 'unlock ' . $fileId;
		});
		// A full page of locks it can't release must not make the run start over.
		$this->locks->expects($this->exactly(3))->method('getExpiredLocks')
			->willReturnCallback(fn (int $after, int $limit, ?int $expiredBefore = null): array => $after === 0 && $expiredBefore === null ? [7 => 70, 8 => 80] : []);

		$this->runJob(batchSize: 2);

		$this->assertSame(['unlock 80', 'delete 8'], $this->events);
	}

	public function testGivesUpOnALockThatStillCanNotBeReleasedADayAfterItExpired(): void {
		$this->lockManager = $this->createMock(ILockManager::class);
		$this->lockManager->method('isLockProviderAvailable')->willReturn(true);
		$this->modelFilesLocks($this->lockManager, function (): void {
			throw new \RuntimeException('storage not available');
		});
		$this->locks->method('getExpiredLocks')->willReturnCallback(
			fn (int $after, int $limit, ?int $expiredBefore = null): array => match ($expiredBefore) {
				null => $after === 0 ? [6 => 60, 7 => 70] : [],
				self::NOW - 86400 => $after === 0 ? [7 => 70] : [],
			},
		);
		$this->logger->expects($this->once())->method('error')
			->with($this->anything(), $this->callback(static fn (array $context): bool => $context['fileIds'] === [70]));

		$this->runJob();

		$this->assertSame(['delete 7'], $this->events);
	}

	public function testRunsEveryFiveMinutes(): void {
		$job = new ReleaseExpiredLocksJob($this->createMock(ITimeFactory::class), $this->locks, new FilesLockMirror($this->lockManager, $this->createMock(IRootFolder::class), $this->locks, $this->logger), $this->logger);

		$this->assertSame(300, $job->getInterval());
	}
}
