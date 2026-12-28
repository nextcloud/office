<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Tests\Unit\BackgroundJob;

use OCA\Office\BackgroundJob\ReleaseExpiredLocksJob;
use OCA\Office\BackgroundJob\RetryStuckLocksJob;
use OCA\Office\Db\WopiLock;
use OCA\Office\Db\WopiLockMapper;
use OCA\Office\Service\ExpiredLocks;
use OCA\Office\Service\FilesLockMirror;
use OCA\Office\Service\LogThrottle;
use OCA\Office\Tests\Unit\Support\AppConfigFake;
use OCA\Office\Tests\Unit\Support\FilesLockTable;
use OCA\Office\Tests\Unit\Support\LoggedErrorKind;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Files\Cache\IFileAccess;
use OCP\Files\File;
use OCP\Files\IRootFolder;
use OCP\Files\Lock\ILockManager;
use OCP\Files\Lock\LockContext;
use OCP\ICacheFactory;
use OCP\IUserSession;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * ReleaseExpiredLocksJob and RetryStuckLocksJob, run as cron runs them.
 */
final class ReleaseExpiredLocksJobTest extends TestCase {
	use AppConfigFake;
	use FilesLockTable;

	private const int DAY = 86400;

	private WopiLockMapper&MockObject $locks;
	private ILockManager&MockObject $lockManager;
	private LoggerInterface&MockObject $logger;
	/** The job's clock; starts at the real one, which WopiLock::isExpired() reads. */
	private int $now;
	/** When each job last started, as the job list records it: 0 for never. */
	private int $jobLastRun = 0;
	private int $retryLastRun = 0;
	/** @var array<int, array{int, int}> lock rows by row ID: file ID, expiry */
	private array $rows = [];
	/** @var list<int> files whose release fails */
	private array $failing = [];
	/** @var list<string> */
	private array $events = [];
	private bool $queryFailsOnce = false;
	/** What each release takes on the job's clock. */
	private int $secondsPerRelease = 0;
	private LoggerInterface&MockObject $mirrorLogger;

	protected function setUp(): void {
		$this->now = time();
		$this->logger = $this->createMock(LoggerInterface::class);
		$this->mirrorLogger = $this->createMock(LoggerInterface::class);
		$this->lockManager = $this->createMock(ILockManager::class);
		$this->lockManager->method('isLockProviderAvailable')->willReturn(true);
		$this->modelFilesLocks($this->lockManager, function (LockContext $context): void {
			$fileId = $context->getNode()->getId();
			$this->now += $this->secondsPerRelease;
			if (in_array($fileId, $this->failing, true)) {
				$this->events[] = 'failed ' . $fileId;
				throw new \RuntimeException('storage not available');
			}
			$this->events[] = 'unlock ' . $fileId;
		});

		// The lock table, as the mapper's queries see it.
		$this->locks = $this->createMock(WopiLockMapper::class);
		$this->locks->method('getExpiredLocks')->willReturnCallback(function (int $after, int $limit, ?int $expiredBefore = null, ?int $expiredSince = null): array {
			if ($this->queryFailsOnce && $expiredSince === null && $expiredBefore !== null) {
				// The daily retry's pass over locks it already reported, once.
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

	/** A cron run: the five-minute job, and the daily one when a day has passed since it last started. */
	private function runJob(int $batchSize = 100): void {
		$rootFolder = $this->createMock(IRootFolder::class);
		$rootFolder->method('getFirstNodeById')->willReturnCallback(function (int $id): File {
			$file = $this->createMock(File::class);
			$file->method('getId')->willReturn($id);
			return $file;
		});
		$filesLock = new FilesLockMirror($this->lockManager, $rootFolder, $this->locks, $this->mirrorLogger, $this->createMock(IUserSession::class), $this->createMock(IFileAccess::class), new LogThrottle($this->createMock(ICacheFactory::class)));
		$time = $this->createMock(ITimeFactory::class);
		$time->method('getTime')->willReturnCallback(fn (): int => $this->now);
		$expiredLocks = new ExpiredLocks($this->locks, $filesLock, $time, $this->fakeAppConfig(), $batchSize);

		// Each built afresh from the job list's record, as every cron run and job worker does; the
		// job list records a run as it starts.
		$job = new ReleaseExpiredLocksJob($time, $expiredLocks);
		$job->setLastRun($this->jobLastRun);
		$this->jobLastRun = $this->now;
		(new \ReflectionMethod($job, 'run'))->invoke($job, null);
		$retry = new RetryStuckLocksJob($time, $expiredLocks, $this->logger);
		if ($this->now - $this->retryLastRun >= $retry->getInterval()) {
			$retry->setLastRun($this->retryLastRun);
			$this->retryLastRun = $this->now;
			(new \ReflectionMethod($retry, 'run'))->invoke($retry, null);
		}
		// Every lock removed in Files is a fresh one for the next run.
		$this->filesUnlocked = [];
	}

	public function testReleasesExpiredLocksInFilesThenRemovesThem(): void {
		$this->rows = [7 => [70, $this->now - 10], 8 => [80, $this->now - 10], 9 => [90, $this->now + 600]];

		$this->runJob();

		$this->assertSame(['unlock 70', 'delete 7', 'unlock 80', 'delete 8'], $this->events);
	}

	public function testTakesBatchesInRowOrderUntilNoneAreLeft(): void {
		foreach ([7, 8, 9, 10, 11] as $id) {
			$this->rows[$id] = [$id * 10, $this->now - 10];
		}

		$this->runJob(batchSize: 2);

		$this->assertSame(['unlock 70', 'delete 7', 'unlock 80', 'delete 8', 'unlock 90', 'delete 9', 'unlock 100', 'delete 10', 'unlock 110', 'delete 11'], $this->events);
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
			$this->assertThat($context, LoggedErrorKind::with(['fileId' => 70], \RuntimeException::class), 'with its cause');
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

	/** Background-job workers taking turns build the jobs from the job list's record, which they share. */
	public function testAStuckLockIsReportedOnceAcrossWorkers(): void {
		$this->rows = [7 => [70, $this->now - self::DAY - 100]];
		$this->failing = [70];
		$this->logger->expects($this->once())->method('error');

		$this->runJob();
		$this->now += 300;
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

		$this->assertSame(['failed 70', 'failed 70', 'failed 70', 'unlock 70', 'delete 7'], $this->events, 'by both jobs in their first run, then once a day, not every run');
		$this->assertCount(1, $logged, 'logged once');
		$this->assertSame('70', $logged[0][1], 'as text: the server puts context values into the message as they are');
		// files_lock's own unlock finds the file the same way, so it fails while the storage is gone.
		$this->assertStringContainsString('goes by itself once its storage is available again', $logged[0][0]);
		$this->assertStringContainsString('if its storage is available, occ files:lock --unlock <file_id>', $logged[0][0]);
		$this->assertSame([], $this->rows);
	}

	/** Cron was down, or the retry waited for the maintenance window: a lock that became stuck in the gap is reported. */
	public function testARetryThatRunsLateReportsALockThatBecameStuckSinceTheLastOne(): void {
		$this->failing = [70];
		$logged = [];
		$this->logger->method('error')->willReturnCallback(function (string $message, array $context) use (&$logged): void {
			$logged[] = $context['fileIds'];
		});

		$this->runJob();
		$this->rows[7] = [70, $this->now - 20 * 3600];
		$this->now += 36 * 3600;
		$this->runJob();

		$this->assertSame(['70'], $logged);
	}

	/** The daily job may be hours away, in the maintenance window. */
	public function testAfterDaysWithoutCronTheFiveMinuteJobReleasesWhatExpiredMeanwhile(): void {
		$this->jobLastRun = $this->now - 3 * self::DAY;
		$this->retryLastRun = $this->now - 3600;
		$this->rows = [7 => [70, $this->now - 2 * self::DAY]];

		$this->runJob();

		$this->assertSame(['unlock 70', 'delete 7'], $this->events);
	}

	/** Also those that expired days ago, which only the first run after a gap looks for. */
	public function testARunStopsAfterFifteenSecondsAndTheNextGoesOnWhereItStopped(): void {
		$this->jobLastRun = $this->now - 3 * self::DAY;
		$this->retryLastRun = $this->now;
		foreach ([7, 8, 9, 10, 11] as $id) {
			$this->rows[$id] = [$id * 10, $this->now - 2 * self::DAY];
		}
		$this->secondsPerRelease = 10;

		$left = [];
		for ($run = 0; $run < 3; $run++) {
			$this->runJob();
			$left[] = array_keys($this->rows);
			$this->now += 300;
		}

		$this->assertSame([[9, 10, 11], [11], []], $left);
	}

	public function testLocksThatTakeLongToFailDoNotKeepTheRestWaiting(): void {
		$this->retryLastRun = $this->now;
		$this->rows = [7 => [70, $this->now - 10], 8 => [80, $this->now - 10], 9 => [90, $this->now - 10]];
		$this->failing = [70, 80];
		$this->secondsPerRelease = 20;

		for ($run = 0; $run < 3; $run++) {
			$this->runJob();
			$this->now += 300;
		}

		$this->assertSame(['failed 70', 'failed 80', 'unlock 90', 'delete 9'], array_slice($this->events, 0, 4));
	}

	/** Once the leftover is done, a run starts from the first row again. */
	public function testWhatCouldNotBeReleasedIsTriedAgainAfterTheLeftOver(): void {
		$this->retryLastRun = $this->now;
		$this->rows = [7 => [70, $this->now - 10], 8 => [80, $this->now - 10]];
		$this->failing = [70];
		$this->secondsPerRelease = 20;

		$this->runJob();
		$this->failing = [];
		for ($run = 0; $run < 3; $run++) {
			$this->now += 300;
			$this->runJob();
		}

		$this->assertSame(['failed 70', 'unlock 80', 'delete 8', 'unlock 70', 'delete 7'], $this->events);
	}

	/** The five-minute job goes on with what the daily one had no time for. */
	public function testStuckLocksTheDailyRetryHadNoTimeForAreTriedByTheNextRun(): void {
		$this->jobLastRun = $this->now - 300;
		$this->rows = [7 => [70, $this->now - self::DAY - 100], 8 => [80, $this->now - self::DAY - 100]];
		$this->secondsPerRelease = 20;

		$this->runJob();
		$this->assertSame(['unlock 70', 'delete 7'], $this->events);
		$this->now += 300;
		$this->runJob();

		$this->assertSame([], $this->rows);
	}

	/** The first retry, as after an install or an upgrade: every stuck lock is reported, however long ago it expired. */
	public function testTheFirstRetryReportsALockStuckForDays(): void {
		$this->rows = [7 => [70, $this->now - 3 * self::DAY]];
		$this->failing = [70];
		$this->logger->expects($this->once())->method('error');

		$this->runJob();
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

	/**
	 * The job list counts a run from its start, so a retry that failed part way is retried the next
	 * day, when the locks that became stuck before it count as reported: they are reported first.
	 */
	public function testADailyRetryThatFailsPartWayHasReportedTheNewlyStuckLocksAndRetriesThemTheNextDay(): void {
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
		$this->now += self::DAY;
		$this->runJob();

		$this->assertSame(1, $logged, 'the stuck lock is reported');
		$this->assertSame(['failed 70', 'failed 70', 'failed 70'], $this->events, 'by both jobs in their first run, and retried the next day');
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

	public function testReleasesEveryFiveMinutesAndRetriesStuckLocksOnceADay(): void {
		$expiredLocks = new ExpiredLocks($this->locks, new FilesLockMirror($this->lockManager, $this->createMock(IRootFolder::class), $this->locks, $this->logger, $this->createMock(IUserSession::class), $this->createMock(IFileAccess::class), new LogThrottle($this->createMock(ICacheFactory::class))), $this->createMock(ITimeFactory::class), $this->fakeAppConfig());

		$this->assertSame(300, (new ReleaseExpiredLocksJob($this->createMock(ITimeFactory::class), $expiredLocks))->getInterval());
		$this->assertSame(self::DAY, (new RetryStuckLocksJob($this->createMock(ITimeFactory::class), $expiredLocks, $this->logger))->getInterval());
	}
}
