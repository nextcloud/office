<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * `occ office:switch` as a script calls it, against the server's real app management, the stub
 * editor and stand-ins for the legacy apps (LegacyAppStandIns). Exit codes are literal numbers:
 * scripts depend on them, not on the constants.
 */

namespace OCA\Office\Tests\Integration;

use OC\Installer;
use OCA\Office\AppInfo\Application;
use OCA\Office\Command\CheckCommand;
use OCA\Office\Command\SwitchCommand;
use OCA\Office\Service\DiscoveryService;
use OCA\Office\Service\EditingAvailability;
use OCP\App\IAppManager;
use OCP\IAppConfig;
use OCP\IConfig;
use OCP\Server;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Console\Tester\CommandTester;

class SwitchCommandTest extends IntegrationTestCase {
	use LegacyAppStandIns;

	// Nothing listens there, so a discovery fetch fails at once.
	private const UNREACHABLE_EDITOR = 'http://127.0.0.1:9';

	private static ?string $watermarkBefore = null;
	private CommandTester $tester;

	public static function setUpBeforeClass(): void {
		parent::setUpBeforeClass();
		$appConfig = Server::get(IAppConfig::class);
		self::$watermarkBefore = $appConfig->hasKey('files', 'watermark_enabled') ? $appConfig->getValueString('files', 'watermark_enabled') : null;
	}

	protected function setUp(): void {
		$this->skipIfARealLegacyAppIsEnabled();
		Server::get(IAppConfig::class)->deleteKey(Application::APP_ID, EditingAvailability::ACTIVATED);
		$this->tester = new CommandTester(Server::get(SwitchCommand::class));
	}

	protected function tearDown(): void {
		self::disableStandIns();
		$appConfig = Server::get(IAppConfig::class);
		$appConfig->deleteKey(Application::APP_ID, EditingAvailability::ACTIVATED);
		$appConfig->deleteKey(Application::APP_ID, 'switch_pending');
		if (self::$watermarkBefore === null) {
			$appConfig->deleteKey('files', 'watermark_enabled');
		} else {
			$appConfig->setValueString('files', 'watermark_enabled', self::$watermarkBefore);
		}
		if (in_array('eurooffice', self::$placed, true)) {
			$appConfig->deleteKey('eurooffice', 'groups');
		}
		if ($appConfig->getValueString(Application::APP_ID, 'wopi_url') !== static::$editor->url) {
			$appConfig->setValueString(Application::APP_ID, 'wopi_url', static::$editor->url);
			Server::get(DiscoveryService::class)->refresh(force: true);
		}
	}

	public static function tearDownAfterClass(): void {
		self::removeStandIns();
		parent::tearDownAfterClass();
	}

	public function testWithoutConfirmListsWhatItWouldDisableAndChangesNothing(): void {
		$this->enableStandIn('eurooffice');

		$this->assertSame(0, $this->occ([]), $this->tester->getDisplay());
		$this->assertStringContainsString('Apps to disable: Stub eurooffice (eurooffice)', $this->tester->getDisplay());
		$this->assertStringContainsString('--confirm', $this->tester->getDisplay());
		$this->assertSame(['eurooffice'], $this->availability()->enabledLegacyApps());
		$this->assertFalse($this->availability()->isActivated());
	}

	public function testWithoutConfirmExitsOneWhileAControlIsInUse(): void {
		$this->enableStandIn('eurooffice');
		Server::get(IAppConfig::class)->setValueString('eurooffice', 'groups', '["admin"]');

		$this->assertSame(1, $this->occ([]));
		$this->assertStringContainsString('eurooffice/groups', $this->tester->getErrorOutput());
		$this->assertSame(['eurooffice'], $this->availability()->enabledLegacyApps());
	}

	public function testConfirmDisablesTheLegacyAppsAndTurnsEditingOn(): void {
		$this->enableStandIn('onlyoffice');
		$this->enableStandIn('richdocuments');

		$this->assertSame(0, $this->occ(['--confirm' => true]), $this->tester->getErrorOutput());
		$this->assertStringContainsString("Disabled Stub richdocuments (richdocuments).\nDisabled Stub onlyoffice (onlyoffice).\nEditing in Nextcloud Office is on.", $this->tester->getDisplay());
		$this->assertSame('', $this->tester->getErrorOutput());
		$this->assertSame([], $this->availability()->enabledLegacyApps());
		$this->assertTrue($this->availability()->isActivated());
	}

	public function testConfirmWithNothingToDisableTurnsEditingOn(): void {
		$this->assertSame(0, $this->occ(['--confirm' => true]), $this->tester->getErrorOutput());
		$this->assertTrue($this->availability()->isActivated());
	}

	public function testConfirmIsRefusedWhileAControlIsInUse(): void {
		$this->enableStandIn('richdocuments');
		Server::get(IAppConfig::class)->setValueString('files', 'watermark_enabled', 'yes');

		$this->assertSame(1, $this->occ(['--confirm' => true]));
		$this->assertStringContainsString('files/watermark_enabled', $this->tester->getErrorOutput());
		$this->assertSame(['richdocuments'], $this->availability()->enabledLegacyApps());
		$this->assertFalse($this->availability()->isActivated());
	}

	public function testConfirmIsRefusedWithoutAnEditorServer(): void {
		$this->enableStandIn('richdocuments');
		Server::get(IAppConfig::class)->setValueString(Application::APP_ID, 'wopi_url', '');

		$this->assertSame(1, $this->occ(['--confirm' => true]));
		$this->assertStringContainsString('No editor server is configured. Set one with occ office:setup.', $this->tester->getErrorOutput());
		$this->assertSame(['richdocuments'], $this->availability()->enabledLegacyApps());
		$this->assertFalse($this->availability()->isActivated());
	}

	public function testConfirmExitsThreeAndChangesNothingWhileTheEditorCannotBeReached(): void {
		$this->enableStandIn('richdocuments');
		Server::get(IAppConfig::class)->setValueString(Application::APP_ID, 'wopi_url', self::UNREACHABLE_EDITOR);

		$this->assertSame(3, $this->occ(['--confirm' => true]));
		$this->assertStringContainsString('could not be read', $this->tester->getErrorOutput());
		$this->assertSame(['richdocuments'], $this->availability()->enabledLegacyApps());
		$this->assertFalse($this->availability()->isActivated());
	}

	public function testRunningAgainOnceSwitchedChangesNothingAndDoesNotNeedTheEditor(): void {
		$this->assertSame(0, $this->occ(['--confirm' => true]), $this->tester->getErrorOutput());
		// An editor still starting up (a container restart) mustn't fail a repeat run.
		Server::get(IAppConfig::class)->setValueString(Application::APP_ID, 'wopi_url', self::UNREACHABLE_EDITOR);

		$this->assertSame(0, $this->occ(['--confirm' => true]), $this->tester->getErrorOutput());
		$this->assertStringContainsString('already on', $this->tester->getDisplay());
		$this->assertTrue($this->availability()->isActivated());
	}

	public function testConfirmLeavesARollbackAloneAndExitsFive(): void {
		$this->assertSame(0, $this->occ(['--confirm' => true]), $this->tester->getErrorOutput());
		// The documented rollback: an admin enables a legacy app again.
		$this->enableStandIn('eurooffice');

		$this->assertSame(5, $this->occ(['--confirm' => true]));
		$this->assertStringContainsString('--reapply', $this->tester->getErrorOutput());
		$this->assertSame(['eurooffice'], $this->availability()->enabledLegacyApps());
		$this->assertTrue($this->availability()->isActivated());
	}

	public function testADryRunAfterARollbackExitsFiveToo(): void {
		$this->assertSame(0, $this->occ(['--confirm' => true]), $this->tester->getErrorOutput());
		$this->enableStandIn('eurooffice');

		$this->assertSame(5, $this->occ([]));
		$this->assertSame(['eurooffice'], $this->availability()->enabledLegacyApps());
	}

	public function testReapplyDisablesAnAppEnabledAgainAfterTheSwitch(): void {
		$this->assertSame(0, $this->occ(['--confirm' => true]), $this->tester->getErrorOutput());
		$this->enableStandIn('eurooffice');

		$this->assertSame(0, $this->occ(['--confirm' => true, '--reapply' => true]), $this->tester->getErrorOutput());
		$this->assertStringContainsString('Disabled Stub eurooffice (eurooffice).', $this->tester->getDisplay());
		$this->assertTrue($this->availability()->isActive());
	}

	public function testAFailedDisableExitsFourAndEnablesTheAppsAgain(): void {
		$this->enableStandIn('richdocuments');
		$this->enableStandIn('officeonline', 'legacy-apps-failing-disable');

		$this->assertSame(4, $this->occ(['--confirm' => true]));
		$this->assertStringContainsString('Disabling Stub officeonline that fails to disable (officeonline) failed', $this->tester->getErrorOutput());
		$this->assertStringContainsString('Enabled again: richdocuments, officeonline. Still disabled: none', $this->tester->getErrorOutput());
		$appManager = Server::get(IAppManager::class);
		$this->assertTrue($appManager->isEnabledForAnyone('richdocuments'));
		$this->assertTrue($appManager->isEnabledForAnyone('officeonline'));
		$this->assertFalse($this->availability()->isActivated());
	}

	public function testAFailedDisablePutsAGroupRestrictionBackAsItWas(): void {
		$this->enableStandIn('richdocuments');
		$this->enableStandIn('officeonline', 'legacy-apps-failing-disable');
		// Written raw the way core and occ config:app:set write it (untyped), as only a raw write or
		// an older version can restrict a legacy app.
		Server::get(IConfig::class)->setAppValue('richdocuments', 'enabled', '["admin"]');

		$this->assertSame(4, $this->occ(['--confirm' => true]));
		$this->assertSame('["admin"]', Server::get(IAppConfig::class)->getValueString('richdocuments', 'enabled'));
		// Still written untyped: core's own writes to it must keep working.
		Server::get(IAppManager::class)->disableApp('richdocuments');
		$this->assertSame('no', Server::get(IAppConfig::class)->getValueString('richdocuments', 'enabled'));
	}

	public function testAfterAnInterruptedRunAFailingRerunEnablesWhatTheFirstRunDisabled(): void {
		// Run 1 recorded both apps, made the switch, disabled richdocuments and was killed.
		$this->placeStandIn('richdocuments');
		Server::get(Installer::class)->installApp('richdocuments');
		$this->enableStandIn('officeonline', 'legacy-apps-failing-disable');
		$appConfig = Server::get(IAppConfig::class);
		$appConfig->setValueString(Application::APP_ID, 'switch_pending', '{"activated":false,"apps":{"richdocuments":"yes","officeonline":"yes"}}', lazy: true);
		$appConfig->setValueString(Application::APP_ID, EditingAvailability::ACTIVATED, 'yes');

		$this->assertSame(4, $this->occ(['--confirm' => true]));
		$this->assertStringContainsString('Enabled again: richdocuments, officeonline.', $this->tester->getErrorOutput());
		$this->assertSame('yes', $appConfig->getValueString('richdocuments', 'enabled'));
		$this->assertFalse($this->availability()->isActivated(), 'the switch had not been made before run 1');
		$this->assertSame('', $appConfig->getValueString(Application::APP_ID, 'switch_pending', '', lazy: true));
	}

	public function testOfficeCheckWarnsWhileALegacyAppIsEnabledAgain(): void {
		Server::get(IAppConfig::class)->setValueString(Application::APP_ID, EditingAvailability::ACTIVATED, 'yes');
		$this->enableStandIn('richdocuments');
		$check = new CommandTester(Server::get(CheckCommand::class));

		$this->assertSame(1, $check->execute([]), $check->getDisplay());
		$this->assertMatchesRegularExpression('/^⚠ Editing in Nextcloud Office: .*"occ app:disable richdocuments"/m', $check->getDisplay());
	}

	public function testARecordWithNoLocksLeftIsNoNews(): void {
		// Killed at its very end, after a switch with nothing to disable.
		$appConfig = Server::get(IAppConfig::class);
		$appConfig->setValueString(Application::APP_ID, 'switch_pending', '{"release":[]}', lazy: true);
		$appConfig->setValueString(Application::APP_ID, EditingAvailability::ACTIVATED, 'yes');

		$this->assertSame(0, $this->occ([]));
		$this->assertSame("Editing in Nextcloud Office is already on. Nothing changed.\n", $this->tester->getDisplay());
	}

	/** @return array<string, array{string}> */
	public static function recordsOfAMadeSwitch(): array {
		return [
			'killed while releasing locks' => ['{"release":["richdocuments"]}'],
			'killed between the last disable and recording it' => ['{"activated":false,"apps":{"richdocuments":"yes"}}'],
		];
	}

	#[DataProvider('recordsOfAMadeSwitch')]
	public function testFinishesAMadeSwitchWithoutTheEditor(string $record): void {
		$this->leaveARunKilledAfterItsLastDisable($record);
		Server::get(IAppConfig::class)->setValueString(Application::APP_ID, 'wopi_url', self::UNREACHABLE_EDITOR);

		$this->assertSame(0, $this->occ([]));
		$this->assertStringContainsString('may still hold Files locks', $this->tester->getDisplay());
		$this->assertSame($record, $this->pendingRecord(), 'a dry run changes nothing');

		$this->assertSame(0, $this->occ(['--confirm' => true]), $this->tester->getErrorOutput());
		$this->assertStringContainsString('already on', $this->tester->getDisplay());
		$this->assertSame('', $this->pendingRecord());
		$this->assertTrue($this->availability()->isActive());
	}

	public function testARollbackAfterARunKilledWhileReleasingIsLeftAlone(): void {
		$this->placeStandIn('eurooffice');
		$record = '{"release":["richdocuments","eurooffice"]}';
		$this->leaveARunKilledAfterItsLastDisable($record);
		Server::get(IAppManager::class)->enableApp('richdocuments');

		foreach ([[], ['--confirm' => true]] as $input) {
			$this->assertSame(5, $this->occ($input), $this->tester->getDisplay());
			$this->assertStringContainsString('Stub eurooffice (eurooffice) may still hold Files locks', $this->tester->getErrorOutput());
			$this->assertSame(['richdocuments'], $this->availability()->enabledLegacyApps());
			$this->assertSame($record, $this->pendingRecord());
		}
	}

	public function testAnAppAKilledRunDidNotNameIsLeftAlone(): void {
		$this->leaveARunKilledAfterItsLastDisable('{"activated":false,"apps":{"richdocuments":"yes"}}');
		$this->enableStandIn('eurooffice');

		$this->assertSame(5, $this->occ(['--confirm' => true]), $this->tester->getDisplay());
		$this->assertStringContainsString('Stub richdocuments (richdocuments) may still hold Files locks', $this->tester->getErrorOutput());
		$this->assertSame(['eurooffice'], $this->availability()->enabledLegacyApps());
	}

	public function testSaysThatItFinishesASwitchStoppedBeforeItsLastDisable(): void {
		$this->enableStandIn('richdocuments');
		$appConfig = Server::get(IAppConfig::class);
		$appConfig->setValueString(Application::APP_ID, 'switch_pending', '{"activated":false,"apps":{"richdocuments":"yes"}}', lazy: true);
		$appConfig->setValueString(Application::APP_ID, EditingAvailability::ACTIVATED, 'yes');

		$this->assertSame(0, $this->occ([]));
		$this->assertStringContainsString('stopped part-way', $this->tester->getDisplay());
		$this->assertSame(['richdocuments'], $this->availability()->enabledLegacyApps());

		$this->assertSame(0, $this->occ(['--confirm' => true]), $this->tester->getErrorOutput());
		$this->assertStringContainsString('stopped part-way', $this->tester->getDisplay());
		$this->assertTrue($this->availability()->isActive());
	}

	private function leaveARunKilledAfterItsLastDisable(string $record): void {
		$this->placeStandIn('richdocuments');
		Server::get(Installer::class)->installApp('richdocuments');
		$appConfig = Server::get(IAppConfig::class);
		$appConfig->setValueString(Application::APP_ID, 'switch_pending', $record, lazy: true);
		$appConfig->setValueString(Application::APP_ID, EditingAvailability::ACTIVATED, 'yes');
		$this->assertSame([], $this->availability()->enabledLegacyApps());
	}

	private function pendingRecord(): string {
		return Server::get(IAppConfig::class)->getValueString(Application::APP_ID, 'switch_pending', '', lazy: true);
	}

	/** @param array<string, mixed> $input */
	private function occ(array $input): int {
		return $this->tester->execute($input, ['capture_stderr_separately' => true]);
	}

	private function availability(): EditingAvailability {
		return Server::get(EditingAvailability::class);
	}
}
