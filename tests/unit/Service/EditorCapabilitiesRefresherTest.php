<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Tests\Unit\Service;

use OCA\Office\BackgroundJob\RefreshEditorCapabilitiesJob;
use OCA\Office\Migration\RefreshEditorCapabilities;
use OCA\Office\Service\EditorCapabilitiesRefresher;
use OCA\Office\Service\EditorCapabilitiesStore;
use OCA\Office\Service\EditorServerClient;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Http\Client\IClient;
use OCP\Http\Client\IClientService;
use OCP\Http\Client\IResponse;
use OCP\IAppConfig;
use OCP\Migration\IOutput;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;

final class EditorCapabilitiesRefresherTest extends TestCase {
	/** @var array<string, mixed> */
	private array $config = ['wopi_url' => 'https://eo.example.com/'];
	/** @var list<string> */
	private array $fetched = [];
	/** @var \Closure(): string the answer, or a throw */
	private \Closure $answer;
	private EditorCapabilitiesStore $store;
	private EditorCapabilitiesRefresher $refresher;
	private LoggerInterface&MockObject $logger;
	private bool $storeFails = false;

	protected function setUp(): void {
		$this->answer = static fn (): string => '{"productVersion":"9.3.8","hasTemplateSource":true}';

		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('getValueString')->willReturnCallback(
			fn (string $app, string $key, string $default = ''): string => (string)($this->config[$key] ?? $default),
		);
		$appConfig->method('getValueArray')->willReturnCallback(
			fn (string $app, string $key, array $default = []): array => (array)($this->config[$key] ?? $default),
		);
		$appConfig->method('setValueArray')->willReturnCallback(function (string $app, string $key, array $value): bool {
			if ($this->storeFails) {
				throw new \JsonException('Malformed UTF-8 characters');
			}
			$this->config[$key] = $value;
			return true;
		});
		$appConfig->method('deleteKey')->willReturnCallback(function (string $app, string $key): void {
			unset($this->config[$key]);
		});

		$client = $this->createMock(IClient::class);
		$client->method('get')->willReturnCallback(function (string $uri): IResponse {
			$this->fetched[] = $uri;
			$body = fopen('php://memory', 'r+');
			fwrite($body, ($this->answer)());
			rewind($body);
			$response = $this->createMock(IResponse::class);
			$response->method('getBody')->willReturn($body);
			return $response;
		});
		$clientService = $this->createMock(IClientService::class);
		$clientService->method('newClient')->willReturn($client);

		$this->store = new EditorCapabilitiesStore($appConfig);
		$this->refresher = new EditorCapabilitiesRefresher(
			new EditorServerClient($clientService, $appConfig, $this->createMock(LoggerInterface::class)),
			$this->store,
			$appConfig,
			$this->logger = $this->createMock(LoggerInterface::class),
		);
	}

	public function testFetchesThemFromTheConfiguredEditorServerAndStoresThem(): void {
		$this->refresher->refresh();

		$this->assertSame(['https://eo.example.com/hosting/capabilities'], $this->fetched);
		$this->assertSame('9.3.8', $this->store->get()?->productVersion);
	}

	public function testFetchesNothingWithoutAnEditorServer(): void {
		$this->config['wopi_url'] = '';

		$this->refresher->refresh();
		$this->assertSame([], $this->fetched);
	}

	public function testAFailedFetchKeepsWhatIsStored(): void {
		$this->refresher->refresh();
		$this->answer = static fn (): string => throw new \RuntimeException('connection refused');

		$this->refresher->refresh();
		$this->assertSame('9.3.8', $this->store->get()?->productVersion);
	}

	public function testAProgrammingErrorIsLoggedAndKeepsWhatIsStored(): void {
		$this->refresher->refresh();
		$this->answer = static fn (): string => throw new \TypeError('a bug');
		$this->logger->expects($this->once())->method('warning');

		$this->refresher->refresh();
		$this->assertSame('9.3.8', $this->store->get()?->productVersion);
	}

	public function testAnAnswerThatIsNotCapabilitiesKeepsWhatIsStored(): void {
		$this->refresher->refresh();
		$this->answer = static fn (): string => '<html>Sign in</html>';

		$this->refresher->refresh();
		$this->assertSame('9.3.8', $this->store->get()?->productVersion);
	}

	public function testAnAnswerOverTheCapIsRefused(): void {
		$this->answer = static fn (): string => '{"productVersion":"9.3.8","padding":"' . str_repeat('x', 64 * 1024) . '"}';

		$this->refresher->refresh();
		$this->assertNull($this->store->get());
	}

	/** @return array<string, array{int}> */
	public static function missingEndpoint(): array {
		return ['404' => [404], '405' => [405]];
	}

	#[DataProvider('missingEndpoint')]
	public function testAnEditorWithoutTheEndpointIsStoredAsHavingNoneAtInfoLevel(int $status): void {
		// Not every editor server answers /hosting/capabilities: with nothing to lose, that's no warning.
		$this->answer = static fn (): string => throw new \RuntimeException('Client error', $status);
		$this->logger->expects($this->once())->method('log')->with(LogLevel::INFO);
		$this->logger->expects($this->never())->method('warning');

		$this->refresher->refresh();

		$this->assertTrue($this->store->get()?->isNone());
	}

	#[DataProvider('missingEndpoint')]
	public function testAnEditorThatStopsAnsweringLosesItsCapabilitiesWithAWarning(int $status): void {
		$this->refresher->refresh();
		$this->answer = static fn (): string => throw new \RuntimeException('Client error', $status);
		$this->logger->expects($this->once())->method('log')->with(LogLevel::WARNING);

		$this->refresher->refresh();

		$this->assertTrue($this->store->get()?->isNone());
	}

	public function testAnyOtherFailedFetchIsAWarning(): void {
		$this->answer = static fn (): string => throw new \RuntimeException('Connection refused');
		$this->logger->expects($this->once())->method('warning');

		$this->refresher->refresh();
	}

	public function testAFailedStoreWriteDoesNotEscape(): void {
		$this->storeFails = true;
		$this->logger->expects($this->once())->method('warning');

		$this->refresher->refresh();

		$this->assertNull($this->store->get());
	}

	public function testTheBackgroundJobAndTheRepairStepRefresh(): void {
		$job = new RefreshEditorCapabilitiesJob($this->createMock(ITimeFactory::class), $this->refresher);
		(new \ReflectionMethod($job, 'run'))->invoke($job, null);
		(new RefreshEditorCapabilities($this->refresher))->run($this->createMock(IOutput::class));

		$this->assertSame(['https://eo.example.com/hosting/capabilities', 'https://eo.example.com/hosting/capabilities'], $this->fetched);
	}

	public function testTheBackgroundJobRunsHourlyOutsideTheMaintenanceWindowToo(): void {
		$job = new RefreshEditorCapabilitiesJob($this->createMock(ITimeFactory::class), $this->refresher);

		$this->assertSame(60 * 60, $job->getInterval());
		$this->assertTrue($job->isTimeSensitive());
	}
}
