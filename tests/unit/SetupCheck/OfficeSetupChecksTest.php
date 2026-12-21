<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Tests\Unit\SetupCheck;

use OCA\Office\Service\DiscoveryService;
use OCA\Office\Service\EditorCapabilitiesRefresher;
use OCA\Office\Service\EditorCapabilitiesStore;
use OCA\Office\Service\EditorServerClient;
use OCA\Office\SetupCheck\OfficeSetupChecks;
use OCA\Office\Tests\Unit\Support\AppConfigFake;
use OCP\Http\Client\IClient;
use OCP\Http\Client\IClientService;
use OCP\Http\Client\IResponse;
use OCP\SetupCheck\ISetupCheck;
use OCP\SetupCheck\SetupResult;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

final class OfficeSetupChecksTest extends TestCase {
	use AppConfigFake;

	private DiscoveryService&MockObject $discovery;
	/** @var list<string> what reached the editor server, in order */
	private array $fetched = [];

	protected function setUp(): void {
		$this->appConfigValues['wopi_url'] = 'https://eo.example.com';
		$this->discovery = $this->createMock(DiscoveryService::class);
		$this->log = $this->createMock(LoggerInterface::class);
	}

	private LoggerInterface&MockObject $log;

	private static function check(string $name, SetupResult|\Throwable $outcome): ISetupCheck {
		return new class($name, $outcome) implements ISetupCheck {
			public function __construct(
				private string $name,
				private SetupResult|\Throwable $outcome,
			) {
			}

			public function getCategory(): string {
				return 'office';
			}

			public function getName(): string {
				return $this->name;
			}

			public function run(): SetupResult {
				return $this->outcome instanceof \Throwable ? throw $this->outcome : $this->outcome;
			}
		};
	}

	/** The runner with the real capabilities refresher, over an HTTP client that notes what it fetched. */
	/** @param array<string, ISetupCheck> $checks by id */
	private function checks(array $checks = []): OfficeSetupChecks {
		$appConfig = $this->fakeAppConfig();
		$client = $this->createMock(IClient::class);
		$client->method('get')->willReturnCallback(function (string $uri): IResponse {
			$this->fetched[] = 'capabilities';
			$body = fopen('php://memory', 'r+');
			fwrite($body, '{"productVersion":"9.3.8"}');
			rewind($body);
			$response = $this->createMock(IResponse::class);
			$response->method('getBody')->willReturn($body);
			return $response;
		});
		$clientService = $this->createMock(IClientService::class);
		$clientService->method('newClient')->willReturn($client);
		$logger = $this->createMock(LoggerInterface::class);
		$refresher = new EditorCapabilitiesRefresher(new EditorServerClient($clientService, $appConfig, $logger), new EditorCapabilitiesStore($appConfig), $appConfig, $logger);
		return new OfficeSetupChecks($appConfig, $this->discovery, $refresher, $checks, $this->log);
	}

	private function discoveryAnswers(bool $answers): void {
		$this->discovery->method('refresh')->willReturnCallback(function (bool $force = false, bool $acceptUnsigned = false) use ($answers): bool {
			$this->fetched[] = 'discovery' . ($force ? ':forced' : '') . ($acceptUnsigned ? ':unsigned' : '');
			return $answers;
		});
	}

	public function testRunsEveryCheckInOrderWithItsIdAndName(): void {
		$report = $this->checks(['one' => self::check('first', SetupResult::success('fine')), 'two' => self::check('second', SetupResult::warning('look'))])->run();

		$this->assertSame(['one', 'two'], array_column($report->results, 'id'));
		$this->assertSame(['first', 'second'], array_column($report->results, 'name'));
		$this->assertSame(['success', 'warning'], array_map(static fn (array $entry): string => $entry['result']->getSeverity(), $report->results));
		$this->assertSame('look', $report->results[1]['result']->getDescription());
	}

	public function testACheckThatThrowsFailsAndTheOthersStillRun(): void {
		// As the admin overview does: the report keeps only the message.
		$this->log->expects($this->once())->method('error')->with('The office setup check broken failed', $this->callback(
			static fn (array $context): bool => ($context['exception'] ?? null) instanceof \RuntimeException,
		));
		$report = $this->checks(['broken' => self::check('broken', new \RuntimeException('database gone')), 'next' => self::check('next', SetupResult::success())])->run();

		$this->assertSame(SetupResult::ERROR, $report->results[0]['result']->getSeverity());
		$this->assertSame('The check failed: database gone', $report->results[0]['result']->getDescription());
		$this->assertSame(SetupResult::SUCCESS, $report->results[1]['result']->getSeverity());
	}

	public function testRunReadsNothingFromTheEditorServer(): void {
		$this->discovery->expects($this->never())->method('refresh');

		$this->checks(['c' => self::check('c', SetupResult::success())])->run();

		$this->assertSame([], $this->fetched);
	}

	public function testCheckNowReadsDiscoveryThenCapabilitiesBeforeTheChecks(): void {
		$this->discoveryAnswers(true);
		$check = new class implements ISetupCheck {
			/** @var list<string>|null */
			public ?array $fetchedBefore = null;
			/** @var \Closure(): list<string> */
			public \Closure $fetched;

			public function getCategory(): string {
				return 'office';
			}

			public function getName(): string {
				return 'c';
			}

			public function run(): SetupResult {
				$this->fetchedBefore = ($this->fetched)();
				return SetupResult::success();
			}
		};
		$check->fetched = fn (): array => $this->fetched;

		$this->checks(['c' => $check])->checkNow();

		$this->assertSame(['discovery:forced', 'capabilities'], $check->fetchedBefore, 'signed discovery only, as the background job reads it');
	}

	public function testCheckNowSkipsTheCapabilitiesOfAnEditorThatDoesNotAnswer(): void {
		$this->discoveryAnswers(false);

		$this->checks(['c' => self::check('c', SetupResult::success())])->checkNow();

		$this->assertSame(['discovery:forced'], $this->fetched);
	}

	/** The checks read the record of the fetch, and writing that can fail. */
	public function testAFailedFetchFailsTheEditorServerCheckThatPassed(): void {
		$this->appConfigValues['wopi_url'] = 'https://admin:s3cret@eo.example.com/';
		$this->discoveryAnswers(false);

		$report = $this->checks([
			'editor_server' => self::check('editor', SetupResult::success('Discovery read before.')),
			'proof_keys' => self::check('keys', SetupResult::warning('unsigned')),
		])->checkNow();

		$this->assertSame(2, $report->exitCode());
		$this->assertSame(SetupResult::ERROR, $report->results[0]['result']->getSeverity());
		$this->assertSame('Discovery could not be read from https://eo.example.com/hosting/discovery. The Nextcloud log has the details.', $report->results[0]['result']->getDescription());
	}

	/** @return array<string, array{string}> */
	public static function checksThatExplainAFailedFetch(): array {
		return ['the editor server' => ['editor_server'], 'the proof keys' => ['proof_keys']];
	}

	/** A discovery without the proof keys was read and refused: that check says so. */
	#[\PHPUnit\Framework\Attributes\DataProvider('checksThatExplainAFailedFetch')]
	public function testAFailedFetchAddsNothingToAnErrorThatExplainsIt(string $failing): void {
		$outcomes = ['editor_server' => SetupResult::success('read'), 'proof_keys' => SetupResult::success('signed')];
		$outcomes[$failing] = SetupResult::error('why');

		$report = $this->checks(array_map(static fn (SetupResult $result): ISetupCheck => self::check('c', $result), $outcomes))->run(false);

		$this->assertSame(array_values($outcomes), array_column($report->results, 'result'));
	}

	public function testCheckNowReadsNothingWithoutAnEditorServer(): void {
		$this->appConfigValues['wopi_url'] = '';
		$this->discovery->expects($this->never())->method('refresh');

		$report = $this->checks(['c' => self::check('c', SetupResult::info('none'))])->checkNow();

		$this->assertSame([], $this->fetched);
		$this->assertFalse($report->configured);
	}

	public function testTheReportSaysWhetherAnEditorServerIsSet(): void {
		$this->assertTrue($this->checks()->run()->configured);

		$this->appConfigValues['wopi_url'] = '/';
		$this->assertFalse($this->checks()->run()->configured, 'a slash alone is no editor server');
	}

	/** Scripts read the ids: the names are translated. */
	public function testListsOfficesChecksByAStableId(): void {
		$this->assertSame(['editor_server', 'editor_callback', 'proof_keys', 'save_failure', 'encryption_keys', 'editing'], array_keys(OfficeSetupChecks::CLASSES));
		foreach (OfficeSetupChecks::CLASSES as $class) {
			$this->assertTrue(is_subclass_of($class, ISetupCheck::class), $class);
		}
	}
}
