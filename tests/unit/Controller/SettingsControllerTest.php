<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Tests\Unit\Controller;

use OCA\Office\Controller\SettingsController;
use OCA\Office\Service\DiscoveryService;
use OCA\Office\Service\EditorCapabilitiesRefresher;
use OCA\Office\Service\EditorCapabilitiesStore;
use OCA\Office\Service\EditorServerClient;
use OCA\Office\Service\EditorSettingsWriter;
use OCA\Office\Service\WopiAllowlist;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\AuthorizedAdminSetting;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\PublicPage;
use OCP\Http\Client\IClient;
use OCP\Http\Client\IClientService;
use OCP\Http\Client\IResponse;
use OCP\IAppConfig;
use OCP\IRequest;
use OCP\Security\Ip\IFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

final class SettingsControllerTest extends TestCase {
	/** @return array<string, array{string}> */
	public static function routes(): array {
		return ['read' => ['getAdmin'], 'write' => ['setAdmin']];
	}

	#[DataProvider('routes')]
	public function testSettingsRoutesAreForAdminsOnly(string $method): void {
		$reflection = new \ReflectionMethod(SettingsController::class, $method);

		foreach ([NoAdminRequired::class, PublicPage::class, AuthorizedAdminSetting::class] as $opener) {
			$this->assertSame([], $reflection->getAttributes($opener), "$method must not carry " . $opener);
		}
	}

	/** @var list<string> The app config keys deleted, in order */
	private array $deletedKeys = [];

	/**
	 * @param list<string> $calls the DiscoveryService calls and capability fetches, in order
	 */
	private function controller(string $storedWopiUrl, array &$calls, bool $fetches = true): SettingsController {
		$config = ['wopi_url' => $storedWopiUrl];
		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('getValueString')->willReturnCallback(
			function (string $app, string $key, string $default = '') use (&$config): string {
				return $config[$key] ?? $default;
			},
		);
		$appConfig->method('setValueString')->willReturnCallback(
			function (string $app, string $key, string $value) use (&$config): bool {
				$config[$key] = $value;
				return true;
			},
		);
		$appConfig->method('deleteKey')->willReturnCallback(function (string $app, string $key): void {
			$this->deletedKeys[] = $key;
		});
		$discovery = $this->createMock(DiscoveryService::class);
		$discovery->method('resetCache')->willReturnCallback(function () use (&$calls): void {
			$calls[] = 'reset';
		});
		$discovery->method('refresh')->willReturnCallback(function (bool $force, bool $acceptUnsigned) use (&$calls, $fetches): bool {
			$calls[] = 'refresh' . ($force ? ':forced' : '') . ($acceptUnsigned ? ':unsigned' : '');
			return $fetches;
		});
		$client = $this->createMock(IClient::class);
		$client->method('get')->willReturnCallback(function (string $uri) use (&$calls): IResponse {
			$calls[] = 'capabilities';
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
		$refresher = new EditorCapabilitiesRefresher(
			new EditorServerClient($clientService, $appConfig, $logger),
			new EditorCapabilitiesStore($appConfig),
			$appConfig,
			$logger,
		);

		return new SettingsController('office', $this->createMock(IRequest::class), $appConfig, new EditorSettingsWriter($appConfig, $discovery, $refresher, new WopiAllowlist($this->createMock(IFactory::class))));
	}

	public function testSavingANewEditorUrlFetchesItsDiscoveryRightAway(): void {
		$calls = [];

		$response = $this->controller('https://old-eo.example.com', $calls)->setAdmin('https://eo.example.com/');

		$this->assertSame(['reset', 'refresh:forced:unsigned', 'capabilities'], $calls);
		$this->assertSame(Http::STATUS_OK, $response->getStatus());
	}

	public function testSavingTheSameEditorUrlKeepsWhatWasLearnedFromIt(): void {
		// A failed fetch must not leave nothing stored, with the proof checks off.
		$calls = [];

		$this->controller('https://eo.example.com', $calls)->setAdmin('https://eo.example.com/', 'https://public.example.com');

		$this->assertSame(['refresh:forced:unsigned', 'capabilities'], $calls);
	}

	public function testSavingReportsAFailedFetchToTheAdmin(): void {
		$calls = [];

		$response = $this->controller('https://eo.example.com', $calls, fetches: false)->setAdmin('https://eo.example.com');

		$this->assertSame(Http::STATUS_BAD_GATEWAY, $response->getStatus());
		$this->assertNotContains('capabilities', $calls, 'an editor that did not answer discovery costs no second timeout');
		$this->assertStringContainsString('https://eo.example.com/hosting/discovery', $response->getData()['error']);
	}

	public function testTheFailedFetchMessageQuotesTheUrlAsSaved(): void {
		$calls = [];

		$response = $this->controller('https://eo.example.com', $calls, fetches: false)->setAdmin(' https://eo.example.com / ');

		$this->assertStringContainsString('read from https://eo.example.com/hosting/discovery.', $response->getData()['error']);
	}

	public function testClearingTheEditorUrlDoesNotFetch(): void {
		$calls = [];

		$response = $this->controller('https://eo.example.com', $calls, fetches: false)->setAdmin('');

		$this->assertSame(['reset'], $calls);
		$this->assertSame(Http::STATUS_OK, $response->getStatus());
	}

	/** @return array<string, array{string, string}> */
	public static function editorUrlChanges(): array {
		return [
			'a new editor' => ['https://old-eo.example.com', 'https://eo.example.com/'],
			'the same editor' => ['https://eo.example.com', 'https://eo.example.com'],
			'no editor' => ['https://eo.example.com', ''],
		];
	}

	#[DataProvider('editorUrlChanges')]
	public function testSavingDeletesNoStoredCapabilities(string $stored, string $saved): void {
		// They are stored with their editor's URL, so another editor's are never read.
		$calls = [];

		$this->controller($stored, $calls)->setAdmin($saved);

		$this->assertSame([], $this->deletedKeys);
	}
}
