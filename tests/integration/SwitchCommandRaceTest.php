<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * `occ office:switch` while an admin enables a legacy app during the run. Its own class: the
 * officeonline stand-in here is a variant (tests/fixtures/legacy-apps-enabling-another) whose code
 * can't share a process with SwitchCommandTest's.
 */

namespace OCA\Office\Tests\Integration;

use OC\Installer;
use OCA\Office\AppInfo\Application;
use OCA\Office\Command\SwitchCommand;
use OCA\Office\Service\EditingAvailability;
use OCA\Office\Service\EditingSwitch;
use OCP\IAppConfig;
use OCP\Server;
use Symfony\Component\Console\Tester\CommandTester;

class SwitchCommandRaceTest extends IntegrationTestCase {
	use LegacyAppStandIns;

	protected function setUp(): void {
		$this->skipIfARealLegacyAppIsEnabled();
		Server::get(IAppConfig::class)->deleteKey(Application::APP_ID, EditingAvailability::ACTIVATED);
	}

	protected function tearDown(): void {
		self::disableStandIns();
		$appConfig = Server::get(IAppConfig::class);
		$appConfig->deleteKey(Application::APP_ID, EditingAvailability::ACTIVATED);
		$appConfig->deleteKey(Application::APP_ID, EditingSwitch::PENDING);
	}

	public static function tearDownAfterClass(): void {
		self::removeStandIns();
		parent::tearDownAfterClass();
	}

	public function testAnAppEnabledWhileTheSwitchRunsExitsFive(): void {
		$this->placeStandIn('eurooffice');
		Server::get(Installer::class)->installApp('eurooffice');
		$this->enableStandIn('officeonline', 'legacy-apps-enabling-another');
		$occ = new CommandTester(Server::get(SwitchCommand::class));

		$this->assertSame(5, $occ->execute(['--confirm' => true], ['capture_stderr_separately' => true]));
		$this->assertStringNotContainsString('Editing in Nextcloud Office is on.', $occ->getDisplay());
		$this->assertStringContainsString('eurooffice', $occ->getErrorOutput());
		$this->assertFalse(Server::get(EditingAvailability::class)->isActive());
	}
}
