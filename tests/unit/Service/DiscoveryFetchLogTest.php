<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Tests\Unit\Service;

use OCA\Office\Service\DiscoveryFetchLog;
use OCA\Office\Service\DiscoveryFetchProblem;
use OCA\Office\Tests\Unit\Support\AppConfigFake;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IAppConfig;
use PHPUnit\Framework\TestCase;

final class DiscoveryFetchLogTest extends TestCase {
	use AppConfigFake;

	private int $now = 1_800_000_000;
	private DiscoveryFetchLog $log;

	protected function setUp(): void {
		$time = $this->createMock(ITimeFactory::class);
		$time->method('getTime')->willReturnCallback(fn (): int => $this->now);
		$this->log = new DiscoveryFetchLog($this->fakeAppConfig(), $time);
	}

	public function testKeepsTheLastSuccessAndTheLastFailureWithItsReason(): void {
		$this->log->recordSuccess('http://eo');
		$this->now += 900;
		$this->log->recordFailure('http://eo', DiscoveryFetchProblem::Unreachable, 'connection refused');

		$state = $this->log->forEditor('http://eo');
		$this->assertSame($this->now - 900, $state?->succeededAt);
		$this->assertSame($this->now, $state->failedAt);
		$this->assertSame(DiscoveryFetchProblem::Unreachable, $state->problem);
		$this->assertSame('connection refused', $state->detail);
		$this->assertTrue($state->isFailing());
	}

	public function testALaterSuccessEndsTheFailure(): void {
		$this->log->recordFailure('http://eo', DiscoveryFetchProblem::NotDiscovery, 'not discovery');
		$this->now += 900;
		$this->log->recordSuccess('http://eo');

		$this->assertFalse($this->log->forEditor('http://eo')?->isFailing());
	}

	public function testAFailureInTheSameSecondAsASuccessCountsAsFailing(): void {
		// Two nodes, one reaching the editor and one not: the overview says so rather than hide it.
		$this->log->recordSuccess('http://eo');
		$this->log->recordFailure('http://eo', DiscoveryFetchProblem::Unreachable, '');

		$this->assertTrue($this->log->forEditor('http://eo')?->isFailing());
	}

	public function testAnotherEditorsRecordReadsAsNone(): void {
		$this->log->recordSuccess('http://old-eo');

		$this->assertNull($this->log->forEditor('http://eo'));
	}

	public function testANewEditorStartsAFreshRecord(): void {
		$this->log->recordFailure('http://old-eo', DiscoveryFetchProblem::Unreachable, 'old');
		$this->log->recordSuccess('http://eo');

		$state = $this->log->forEditor('http://eo');
		$this->assertNull($state?->failedAt);
		$this->assertNull($state->problem);
		$this->assertSame('', $state->detail);
	}

	public function testKeepsAtMost300BytesOfTheReasonWithoutSplittingACharacter(): void {
		$this->log->recordFailure('http://eo', DiscoveryFetchProblem::NotDiscovery, str_repeat('a', 299) . 'é' . str_repeat('b', 500));

		$detail = $this->log->forEditor('http://eo')?->detail;
		$this->assertSame(str_repeat('a', 299), $detail);
		$this->assertTrue(mb_check_encoding((string)$detail, 'UTF-8'));
	}

	public function testStoresItLazily(): void {
		$this->log->recordSuccess('http://eo');

		$this->assertTrue($this->appConfigLazy['discovery_fetch']);
	}

	public function testAFailingWriteDoesNotThrow(): void {
		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('getValueArray')->willReturn([]);
		$appConfig->method('setValueArray')->willThrowException(new \RuntimeException('database gone'));
		$log = new DiscoveryFetchLog($appConfig, $this->createMock(ITimeFactory::class));

		$log->recordSuccess('http://eo');
		$log->recordFailure('http://eo', DiscoveryFetchProblem::Unreachable, '');

		$this->addToAssertionCount(1);
	}

	public function testNothingRecordedReadsAsNone(): void {
		$this->assertNull($this->log->forEditor('http://eo'));
	}
}
