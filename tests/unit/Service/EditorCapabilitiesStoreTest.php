<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Tests\Unit\Service;

use OCA\Office\Service\EditorCapabilities;
use OCA\Office\Service\EditorCapabilitiesStore;
use OCP\IAppConfig;
use PHPUnit\Framework\TestCase;

final class EditorCapabilitiesStoreTest extends TestCase {
	/** @var array<string, mixed> */
	private array $config = [];
	/** @var array<string, bool> */
	private array $lazy = [];
	private EditorCapabilitiesStore $store;

	protected function setUp(): void {
		$appConfig = $this->createMock(IAppConfig::class);
		// Like Nextcloud's app config: a lazy value isn't returned to a read without `lazy`.
		$appConfig->method('getValueString')->willReturnCallback(
			fn (string $app, string $key, string $default = ''): string => (string)($this->config[$key] ?? $default),
		);
		$appConfig->method('getValueArray')->willReturnCallback(
			fn (string $app, string $key, array $default = [], bool $lazy = false): array
				=> ($this->lazy[$key] ?? false) && !$lazy ? $default : (array)($this->config[$key] ?? $default),
		);
		$appConfig->method('setValueArray')->willReturnCallback(function (string $app, string $key, array $value, bool $lazy = false): bool {
			$this->config[$key] = $value;
			$this->lazy[$key] = $lazy;
			return true;
		});
		$appConfig->method('deleteKey')->willReturnCallback(function (string $app, string $key): void {
			unset($this->config[$key], $this->lazy[$key]);
		});
		$this->store = new EditorCapabilitiesStore($appConfig);
		$this->config['wopi_url'] = 'https://eo.example.com';
	}

	public function testReturnsWhatWasStoredForTheConfiguredEditor(): void {
		$this->store->put('https://eo.example.com', new EditorCapabilities('9.3.8', true, true, false));

		$this->assertEquals(new EditorCapabilities('9.3.8', true, true, false), $this->store->get());
	}

	public function testStoresThemLazily(): void {
		$this->store->put('https://eo.example.com', new EditorCapabilities('9.3.8', true, true, false));

		$this->assertTrue($this->lazy['capabilities']);
	}

	public function testForgetsThePreviousEditorsCapabilitiesOnceTheUrlChanges(): void {
		$this->store->put('https://eo.example.com', new EditorCapabilities('9.3.8', true, true, false));
		$this->config['wopi_url'] = 'https://other-eo.example.com';

		$this->assertNull($this->store->get());
	}

	public function testKnowsNoCapabilitiesBeforeAnyAreStored(): void {
		$this->assertNull($this->store->get());
	}

	public function testClearForgetsThem(): void {
		$this->store->put('https://eo.example.com', new EditorCapabilities('9.3.8', true, true, false));
		$this->store->clear();

		$this->assertNull($this->store->get());
	}
}
