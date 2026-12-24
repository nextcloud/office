<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * Whether editing is on, against the server's real app management, with stand-ins for the legacy
 * apps (LegacyAppStandIns). IntegrationTestCase has made the switch.
 */

namespace OCA\Office\Tests\Integration;

use OC\Installer;
use OCA\Office\AppInfo\Application;
use OCA\Office\Service\EditingAvailability;
use OCP\App\IAppManager;
use OCP\IAppConfig;
use OCP\IConfig;
use OCP\IGroupManager;
use OCP\Server;
use PHPUnit\Framework\Attributes\DataProvider;

class EditingAvailabilityTest extends IntegrationTestCase {
	use LegacyAppStandIns;

	public static function tearDownAfterClass(): void {
		self::removeStandIns();
		parent::tearDownAfterClass();
	}

	protected function tearDown(): void {
		self::disableStandIns();
		Server::get(IConfig::class)->deleteSystemValue(EditingAvailability::ALLOW_ALONGSIDE_LEGACY_APPS);
		Server::get(IAppConfig::class)->setValueString(Application::APP_ID, EditingAvailability::ACTIVATED, 'yes');
	}

	/** @return array<string, array{string}> */
	public static function legacyApps(): array {
		return array_combine(EditingAvailability::LEGACY_APPS, array_map(static fn (string $id): array => [$id], EditingAvailability::LEGACY_APPS));
	}

	public function testOnWithTheStubEditorAndNoLegacyApp(): void {
		$this->skipIfARealLegacyAppIsEnabled();
		$this->assertTrue($this->availability()->isActive());
	}

	public function testOffUntilTheSwitch(): void {
		Server::get(IAppConfig::class)->deleteKey(Application::APP_ID, EditingAvailability::ACTIVATED);

		$this->assertFalse($this->availability()->isActive());
	}

	#[DataProvider('legacyApps')]
	public function testEnablingALegacyAppTurnsEditingOffAndDisablingItTurnsItBackOn(string $appId): void {
		$this->enableStandIn($appId);

		$this->assertFalse($this->availability()->isActive());
		$this->assertSame([$appId], $this->availability()->enabledLegacyApps());

		Server::get(IAppManager::class)->disableApp($appId);

		$this->assertTrue($this->availability()->isActive());
	}

	public function testTheStandInsRefuseAGroupRestrictionAsTheRealAppsDo(): void {
		// The four legacy apps declare prevent_group_restriction; so do their stand-ins.
		$this->placeStandIn('richdocuments');
		Server::get(Installer::class)->installApp('richdocuments');
		$admins = Server::get(IGroupManager::class)->get('admin');
		$this->assertNotNull($admins);

		$this->expectException(\InvalidArgumentException::class);
		Server::get(IAppManager::class)->enableAppForGroups('richdocuments', [$admins]);
	}

	public function testALegacyAppEnabledForOneGroupTurnsEditingOff(): void {
		$this->assertStringContainsString('"supported-extensions"', $this->filesPage());
		// Core refuses enableAppForGroups for the legacy apps, so a restricted one comes from a raw
		// write or an older version.
		$this->placeStandIn('richdocuments');
		Server::get(Installer::class)->installApp('richdocuments');
		Server::get(IConfig::class)->setAppValue('richdocuments', 'enabled', '["admin"]');
		self::waitForWebServerConfig();

		// Asked of the web server: this process's app manager has the enabled apps cached.
		$this->assertStringNotContainsString('"supported-extensions"', $this->filesPage());
	}

	public function testDevSettingKeepsEditingOnAlongsideALegacyApp(): void {
		$this->enableStandIn('eurooffice');
		Server::get(IConfig::class)->setSystemValue(EditingAvailability::ALLOW_ALONGSIDE_LEGACY_APPS, true);

		$this->assertTrue($this->availability()->isActive());
		$this->assertSame(['eurooffice'], $this->availability()->enabledLegacyApps());
	}

	private function filesPage(): string {
		$response = static::$http->get('/index.php/apps/files/', ['auth' => [static::TEST_USER, static::TEST_PASSWORD]]);
		$this->assertSame(200, $response->getStatusCode());
		return (string)$response->getBody();
	}

	private function availability(): EditingAvailability {
		return Server::get(EditingAvailability::class);
	}
}
