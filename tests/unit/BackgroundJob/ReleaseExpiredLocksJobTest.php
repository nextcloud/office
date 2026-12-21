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
use OCP\IAppConfig;
use OCP\IUserSession;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

final class ReleaseExpiredLocksJobTest extends TestCase {
	use FilesLockTable;

	private const int DAY = 86400;

	private WopiLockMapper&MockObject $locks;
	private ILockManager&MockObject $lockManager;
	private LoggerInterface&MockObject $logger;
	/** The job's clock; starts at the real one, which WopiLock::isExpired() reads. */
	private int $now;
	/** When the job last started, as the job list records it: 0 for never. */
	private int $jobLastRun = 0;
	/** @var array<int, array{int, int}> lock rows by row ID: file ID, expiry */
	private array $rows = [];
	/** @var array<string, int> */
	private array $appConfig = [];
	/** @var list<int> files whose release fails */
	private array $failing = [];
	/** @var list<string> */
	private array $events = [];
	private bool $queryFailsOnce = false;
	private LoggerInterface&MockObject $mirrorLogger;

	protected function setUp(): void {
		$this->now = time();
		$this->logger = $this->createMock(LoggerInterface::class);
		$this->mirrorLogger = $this->createMock(LoggerInterface::class);
		$this->lockManager = $this->createMock(ILockManager::class);
		$this->lockManager->method('isLockProviderAvailable')->willReturn(true);
		$this->modelFilesLocks($this->lockManager, function (LockContext $context): void {
			$fileId = $context->getNode()->getId();
			if (in_array($fileId, $this->failing, true)) {
				$this->events[] = 'failed ' . $fileId;
				throw new \RuntimeException('storage not available');
			}
			$this->events[] = 'unlock ' . $fileId;
		});

		// The lock table, as the mapper's queries see it.
		$this->locks = $this->createMock(WopiLockMapper::class);
		$this->locks->method('getExpiredLocks')->willReturnCallback(function (int $after, int $limit, ?int $expiredBefore = null, ?int $expiredSince = null): array {
			if ($expiredSince !== null && $expiredBefore !== null && $this->queryFailsOnce) {
				// The daily pass's second query, once.
				$this->queryFailsOnce = false;
				throw new \RuntimeException('database gone');
			}
			$found = [];
			foreach ($this->rows as $id => [$fileId, $expiry]) {
				if ($id > $after && $expiry < ($expiredBefore ?? $this->now) && ($expiredSince === null || $expiry >= $expiredSince)) {
					$found[$id] = $fileId;
				}
			}
			ksort($found);
			return array_slice($found, 0, $limit, true);
		});
		$this->locks->method('deleteExpiredByIds')->willReturnCallback(function (array $ids): void {
			if ($ids === []) {
				return;
			}
			$this->events[] = 'delete ' . implode(',', $ids);
			foreach ($ids as $id) {
				unset($this->rows[$id]);
			}
		});
		$this->locks->method('findByFileId')->willReturnCallback(function (int $fileId): ?WopiLock {
			foreach ($this->rows as [$rowFileId, $expiry]) {
				if ($rowFileId === $fileId) {
					$lock = new WopiLock();
					$lock->setExpiry($expiry);
					return $lock;
				}
			}
			return null;
		});
		$this->lockManager->expects($this->never())->method('lock');
	}

	private function runJob(int $batchSize = 100): void {
		$rootFolder = $this->createMock(IRootFolder::class);
		$rootFolder->method('getFirstNodeById')->willReturnCallback(function (int $id): File {
			$file = $this->createMock(File::class);
			$file->method('getId')->willReturn($id);
			return $file;
		});
		$filesLock = new FilesLockMirror($this->lockManager, $rootFolder, $this->locks, $this->mirrorLogger, $this->createMock(IUserSession::class));
		$time = $this->createMock(ITimeFactory::class);
		$time->method('getTime')->willReturnCallback(fn (): int => $this->now);
		$appConfig = $this->createMock(IAppConfig::class);
		// Lazy: only this job reads them, so they needn't load with every request's app config.
		$appConfig->method('getValueInt')->willReturnCallback(function (string $app, string $key, int $default = 0, bool $lazy = false): int {
			$this->assertTrue($lazy, $key . ' is read as lazy');
			return $this->appConfig[$key] ?? $default;
		});
		$appConfig->method('setValueInt')->willReturnCallback(function (string $app, string $key, int $value, bool $lazy = false): bool {
			$this->assertTrue($lazy, $key . ' is written as lazy');
			$this->appConfig[$key] = $value;
			return true;
		});
		$job = new ReleaseExpiredLocksJob($time, $this->locks, $filesLock, $appConfig, $this->logger, $batchSize);
		$job->setLastRun($this->jobLastRun);
		(new \ReflectionMethod($job, 'run'))->invoke($job, null);
		// The job list records a run as it starts.
		$this->jobLastRun = $this->now;
		// Every lock removed in Files is a fresh one for the next run.
		$this->filesUnlocked = [];
	}

	public function testReleasesExpiredLocksInFilesThenRemovesThem(): void {
		$this->rows = [7 => [70, $this->now - 10], 8 => [80, $this->now - 10], 9 => [90, $this->now + 600]];

		$this->runJob();

		$this->assertSame(['unlock 70', 'unlock 80', 'delete 7,8'], $this->events);
	}

	public function testTakesBatchesInRowOrderUntilNoneAreLeft(): void {
		foreach ([7, 8, 9, 10, 11] as $id) {
			$this->rows[$id] = [$id * 10, $this->now - 10];
		}

		$this->runJob(batchSize: 2);

		$this->assertSame(['unlock 70', 'unlock 80', 'delete 7,8', 'unlock 90', 'unlock 100', 'delete 9,10', 'unlock 110', 'delete 11'], $this->events);
	}

	public function testKeepsALockItCouldNotReleaseAndRetriesItNextRunWithoutAnError(): void {
		// A full page of locks it can't release must not make the run start over.
		$this->rows = [7 => [70, $this->now - 10], 8 => [80, $this->now - 10]];
		$this->failing = [70];
		$this->logger->expects($this->never())->method('error');

		$this->runJob(batchSize: 2);
		$this->now += 300;
		$this->runJob(batchSize: 2);

		$this->assertSame(['failed 70', 'unlock 80', 'delete 8', 'failed 70'], $this->events);
		$this->assertArrayHasKey(7, $this->rows);
	}

	public function testRemovesARowWhoseFileHasNoFilesLock(): void {
		$this->rows = [7 => [70, $this->now - 10]];
		$this->filesUnlocked = [70];

		$this->runJob();

		$this->assertSame(['delete 7'], $this->events);
	}

	/** Not a warning every five minutes: the job says so once the lock has been stuck a day. */
	public function testKeepsARowWhoseFilesLockWontGoWithoutLoggingIt(): void {
		$this->rows = [7 => [70, $this->now - 10]];
		$this->filesLocksThatStay = [70];
		$this->logger->expects($this->never())->method('error');
		$this->mirrorLogger->expects($this->never())->method('warning');

		$this->runJob();
		$this->now += 300;
		$this->runJob();

		$this->assertArrayHasKey(7, $this->rows);
		$this->assertCount(12, $this->events, 'six unlocks a run');
	}

	/** Not every five minutes: that would bury the warning that matters. */
	public function testAReleaseThatFailsWithAnErrorIsLoggedWithItsCauseTheFirstTimeThenOnceADay(): void {
		$this->rows = [7 => [70, $this->now - 10]];
		$this->failing = [70];
		$causes = 0;
		$this->mirrorLogger->method('warning')->willReturnCallback(function (string $message, array $context) use (&$causes): void {
			$this->assertInstanceOf(\RuntimeException::class, $context['exception'] ?? null, 'with its cause');
			$causes++;
		});
		$start = $this->now;

		foreach ([0, 300, 600, self::DAY + 10, self::DAY + 310, 2 * self::DAY + 20, 2 * self::DAY + 320] as $at) {
			$this->now = $start + $at;
			$this->runJob();
		}

		$this->assertSame(3, $causes, 'the first try, then the first try of each day');
		$this->assertCount(5, $this->events, 'tried every five minutes for a day, then once a day');
	}

	public function testALockThatExpiredSinceTheLastRunIsLoggedEvenWhenAnOlderOneIsNot(): void {
		$this->rows = [7 => [70, $this->now - 10]];
		$this->failing = [70, 80];
		$warned = [];
		$this->mirrorLogger->method('warning')->willReturnCallback(function (string $message, array $context) use (&$warned): void {
			$warned[] = $context['fileId'];
		});

		$this->runJob();
		$this->now += 300;
		$this->rows[8] = [80, $this->now - 10];
		$this->runJob();

		$this->assertSame([70, 80], $warned);
	}

	public function testALockAnEarlierRunAlreadyTriedIsLoggedAtDebug(): void {
		$this->jobLastRun = $this->now - 60;
		$this->rows = [7 => [70, $this->now - 120]];
		$this->failing = [70];
		$this->mirrorLogger->expects($this->never())->method('warning');
		$this->mirrorLogger->expects($this->once())->method('debug');

		$this->runJob();
	}

	public function testAfterTheClockWentBackAFailingReleaseIsLoggedAsIfTriedForTheFirstTime(): void {
		$this->jobLastRun = $this->now + 3600;
		$this->rows = [7 => [70, $this->now - 10]];
		$this->failing = [70];
		$this->mirrorLogger->expects($this->once())->method('warning');

		$this->runJob();
	}

	public function testAStuckLockIsLoggedOnceThenRetriedQuietlyOnceADayUntilItGoes(): void {
		$this->rows = [7 => [70, $this->now - self::DAY - 100]];
		$this->failing = [70];
		$logged = [];
		$this->logger->method('error')->willReturnCallback(function (string $message, array $context) use (&$logged): void {
			$logged[] = [$message, $context['fileIds']];
		});

		$this->runJob();
		$this->now += 300;
		$this->runJob();
		$this->now += self::DAY;
		$this->runJob();
		$this->failing = [];
		$this->now += self::DAY;
		$this->runJob();

		$this->assertSame(['failed 70', 'failed 70', 'unlock 70', 'delete 7'], $this->events, 'once a day, not every run');
		$this->assertCount(1, $logged, 'logged once');
		$this->assertSame('70', $logged[0][1], 'as text: the server puts context values into the message as they are');
		$this->assertStringContainsString('occ files:lock --unlock', $logged[0][0]);
		$this->assertSame([], $this->rows);
	}

	public function testALockThatBecomesStuckBetweenDailyRetriesIsLoggedAtTheNextOne(): void {
		$this->rows = [7 => [70, $this->now - self::DAY - 100]];
		$this->failing = [70, 80];
		$logged = [];
		$this->logger->method('error')->willReturnCallback(function (string $message, array $context) use (&$logged): void {
			$logged[] = $context['fileIds'];
		});

		$this->runJob();
		$this->rows[8] = [80, $this->now - 10];
		$this->now += self::DAY;
		$this->runJob();

		$this->assertSame(['70', '80'], $logged);
	}

	public function testADailyRetryThatFailsPartWayIsRunAgainNextRun(): void {
		$this->rows = [7 => [70, $this->now - self::DAY - 100]];
		$this->failing = [70];
		$this->queryFailsOnce = true;
		$logged = 0;
		$this->logger->method('error')->willReturnCallback(function () use (&$logged): void {
			$logged++;
		});

		try {
			$this->runJob();
			$this->fail('the query failure reaches the job runner');
		} catch (\RuntimeException) {
		}
		$this->now += 300;
		$this->runJob();

		$this->assertSame(1, $logged, 'the stuck lock is still reported');
	}

	public function testAClockThatWentBackDoesNotStopTheDailyRetry(): void {
		$this->rows = [7 => [70, $this->now - self::DAY - 100]];
		$this->appConfig['stuck_locks_retried_at'] = $this->now + 2 * self::DAY;

		$this->runJob();

		$this->assertSame(['unlock 70', 'delete 7'], $this->events);
	}

	public function testTheStuckLockLogNamesAHundredFilesAndCountsTheRest(): void {
		foreach (range(1, 150) as $id) {
			$this->rows[$id] = [$id * 10, $this->now - self::DAY - 100];
			$this->failing[] = $id * 10;
		}
		$this->logger->expects($this->once())->method('error')->with(
			$this->anything(),
			$this->callback(static fn (array $context): bool => count(explode(', ', $context['fileIds'])) === 100 && $context['count'] === 150),
		);

		$this->runJob();
	}

	public function testRunsEveryFiveMinutes(): void {
		$job = new ReleaseExpiredLocksJob($this->createMock(ITimeFactory::class), $this->locks, new FilesLockMirror($this->lockManager, $this->createMock(IRootFolder::class), $this->locks, $this->logger, $this->createMock(IUserSession::class)), $this->createMock(IAppConfig::class), $this->logger);

		$this->assertSame(300, $job->getInterval());
	}
}
