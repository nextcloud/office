<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Tests\Unit\Service;

use OCA\Office\Db\LegacyAppHolds;
use OCA\Office\Service\EditingAvailability;
use OCA\Office\Service\PreflightReport;
use OCA\Office\Service\SwitchPreflight;
use OCA\Office\Service\SwitchRecord;
use OCP\App\IAppManager;
use OCP\IAppConfig;
use OCP\IConfig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SwitchPreflightTest extends TestCase {
	/**
	 * @param list<string> $enabledApps
	 * @param array<string, array<string, mixed>> $config app config by namespace
	 * @param array<string, mixed> $system config.php
	 * @param array<string, list<int>> $appLocks the files each app holds a Files app lock on
	 */
	private function preflight(array $enabledApps, array $config = [], array $system = [], array $appLocks = [], int $openInRichdocuments = 0): PreflightReport {
		$config['office'] = ($config['office'] ?? []) + ['wopi_url' => 'https://editor.example'];
		$appManager = $this->createStub(IAppManager::class);
		$appManager->method('isEnabledForAnyone')->willReturnCallback(
			static fn (string $appId): bool => in_array($appId, $enabledApps, true),
		);
		$appConfig = $this->createStub(IAppConfig::class);
		$appConfig->method('getValueString')->willReturnCallback(
			static fn (string $app, string $key, string $default = ''): string => (string)($config[$app][$key] ?? $default),
		);
		$appConfig->method('getAllValues')->willReturnCallback(
			static fn (string $app): array => $config[$app] ?? [],
		);
		$systemConfig = $this->createStub(IConfig::class);
		$systemConfig->method('getSystemValue')->willReturnCallback(
			static fn (string $key, mixed $default = ''): mixed => array_key_exists($key, $system) ? $system[$key] : $default,
		);
		$availability = new EditingAvailability($appManager, $appConfig, $systemConfig);
		$holds = $this->createStub(LegacyAppHolds::class);
		$holds->method('appLockedFileIds')->willReturnCallback(static fn (string $appId): array => $appLocks[$appId] ?? []);
		$holds->method('filesOpenInRichdocuments')->willReturn($openInRichdocuments);
		return (new SwitchPreflight($availability, $appConfig, $systemConfig, $holds, new SwitchRecord($appConfig)))->run();
	}

	public function testNothingToDisableWithoutALegacyApp(): void {
		$report = $this->preflight(['files', 'text']);

		$this->assertSame([], $report->legacyApps);
		$this->assertTrue($report->canSwitch());
		$this->assertFalse($report->isSwitched(), 'not switched until the flag is set');
	}

	public function testListsTheEnabledLegacyAppsInTheOrderTheyAreDisabled(): void {
		$report = $this->preflight(['officeonline', 'eurooffice', 'richdocuments']);

		$this->assertSame(['richdocuments', 'eurooffice', 'officeonline'], $report->legacyApps);
		$this->assertTrue($report->canSwitch());
	}

	public function testRefusedWithoutAConnection(): void {
		$report = $this->preflight([], ['office' => ['wopi_url' => '']]);

		$this->assertFalse($report->canSwitch());
	}

	public function testSwitchedOnceActivatedWithNoLegacyAppEnabled(): void {
		$this->assertTrue($this->preflight([], ['office' => ['editing_activated' => 'yes']])->isSwitched());
	}

	/** @return array<string, array{list<string>, array<string, array<string, string>>}> */
	public static function notSwitched(): array {
		return [
			// Enabled again after the switch: the rollback, so --confirm has work to do.
			'a legacy app enabled again' => [['eurooffice'], ['office' => ['editing_activated' => 'yes']]],
			'no connection' => [[], ['office' => ['editing_activated' => 'yes', 'wopi_url' => '']]],
			'never activated' => [[], []],
			'killed before the flag was written' => [[], ['office' => ['switch_pending' => '{"activated":false,"apps":{"richdocuments":"yes"}}']]],
		];
	}

	/**
	 * @param list<string> $enabled
	 * @param array<string, array<string, string>> $config
	 */
	#[DataProvider('notSwitched')]
	public function testNotSwitched(array $enabled, array $config): void {
		$this->assertFalse($this->preflight($enabled, $config)->isSwitched());
	}

	/** @return array<string, array{string}> */
	public static function recordsOfAMadeSwitch(): array {
		return [
			'killed while releasing' => ['{"release":["richdocuments"]}'],
			'killed between the last disable and recording it' => ['{"activated":false,"apps":{"richdocuments":"yes"}}'],
		];
	}

	#[DataProvider('recordsOfAMadeSwitch')]
	public function testAMadeSwitchThatWasKilledHasOnlyLocksLeft(string $record): void {
		$report = $this->preflight([], ['office' => ['editing_activated' => 'yes', 'switch_pending' => $record]]);

		$this->assertTrue($report->isSwitched());
		$this->assertSame(['richdocuments'], $report->locksLeft);
		$this->assertFalse($report->switchInProgress);
	}

	public function testAKilledReapplyThatDisabledItsAppLeavesTheLocksOfBothSwitches(): void {
		$report = $this->preflight([], ['office' => ['editing_activated' => 'yes', 'switch_pending' => '{"activated":true,"apps":{"eurooffice":"yes"},"release":["richdocuments"]}']]);

		$this->assertTrue($report->isSwitched());
		$this->assertSame(['eurooffice', 'richdocuments'], $report->locksLeft);
	}

	public function testAnAppTheKilledRunDidNotNameIsARollbackOnceTheOthersAreDisabled(): void {
		$report = $this->preflight(['eurooffice'], ['office' => ['editing_activated' => 'yes', 'switch_pending' => '{"activated":false,"apps":{"richdocuments":"yes"}}']]);

		$this->assertTrue($report->isRolledBack());
		$this->assertSame(['richdocuments'], $report->locksLeft);
	}

	public function testAKilledRunThatHadNotMadeTheSwitchIsStillInProgress(): void {
		// Nothing is enabled, but editing is off: more than locks is left to do.
		$report = $this->preflight([], ['office' => ['switch_pending' => '{"activated":false,"apps":{"richdocuments":"yes"}}']]);

		$this->assertTrue($report->switchInProgress);
		$this->assertNull($report->locksLeft);
	}

	public function testAnAppEnabledAgainWhileLocksWereLeftIsARollback(): void {
		$report = $this->preflight(['richdocuments'], ['office' => ['editing_activated' => 'yes', 'switch_pending' => '{"release":["richdocuments"]}']]);

		$this->assertTrue($report->isRolledBack());
	}

	/** @return array<string, array{string}> */
	public static function unreadableRecords(): array {
		return [
			'not JSON' => ['{"activated"'],
			'not an object' => ['"yes"'],
			'activated missing' => ['{"apps":{"richdocuments":"yes"}}'],
			'activated not a boolean' => ['{"activated":"no","apps":{"richdocuments":"yes"}}'],
			'apps not a list' => ['{"activated":false,"apps":"richdocuments"}'],
			'release not a list' => ['{"release":"richdocuments"}'],
		];
	}

	#[DataProvider('unreadableRecords')]
	public function testARecordThatCanNotBeReadIsNoRecord(string $record): void {
		$report = $this->preflight(['eurooffice'], ['office' => ['editing_activated' => 'yes', 'switch_pending' => $record]]);

		$this->assertTrue($report->isRolledBack());
		$this->assertFalse($report->switchInProgress);
		$this->assertNull($report->locksLeft);
	}

	public function testRolledBackWhenALegacyAppIsEnabledAgainAfterTheSwitch(): void {
		$this->assertTrue($this->preflight(['eurooffice'], ['office' => ['editing_activated' => 'yes']])->isRolledBack());
	}

	/** @return array<string, array{list<string>, array<string, array<string, string>>}> */
	public static function notRolledBack(): array {
		return [
			'switched, nothing enabled again' => [[], ['office' => ['editing_activated' => 'yes']]],
			'never switched' => [['eurooffice'], []],
			// A run was killed part-way: the legacy app is still enabled, but no admin enabled it.
			'a switch in progress, with another app enabled since' => [['eurooffice', 'onlyoffice'], ['office' => ['editing_activated' => 'yes', 'switch_pending' => '{"activated":false,"apps":{"eurooffice":"yes"}}']]],
			'a switch in progress' => [['eurooffice'], ['office' => ['editing_activated' => 'yes', 'switch_pending' => '{"activated":false,"apps":{"eurooffice":"yes"}}']]],
		];
	}

	/**
	 * @param list<string> $enabled
	 * @param array<string, array<string, string>> $config
	 */
	#[DataProvider('notRolledBack')]
	public function testNotRolledBack(array $enabled, array $config): void {
		$this->assertFalse($this->preflight($enabled, $config)->isRolledBack());
	}

	/** @return array<string, array{list<string>, array<string, array<string, mixed>>, list<array{app: string, control: string, setting: string}>}> */
	public static function controlsInUse(): array {
		return [
			'richdocuments watermarks' => [['richdocuments'], ['files' => ['watermark_enabled' => 'yes']],
				[['app' => 'richdocuments', 'control' => 'secure_view_watermarks', 'setting' => 'files/watermark_enabled']]],
			'richdocuments use groups' => [['richdocuments'], ['richdocuments' => ['use_groups' => 'staff']],
				[['app' => 'richdocuments', 'control' => 'group_limits', 'setting' => 'richdocuments/use_groups']]],
			'richdocuments edit groups' => [['richdocuments'], ['richdocuments' => ['edit_groups' => 'staff|editors']],
				[['app' => 'richdocuments', 'control' => 'group_limits', 'setting' => 'richdocuments/edit_groups']]],
			'eurooffice watermarks' => [['eurooffice'], ['files' => ['watermark_enabled' => 'yes']],
				[['app' => 'eurooffice', 'control' => 'secure_view_watermarks', 'setting' => 'files/watermark_enabled']]],
			'eurooffice groups' => [['eurooffice'], ['eurooffice' => ['groups' => '["staff"]']],
				[['app' => 'eurooffice', 'control' => 'group_limits', 'setting' => 'eurooffice/groups']]],
			'onlyoffice watermarks' => [['onlyoffice'], ['files' => ['watermark_enabled' => 'yes']],
				[['app' => 'onlyoffice', 'control' => 'secure_view_watermarks', 'setting' => 'files/watermark_enabled']]],
			'onlyoffice groups' => [['onlyoffice'], ['onlyoffice' => ['groups' => '["staff"]']],
				[['app' => 'onlyoffice', 'control' => 'group_limits', 'setting' => 'onlyoffice/groups']]],
			'officeonline use groups' => [['officeonline'], ['officeonline' => ['use_groups' => 'staff']],
				[['app' => 'officeonline', 'control' => 'group_limits', 'setting' => 'officeonline/use_groups']]],
			'officeonline edit groups' => [['officeonline'], ['officeonline' => ['edit_groups' => 'staff']],
				[['app' => 'officeonline', 'control' => 'group_limits', 'setting' => 'officeonline/edit_groups']]],
			// richdocuments enforces secure view for any value but exactly 'no'.
			'watermarks set to an empty value' => [['richdocuments'], ['files' => ['watermark_enabled' => '']],
				[['app' => 'richdocuments', 'control' => 'secure_view_watermarks', 'setting' => 'files/watermark_enabled']]],
			'watermarks set to false' => [['richdocuments'], ['files' => ['watermark_enabled' => 'false']],
				[['app' => 'richdocuments', 'control' => 'secure_view_watermarks', 'setting' => 'files/watermark_enabled']]],
			'watermarks set to No' => [['eurooffice'], ['files' => ['watermark_enabled' => 'No']],
				[['app' => 'eurooffice', 'control' => 'secure_view_watermarks', 'setting' => 'files/watermark_enabled']]],
			// richdocuments restricts to group '' for anything but exactly ''.
			'a group list of a bare separator' => [['richdocuments'], ['richdocuments' => ['use_groups' => '|']],
				[['app' => 'richdocuments', 'control' => 'group_limits', 'setting' => 'richdocuments/use_groups']]],
			'a group list of a space' => [['officeonline'], ['officeonline' => ['use_groups' => ' ']],
				[['app' => 'officeonline', 'control' => 'group_limits', 'setting' => 'officeonline/use_groups']]],
			'a value of another type counts as in use' => [['richdocuments'], ['richdocuments' => ['use_groups' => ['staff']]],
				[['app' => 'richdocuments', 'control' => 'group_limits', 'setting' => 'richdocuments/use_groups']]],
			'eurooffice review, comment and form-filling share permissions' => [['eurooffice'], ['eurooffice' => ['advanced' => 'true']],
				[['app' => 'eurooffice', 'control' => 'share_permissions', 'setting' => 'eurooffice/advanced']]],
			'onlyoffice review, comment and form-filling share permissions' => [['onlyoffice'], ['onlyoffice' => ['advanced' => 'true']],
				[['app' => 'onlyoffice', 'control' => 'share_permissions', 'setting' => 'onlyoffice/advanced']]],
			'one entry per app enforcing a shared key' => [['richdocuments', 'eurooffice'], ['files' => ['watermark_enabled' => 'yes']], [
				['app' => 'richdocuments', 'control' => 'secure_view_watermarks', 'setting' => 'files/watermark_enabled'],
				['app' => 'eurooffice', 'control' => 'secure_view_watermarks', 'setting' => 'files/watermark_enabled'],
			]],
		];
	}

	/**
	 * @param list<string> $enabled
	 * @param array<string, array<string, mixed>> $config
	 * @param list<array{app: string, control: string, setting: string}> $expected
	 */
	#[DataProvider('controlsInUse')]
	public function testAControlInUseRefusesTheSwitch(array $enabled, array $config, array $expected): void {
		$report = $this->preflight($enabled, $config);

		$this->assertSame($expected, $report->blockingControls);
		$this->assertFalse($report->canSwitch());
	}

	/** @return array<string, array{list<string>, array<string, array<string, mixed>>}> */
	public static function controlsNotInUse(): array {
		return [
			'watermarks off' => [['richdocuments', 'eurooffice'], ['files' => ['watermark_enabled' => 'no']]],
			'empty group lists' => [['richdocuments', 'officeonline'], [
				'richdocuments' => ['use_groups' => '', 'edit_groups' => ''],
				'officeonline' => ['use_groups' => '', 'edit_groups' => ''],
			]],
			'empty json group lists' => [['eurooffice', 'onlyoffice'], ['eurooffice' => ['groups' => '[]'], 'onlyoffice' => ['groups' => '']]],
			// eurooffice's getLimitGroups reads these as no limit.
			'json group lists eurooffice ignores' => [['eurooffice', 'onlyoffice'], ['eurooffice' => ['groups' => '{not json'], 'onlyoffice' => ['groups' => '0']]],
			// The enforcing app is disabled, so nothing lapses with the switch.
			'settings of a disabled legacy app' => [['eurooffice'], [
				'richdocuments' => ['use_groups' => 'staff'],
				'officeonline' => ['edit_groups' => 'staff'],
			]],
			'watermarks with only officeonline' => [['officeonline'], ['files' => ['watermark_enabled' => 'yes']]],
			// eurooffice's and onlyoffice's getAdvanced(): only exactly 'true' is on.
			'advanced off' => [['eurooffice', 'onlyoffice'], ['eurooffice' => ['advanced' => 'false'], 'onlyoffice' => ['advanced' => 'TRUE']]],
		];
	}

	/**
	 * @param list<string> $enabled
	 * @param array<string, array<string, mixed>> $config
	 */
	#[DataProvider('controlsNotInUse')]
	public function testControlsNotInUseDoNotRefuse(array $enabled, array $config): void {
		$report = $this->preflight($enabled, $config);

		$this->assertSame([], $report->blockingControls);
		$this->assertTrue($report->canSwitch());
	}

	/** @return array<string, array{string, mixed}> */
	public static function downloadBlocks(): array {
		return [
			'eurooffice, true' => ['eurooffice', true],
			'eurooffice, a truthy string' => ['eurooffice', '1'],
			'onlyoffice, true' => ['onlyoffice', true],
		];
	}

	#[DataProvider('downloadBlocks')]
	public function testAConfigPhpDownloadBlockRefusesTheSwitch(string $appId, mixed $value): void {
		$report = $this->preflight([$appId], [], [$appId => ['disable_download' => $value]]);

		$this->assertSame([['app' => $appId, 'control' => 'download_block', 'setting' => "config.php $appId.disable_download"]], $report->blockingControls);
		$this->assertFalse($report->canSwitch());
	}

	/** @return array<string, array{list<string>, array<string, mixed>}> */
	public static function noDownloadBlock(): array {
		return [
			'false' => [['eurooffice'], ['eurooffice' => ['disable_download' => false]]],
			'other keys only' => [['eurooffice'], ['eurooffice' => ['jwt_secret' => 'x']]],
			'not an array' => [['onlyoffice'], ['onlyoffice' => 'yes']],
			'the app is disabled' => [['richdocuments'], ['eurooffice' => ['disable_download' => true]]],
		];
	}

	/**
	 * @param list<string> $enabled
	 * @param array<string, mixed> $system
	 */
	#[DataProvider('noDownloadBlock')]
	public function testNoDownloadBlock(array $enabled, array $system): void {
		$this->assertSame([], $this->preflight($enabled, [], $system)->blockingControls);
	}

	public function testCountsTheFilesEachAppToDisableHoldsAFilesLockOn(): void {
		$report = $this->preflight(['richdocuments', 'eurooffice'], appLocks: ['richdocuments' => [1, 2], 'onlyoffice' => [3]]);

		$this->assertSame(['richdocuments' => 2, 'eurooffice' => 0], $report->appLocks);
	}

	public function testCountsTheFilesOpenInRichdocumentsWhileItIsEnabled(): void {
		$this->assertSame(['richdocuments' => 3], $this->preflight(['richdocuments'], openInRichdocuments: 3)->openFiles);
		$this->assertSame([], $this->preflight(['eurooffice'], openInRichdocuments: 3)->openFiles);
	}

	public function testEveryLegacyAppHasAnEntryInTheControlsMap(): void {
		// Fails with an undefined key when a legacy app is added without an entry. Whether the
		// entry is complete is for the cases above.
		$report = $this->preflight(EditingAvailability::LEGACY_APPS);

		$this->assertSame(EditingAvailability::LEGACY_APPS, $report->legacyApps);
	}
}
