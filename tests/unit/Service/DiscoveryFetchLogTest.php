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
use Psr\Log\LoggerInterface;

final class DiscoveryFetchLogTest extends TestCase {
	use AppConfigFake;

	private int $now = 1_800_000_000;
	private DiscoveryFetchLog $log;

	protected function setUp(): void {
		$time = $this->createMock(ITimeFactory::class);
		$time->method('getTime')->willReturnCallback(fn (): int => $this->now);
		$this->log = new DiscoveryFetchLog($this->fakeAppConfig(), $time, $this->createMock(LoggerInterface::class));
	}

	public function testKeepsTheLastSuccessAndTheLastFailureWithItsReason(): void {
		$this->log->recordSuccess('http://eo');
		$this->now += 900;
		$this->log->recordFailure('http://eo', DiscoveryFetchProblem::Unreachable, new \Exception('cURL error 7: Failed to connect', 0));

		$state = $this->log->forEditor('http://eo');
		$this->assertSame($this->now - 900, $state?->succeededAt);
		$this->assertSame($this->now, $state->failedAt);
		$this->assertSame(DiscoveryFetchProblem::Unreachable, $state->problem);
		$this->assertSame('cURL error 7', $state->detail);
		$this->assertTrue($state->isFailing());
	}

	public function testALaterSuccessEndsTheFailure(): void {
		$this->log->recordFailure('http://eo', DiscoveryFetchProblem::NotDiscovery);
		$this->now += 900;
		$this->log->recordSuccess('http://eo');

		$this->assertFalse($this->log->forEditor('http://eo')?->isFailing());
	}

	public function testAFailureInTheSameSecondAsASuccessCountsAsFailing(): void {
		// The latest write wins: here the failure, so a tie with the success can't hide it.
		$this->log->recordSuccess('http://eo');
		$this->log->recordFailure('http://eo', DiscoveryFetchProblem::Unreachable);

		$this->assertTrue($this->log->forEditor('http://eo')?->isFailing());
	}

	/** A rerun of occ office:setup right after a refused discovery must not still fail. */
	public function testASuccessInTheSameSecondAsAFailureEndsIt(): void {
		$this->log->recordFailure('http://eo', DiscoveryFetchProblem::ProofKeysDropped);
		$this->log->recordSuccess('http://eo');

		$state = $this->log->forEditor('http://eo');
		$this->assertFalse($state?->isFailing());
		$this->assertNull($state->failedAt);
		$this->assertNull($state->problem);
	}

	public function testAnotherEditorsRecordReadsAsNone(): void {
		$this->log->recordSuccess('http://old-eo');

		$this->assertNull($this->log->forEditor('http://eo'));
	}

	public function testANewEditorStartsAFreshRecord(): void {
		$this->log->recordFailure('http://old-eo', DiscoveryFetchProblem::Unreachable, new \Exception('Server error', 503));
		$this->log->recordSuccess('http://eo');

		$state = $this->log->forEditor('http://eo');
		$this->assertNull($state?->failedAt);
		$this->assertNull($state->problem);
		$this->assertSame('', $state->detail);
	}

	/** @return array<string, array{DiscoveryFetchProblem, \Throwable, DiscoveryFetchProblem, string}> */
	public static function failures(): array {
		return [
			'an error status' => [DiscoveryFetchProblem::Unreachable, new \Exception('Client error: `GET http://eo/hosting/discovery` resulted in a `404 Not Found` response: <a href>', 404), DiscoveryFetchProblem::Unreachable, 'HTTP status 404'],
			'a cURL error' => [DiscoveryFetchProblem::Unreachable, new \Exception('cURL error 6: Could not resolve host: eo'), DiscoveryFetchProblem::Unreachable, 'cURL error 6'],
			'a cURL error quoted later in a message' => [DiscoveryFetchProblem::Unreachable, new \Exception('[x](http://evil) cURL error 6: y'), DiscoveryFetchProblem::Unreachable, ''],
			'a code that is no HTTP status' => [DiscoveryFetchProblem::Unreachable, new \Exception('refused', 7), DiscoveryFetchProblem::Unreachable, ''],
			'an answer over the limit' => [DiscoveryFetchProblem::Unreachable, new \LengthException('The answer is larger than 1048576 bytes'), DiscoveryFetchProblem::TooLarge, ''],
			'not discovery' => [DiscoveryFetchProblem::NotDiscovery, new \UnexpectedValueException('The answer is not a WOPI discovery document but <html>', 500), DiscoveryFetchProblem::NotDiscovery, ''],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('failures')]
	public function testKeepsOnlyTheStatusOrCurlErrorOfAFailure(DiscoveryFetchProblem $problem, \Throwable $failure, DiscoveryFetchProblem $recorded, string $detail): void {
		$this->log->recordFailure('http://eo', $problem, $failure);

		$state = $this->log->forEditor('http://eo');
		$this->assertSame($recorded, $state?->problem);
		$this->assertSame($detail, $state->detail);
	}

	public function testStoresItLazily(): void {
		$this->log->recordSuccess('http://eo');

		$this->assertTrue($this->appConfigLazy['discovery_fetch']);
	}

	public function testAFailingWriteDoesNotThrowAndIsLogged(): void {
		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('getValueArray')->willReturn([]);
		$appConfig->method('setValueArray')->willThrowException(new \RuntimeException('database gone'));
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->exactly(2))->method('warning')->with('Could not record the result of reading discovery', $this->callback(
			static fn (array $context): bool => ($context['exception'] ?? null) instanceof \RuntimeException,
		));
		$log = new DiscoveryFetchLog($appConfig, $this->createMock(ITimeFactory::class), $logger);

		$log->recordSuccess('http://eo');
		$log->recordFailure('http://eo', DiscoveryFetchProblem::Unreachable, new \Exception('x'));
	}

	public function testNothingRecordedReadsAsNone(): void {
		$this->assertNull($this->log->forEditor('http://eo'));
	}
}
