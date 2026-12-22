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
use OCP\IConfig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class EditingAvailabilityTest extends TestCase {
	private const CONNECTED_AND_SWITCHED = ['wopi_url' => 'https://editor.example', 'editing_activated' => 'yes'];

	/**
	 * @param list<string> $enabledApps
	 * @param array<string, string> $config office app config
	 */
	private function availability(array $enabledApps, array $config, bool $devAlongside = false): EditingAvailability {
		$appManager = $this->createStub(IAppManager::class);
		$appManager->method('isEnabledForAnyone')->willReturnCallback(
			static fn (string $appId): bool => in_array($appId, $enabledApps, true),
		);
		$appConfig = $this->createStub(IAppConfig::class);
		$appConfig->method('getValueString')->willReturnCallback(
			static fn (string $app, string $key, string $default = ''): string => $app === 'office' ? ($config[$key] ?? $default) : $default,
		);
		$systemConfig = $this->createStub(IConfig::class);
		$systemConfig->method('getSystemValueBool')->willReturnCallback(
			static fn (string $key, bool $default = false): bool => $key === 'office.dev_allow_alongside_legacy_apps' ? $devAlongside : $default,
		);
		return new EditingAvailability($appManager, $appConfig, $systemConfig);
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

	public function testOnWhenConnectedSwitchedAndNoLegacyAppIsEnabled(): void {
		$this->assertTrue($this->availability(['files', 'text', 'office'], self::CONNECTED_AND_SWITCHED)->isActive());
	}

	#[DataProvider('legacyApps')]
	public function testOffWhileALegacyAppIsEnabled(string $legacyApp): void {
		$this->assertFalse($this->availability(['files', $legacyApp], self::CONNECTED_AND_SWITCHED)->isActive());
	}

	#[DataProvider('unconfiguredUrls')]
	public function testOffWithoutAConnection(string $wopiUrl): void {
		$this->assertFalse($this->availability([], ['wopi_url' => $wopiUrl, 'editing_activated' => 'yes'])->isActive());
	}

	public function testAConnectionAloneDoesNotTurnEditingOn(): void {
		$this->assertFalse($this->availability([], ['wopi_url' => 'https://editor.example'])->isActive());
	}

	public function testDevSettingLetsEditingRunAlongsideLegacyApps(): void {
		$availability = $this->availability(['richdocuments', 'eurooffice'], self::CONNECTED_AND_SWITCHED, devAlongside: true);

		$this->assertTrue($availability->isActive());
		// Still reported, so the setup check can warn while the dev setting is on.
		$this->assertSame(['richdocuments', 'eurooffice'], $availability->enabledLegacyApps());
	}

	public function testDevSettingDoesNotStandInForAConnectionOrTheSwitch(): void {
		$this->assertFalse($this->availability([], ['editing_activated' => 'yes'], devAlongside: true)->isActive());
		$this->assertFalse($this->availability([], ['wopi_url' => 'https://editor.example'], devAlongside: true)->isActive());
	}

	public function testDevSettingIsNotReadFromAppConfig(): void {
		$availability = $this->availability(['richdocuments'], self::CONNECTED_AND_SWITCHED + [
			'dev_allow_alongside_legacy_apps' => 'yes',
			'office.dev_allow_alongside_legacy_apps' => 'yes',
		]);

		$this->assertFalse($availability->allowsAlongsideLegacyApps());
		$this->assertFalse($availability->isActive());
	}
}
