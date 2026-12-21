<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Tests\Unit\Service;

use OCA\Office\Service\EditingAvailability;
use OCP\App\IAppManager;
use OCP\IAppConfig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class EditingAvailabilityTest extends TestCase {
	/**
	 * @param list<string> $enabledApps
	 * @param array<string, string> $config office app config
	 */
	private function availability(array $enabledApps, array $config): EditingAvailability {
		$appManager = $this->createStub(IAppManager::class);
		$appManager->method('isEnabledForAnyone')->willReturnCallback(
			static fn (string $appId): bool => in_array($appId, $enabledApps, true),
		);
		$appConfig = $this->createStub(IAppConfig::class);
		$appConfig->method('getValueString')->willReturnCallback(
			static fn (string $app, string $key, string $default = ''): string => $app === 'office' ? ($config[$key] ?? $default) : $default,
		);
		return new EditingAvailability($appManager, $appConfig);
	}

	public function testNoLegacyAppAmongOtherEnabledApps(): void {
		$this->assertSame([], $this->availability(['files', 'text', 'files_pdfviewer', 'office'], [])->enabledLegacyApps());
	}

	/** @return array<string, array{string}> */
	public static function legacyApps(): array {
		return [
			'richdocuments' => ['richdocuments'],
			'eurooffice' => ['eurooffice'],
			'onlyoffice' => ['onlyoffice'],
			'officeonline' => ['officeonline'],
		];
	}

	#[DataProvider('legacyApps')]
	public function testFindsEachLegacyApp(string $legacyApp): void {
		$this->assertSame([$legacyApp], $this->availability(['files', $legacyApp], [])->enabledLegacyApps());
	}

	public function testListsLegacyAppsInTheOrderTheSwitchDisablesThem(): void {
		$availability = $this->availability(['officeonline', 'eurooffice', 'onlyoffice', 'richdocuments'], []);

		$this->assertSame(['richdocuments', 'eurooffice', 'onlyoffice', 'officeonline'], $availability->enabledLegacyApps());
	}

	public function testAConnectionIsAWopiUrl(): void {
		$this->assertTrue($this->availability([], ['wopi_url' => 'https://editor.example'])->isConnectionConfigured());
	}

	/** @return array<string, array{string}> */
	public static function unconfiguredUrls(): array {
		return ['unset' => [''], 'only a slash' => ['/']];
	}

	#[DataProvider('unconfiguredUrls')]
	public function testNoConnectionWithoutAUsableUrl(string $wopiUrl): void {
		$this->assertFalse($this->availability([], ['wopi_url' => $wopiUrl])->isConnectionConfigured());
	}

	public function testActivatedOnlyByYes(): void {
		$this->assertTrue($this->availability([], ['editing_activated' => 'yes'])->isActivated());
	}

	/** @return array<string, array{?string}> */
	public static function notActivated(): array {
		return ['never' => [null], 'no' => ['no'], 'true' => ['true'], '1' => ['1'], 'Yes' => ['Yes']];
	}

	#[DataProvider('notActivated')]
	public function testNotActivatedByAnythingElse(?string $activated): void {
		$config = ['wopi_url' => 'https://editor.example'];
		if ($activated !== null) {
			$config['editing_activated'] = $activated;
		}

		$this->assertFalse($this->availability([], $config)->isActivated());
	}
}
