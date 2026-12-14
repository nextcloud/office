<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Tests\Unit\BackgroundJob;

use OCA\Office\BackgroundJob\CleanupJob;
use OCA\Office\Db\WopiLockMapper;
use OCA\Office\Db\WopiMapper;
use OCP\AppFramework\Utility\ITimeFactory;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

final class CleanupJobTest extends TestCase {
	private WopiMapper&MockObject $wopiMapper;
	private WopiLockMapper&MockObject $wopiLockMapper;
	private ITimeFactory&MockObject $time;

	protected function setUp(): void {
		$this->wopiMapper = $this->createMock(WopiMapper::class);
		$this->wopiLockMapper = $this->createMock(WopiLockMapper::class);
		$this->wopiLockMapper->method('getExpiredLockIds')->willReturn([]);
		// A clock that stands still: only the amount of expired rows ends a run.
		$this->time = $this->createMock(ITimeFactory::class);
		$this->time->method('getTime')->willReturn(1_000_000);
	}

	private function runJob(CleanupJob $job): void {
		(new \ReflectionMethod($job, 'run'))->invoke($job, null);
	}

	private function job(): CleanupJob {
		return new CleanupJob($this->time, $this->wopiMapper, $this->wopiLockMapper);
	}

	public function testRunsInTheQuietHours(): void {
		$this->assertFalse($this->job()->isTimeSensitive());
	}

	public function testDeletesExpiredTokensUntilNoneAreLeft(): void {
		$this->wopiMapper->method('getExpiredTokenIds')
			->willReturnOnConsecutiveCalls(range(1, 500), range(501, 1000), [1001], []);
		$this->wopiMapper->expects($this->exactly(3))->method('deleteByIds');

		$this->runJob($this->job());
	}

	public function testKeepsDeletingPastOneHundredBatchesWhileTimeIsLeft(): void {
		$batches = array_fill(0, 150, [1]);
		$batches[] = [];
		$this->wopiMapper->method('getExpiredTokenIds')->willReturnOnConsecutiveCalls(...$batches);
		$this->wopiMapper->expects($this->exactly(150))->method('deleteByIds');

		$this->runJob($this->job());
	}

	public function testStopsAfterOneBatchPerTableOnceTheTimeBudgetIsSpent(): void {
		$this->wopiMapper->method('getExpiredTokenIds')->willReturn(range(1, 500));
		$this->wopiMapper->expects($this->once())->method('deleteByIds');
		$lockMapper = $this->createMock(WopiLockMapper::class);
		$lockMapper->method('getExpiredLockIds')->willReturn([7, 8]);
		$lockMapper->expects($this->once())->method('deleteExpiredByIds');

		$this->runJob(new CleanupJob($this->time, $this->wopiMapper, $lockMapper, timeBudget: 0));
	}

	public function testAsksForBatchesOfTheConfiguredSize(): void {
		$this->wopiMapper->expects($this->exactly(2))->method('getExpiredTokenIds')->with(2)
			->willReturnOnConsecutiveCalls([1, 2], []);

		$this->runJob(new CleanupJob($this->time, $this->wopiMapper, $this->wopiLockMapper, batchSize: 2));
	}

	public function testDeletesExpiredLocksUntilNoneAreLeft(): void {
		$this->wopiMapper->method('getExpiredTokenIds')->willReturn([]);
		$lockMapper = $this->createMock(WopiLockMapper::class);
		$lockMapper->method('getExpiredLockIds')->willReturnOnConsecutiveCalls([7, 8], [9], []);
		$lockMapper->expects($this->exactly(2))->method('deleteExpiredByIds');
		$this->wopiLockMapper = $lockMapper;

		$this->runJob($this->job());
	}
}
