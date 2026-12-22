<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Tests\Integration;

use OC\Core\Command\App\Disable;
use OCA\Office\SetupCheck\EditingSetupCheck;
use OCP\App\IAppManager;
use OCP\Server;
use OCP\SetupCheck\ISetupCheckManager;
use OCP\SetupCheck\SetupResult;
use Symfony\Component\Console\Tester\CommandTester;

class EditingSetupCheckTest extends IntegrationTestCase {
	use LegacyAppStandIns;

	protected function setUp(): void {
		$this->skipIfARealLegacyAppIsEnabled();
	}

	protected function tearDown(): void {
		self::disableStandIns();
	}

	public static function tearDownAfterClass(): void {
		self::removeStandIns();
		parent::tearDownAfterClass();
	}

	public function testCoreRunsTheCheckAndItWarnsWhenALegacyAppIsBack(): void {
		$this->assertSame(SetupResult::SUCCESS, $this->checkResult()->getSeverity());

		$this->enableStandIn('richdocuments');

		$result = $this->checkResult();
		$this->assertSame(SetupResult::WARNING, $result->getSeverity());
		$this->assertStringContainsString('the app Stub richdocuments (richdocuments) is enabled', (string)$result->getDescription());
	}

	public function testTheCommandTheWarningNamesDisablesAnAppWhoseFolderIsGone(): void {
		// A container upgrade that drops custom_apps without disabling the app first.
		$this->enableStandIn('eurooffice');
		self::removeTree(self::appsRoot() . '/eurooffice');
		$this->assertTrue(Server::get(IAppManager::class)->isEnabledForAnyone('eurooffice'), 'still enabled without its folder');

		$exit = (new CommandTester(Server::get(Disable::class)))->execute(['app-id' => ['eurooffice']]);

		$this->assertSame(0, $exit);
		$this->assertFalse(Server::get(IAppManager::class)->isEnabledForAnyone('eurooffice'));
		$this->assertSame(SetupResult::SUCCESS, $this->checkResult()->getSeverity());
	}

	private function checkResult(): SetupResult {
		$results = Server::get(ISetupCheckManager::class)->runByClass(EditingSetupCheck::class);
		$this->assertCount(1, $results['office'] ?? [], 'the check is registered and runs under "office"');
		return array_values($results['office'])[0];
	}
}
