<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Tests\Unit\Service;

use OCA\Office\Db\PostponedSaves;
use OCA\Office\Service\SaveFailure;
use OCA\Office\Service\SaveFailureLog;
use OCA\Office\Tests\Unit\Support\AppConfigFake;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IAppConfig;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

final class SaveFailureLogTest extends TestCase {
	use AppConfigFake;

	private int $now = 1_800_000_000;
	private SaveFailureLog $log;
	private PostponedSaves&MockObject $postponedSaves;

	protected function setUp(): void {
		$this->postponedSaves = $this->createMock(PostponedSaves::class);
		$time = $this->createMock(ITimeFactory::class);
		$time->method('getTime')->willReturnCallback(fn (): int => $this->now);
		$this->log = new SaveFailureLog($this->fakeAppConfig(), $time, $this->postponedSaves);
	}

	public function testKeepsTheOperationStatusAndTimeOfTheLastRefusedSave(): void {
		$this->log->record(SaveFailure::PUT_FILE, 409);
		$this->now += 120;
		$this->log->record(SaveFailure::PUT_FILE, 401);

		$this->assertEquals(new SaveFailure(SaveFailure::PUT_FILE, 401, $this->now), $this->log->last());
	}

	public function testStoresOnlyTheOperationStatusAndTime(): void {
		$this->log->record(SaveFailure::PUT_RELATIVE_FILE, 403);

		$this->assertSame(['last_save_failure' => ['operation' => 'PutRelativeFile', 'status' => 403, 'at' => $this->now]], $this->appConfigValues);
	}

	public function testStoresItSoTheRecordingRequestLoadsNoLazyConfig(): void {
		$this->log->record(SaveFailure::PUT_FILE, 409);

		$this->assertFalse($this->appConfigLazy['last_save_failure']);
	}

	public function testTheSameFailureWithinAMinuteIsNotWrittenAgain(): void {
		$this->log->record(SaveFailure::PUT_FILE, 409);
		$this->now += 59;
		$this->log->record(SaveFailure::PUT_FILE, 409);

		$this->assertSame(1, $this->appConfigWrites);
		$this->assertSame($this->now - 59, $this->log->last()?->at);
	}

	public function testTheSameFailureAMinuteLaterIsWrittenWithItsNewTime(): void {
		$this->log->record(SaveFailure::PUT_FILE, 409);
		$this->now += 60;
		$this->log->record(SaveFailure::PUT_FILE, 409);

		$this->assertSame(2, $this->appConfigWrites);
		$this->assertSame($this->now, $this->log->last()?->at);
	}

	public function testNoOtherFailureIsWrittenWithinAMinuteOfTheLast(): void {
		// Any session can make its saves fail with one status or another; alternating them must not
		// turn every request into an app config write.
		$this->log->record(SaveFailure::PUT_FILE, 409);
		foreach ([403, 401, 403, 401] as $status) {
			$this->now += 10;
			$this->log->record(SaveFailure::PUT_FILE, $status);
		}

		$this->assertSame(1, $this->appConfigWrites);
		$this->assertEquals(new SaveFailure(SaveFailure::PUT_FILE, 409, $this->now - 40), $this->log->last());
	}

	public function testARecordFromTheFutureDoesNotStopNewOnes(): void {
		// A node whose clock ran ahead wrote it; the next failure still lands.
		$this->log->record(SaveFailure::PUT_FILE, 409);
		$this->now -= 3600;
		$this->log->record(SaveFailure::PUT_FILE, 409);

		$this->assertSame($this->now, $this->log->last()?->at);
	}

	public function testAFailingWriteDoesNotThrow(): void {
		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('getValueArray')->willReturn([]);
		$appConfig->method('setValueArray')->willThrowException(new \RuntimeException('database gone'));
		$log = new SaveFailureLog($appConfig, $this->createMock(ITimeFactory::class), $this->postponedSaves);

		$log->record(SaveFailure::PUT_FILE, 409);

		$this->addToAssertionCount(1);
	}

	public function testNothingRecordedReadsAsNone(): void {
		$this->assertNull($this->log->last());
	}

	public function testAMalformedRecordReadsAsNone(): void {
		$this->appConfigValues['last_save_failure'] = ['operation' => 'Lock', 'status' => 409, 'at' => 1];

		$this->assertNull($this->log->last());
	}

	/** @return array<string, array{?int, ?int, int}> seconds ago: the last refused save, the last postponed one, and the status that is shown */
	public static function lastOfBoth(): array {
		return [
			'a postponed save alone' => [null, 10, 503],
			'a refused one after it' => [5, 10, 409],
			'a refused one before it' => [10, 5, 503],
			'a refused one alone' => [10, null, 409],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('lastOfBoth')]
	public function testShowsTheLaterOfARefusedAndAPostponedSave(?int $refused, ?int $postponed, int $shown): void {
		if ($refused !== null) {
			$this->now -= $refused;
			$this->log->record(SaveFailure::PUT_FILE, 409);
			$this->now += $refused;
		}
		$this->postponedSaves->method('lastAt')->willReturn($postponed === null ? null : $this->now - $postponed);

		$this->assertSame($shown, $this->log->last()?->status);
	}

	/** One right after another file's 503 would go unnoticed once that save is stored. */
	public function testAPostponedSaveDoesNotHoldOffARefusedOne(): void {
		$this->postponedSaves->method('lastAt')->willReturn($this->now - 1);

		$this->log->record(SaveFailure::PUT_FILE, 409);

		$this->assertSame(409, $this->log->last()?->status);
	}

	public function testAFailingNoteDoesNotThrow(): void {
		$this->postponedSaves->expects($this->once())->method('add')->willThrowException(new \RuntimeException('database gone'));
		$this->postponedSaves->expects($this->once())->method('settle')->willThrowException(new \RuntimeException('database gone'));

		$this->log->postponed(7);
		$this->log->stored(7, $this->now);
	}
}
