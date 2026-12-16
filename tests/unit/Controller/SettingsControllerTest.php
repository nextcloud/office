<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Tests\Unit\Controller;

use OCA\Office\Controller\SettingsController;
use OCA\Office\Service\DiscoveryService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\AuthorizedAdminSetting;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\PublicPage;
use OCP\IAppConfig;
use OCP\IRequest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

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

	/**
	 * @param list<string> $calls the DiscoveryService calls, in order
	 */
	private function controller(string $storedWopiUrl, array &$calls, bool $fetches = true): SettingsController {
		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('getValueString')->willReturnCallback(
			fn (string $app, string $key, string $default = ''): string => $key === 'wopi_url' ? $storedWopiUrl : $default,
		);
		$discovery = $this->createMock(DiscoveryService::class);
		$discovery->method('resetCache')->willReturnCallback(function () use (&$calls): void {
			$calls[] = 'reset';
		});
		$discovery->method('refresh')->willReturnCallback(function (bool $force, bool $acceptUnsigned) use (&$calls, $fetches): bool {
			$calls[] = 'refresh' . ($force ? ':forced' : '') . ($acceptUnsigned ? ':unsigned' : '');
			return $fetches;
		});
		return new SettingsController('office', $this->createMock(IRequest::class), $appConfig, $discovery);
	}

	public function testSavingANewEditorUrlFetchesItsDiscoveryRightAway(): void {
		$calls = [];

		$response = $this->controller('https://old-eo.example.com', $calls)->setAdmin('https://eo.example.com/');

		$this->assertSame(['reset', 'refresh:forced:unsigned'], $calls);
		$this->assertSame(Http::STATUS_OK, $response->getStatus());
	}

	public function testSavingTheSameEditorUrlKeepsWhatWasLearnedFromIt(): void {
		// A failed fetch must not leave nothing stored, with the proof checks off.
		$calls = [];

		$this->controller('https://eo.example.com', $calls)->setAdmin('https://eo.example.com/', 'https://public.example.com');

		$this->assertSame(['refresh:forced:unsigned'], $calls);
	}

	public function testSavingReportsAFailedFetchToTheAdmin(): void {
		$calls = [];

		$response = $this->controller('https://eo.example.com', $calls, fetches: false)->setAdmin('https://eo.example.com');

		$this->assertSame(Http::STATUS_BAD_GATEWAY, $response->getStatus());
		$this->assertStringContainsString('https://eo.example.com/hosting/discovery', $response->getData()['error']);
	}

	public function testClearingTheEditorUrlDoesNotFetch(): void {
		$calls = [];

		$response = $this->controller('https://eo.example.com', $calls, fetches: false)->setAdmin('');

		$this->assertSame(['reset'], $calls);
		$this->assertSame(Http::STATUS_OK, $response->getStatus());
	}
}
