<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Tests\Unit\Service;

use OCA\Office\Db\LegacyAppHolds;
use OCA\Office\Exception\SwitchRefusedException;
use OCA\Office\Service\DiscoveryService;
use OCA\Office\Service\EditingAvailability;
use OCA\Office\Service\EditingSwitch;
use OCA\Office\Service\LegacyAppLockRelease;
use OCA\Office\Service\SwitchPreflight;
use OCA\Office\Service\SwitchRecord;
use OCP\App\IAppManager;
use OCP\Files\File;
use OCP\Files\IRootFolder;
use OCP\Files\Lock\ILockManager;
use OCP\Files\Lock\LockContext;
use OCP\IAppConfig;
use OCP\IConfig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

final class EditingSwitchTest extends TestCase {
	/** @var list<string> */
	private array $enabled = [];
	/** @var array<string, array<string, string>> */
	private array $config = [];
	/** @var list<string> */
	private array $calls = [];
	private bool $editorReachable = true;
	/** @var list<string> errors logged, each with its cause */
	private array $errors = [];
	private ?string $failToDisable = null;
	private ?string $failToEnable = null;
	private bool $failToActivate = false;
	private bool $failToRecord = false;
	private bool $failToForget = false;
	private bool $failToRecordTheMadeSwitch = false;
	private bool $filesLockEnabled = true;
	private bool $locksUnreadableOnceDisabled = false;
	/** @var array<string, string> app config 'enabled' as stored, where it isn't 'yes' or the restriction */
	private array $storedEnabled = [];
	/** @var array<string, list<int>> the files each app holds a Files app lock on */
	private array $appLocks = [];

	protected function setUp(): void {
		$this->config = ['office' => ['wopi_url' => 'https://editor.example']];
	}

	private function switch(): EditingSwitch {
		$appManager = $this->createStub(IAppManager::class);
		$appManager->method('isEnabledForAnyone')->willReturnCallback(fn (string $id): bool => in_array($id, $this->enabled, true));
		$appManager->method('disableApp')->willReturnCallback(function (string $id): void {
			$this->calls[] = "disable $id";
			$this->enabled = array_values(array_diff($this->enabled, [$id]));
			if ($id === $this->failToDisable) {
				throw new \RuntimeException('uninstall step failed');
			}
		});
		$appManager->method('enableApp')->willReturnCallback(function (string $id): void {
			if ($id === $this->failToEnable) {
				throw new \RuntimeException('cannot be enabled');
			}
			$this->calls[] = "enable $id";
			$this->enabled[] = $id;
		});
		// As core: every legacy app declares prevent_group_restriction, a protected type.
		$appManager->method('enableAppForGroups')->willThrowException(new \InvalidArgumentException("can't be enabled for groups."));
		$appConfig = $this->createStub(IAppConfig::class);
		$appConfig->method('getValueString')->willReturnCallback(
			fn (string $app, string $key, string $default = ''): string => $key === 'enabled' ? $this->storedEnabled($app, $default) : ($this->config[$app][$key] ?? $default),
		);
		$appConfig->method('deleteKey')->willReturnCallback(function (string $app, string $key): void {
			$this->calls[] = "delete $app/$key";
			if ($this->failToForget && $key === 'switch_pending') {
				throw new \RuntimeException('database gone');
			}
			unset($this->config[$app][$key]);
		});
		$appConfig->method('getAllValues')->willReturnCallback(fn (string $app): array => $this->config[$app] ?? []);
		$appConfig->method('setValueString')->willReturnCallback(function (string $app, string $key, string $value): bool {
			if ($this->failToRecord && $key === 'switch_pending') {
				throw new \RuntimeException('database gone');
			}
			if ($this->failToRecordTheMadeSwitch && $key === 'switch_pending' && str_starts_with($value, '{"release"')) {
				throw new \RuntimeException('database gone');
			}
			if ($this->failToActivate && $key === 'editing_activated') {
				throw new \RuntimeException('database gone');
			}
			$this->calls[] = "set $app/$key=$value";
			$this->config[$app][$key] = $value;
			return true;
		});
		$config = $this->createStub(IConfig::class);
		// Untyped, as core writes 'enabled'.
		$config->method('setAppValue')->willReturnCallback(function (string $app, string $key, string $value): void {
			$this->calls[] = "set untyped $app/$key=$value";
		});
		$discovery = $this->createStub(DiscoveryService::class);
		$discovery->method('refresh')->willReturnCallback(function (): bool {
			$this->calls[] = 'discovery';
			return $this->editorReachable;
		});

		$holds = $this->createStub(LegacyAppHolds::class);
		$holds->method('appLockedFileIds')->willReturnCallback(function (string $appId): array {
			// The preflight reads them too, before the app is disabled.
			if ($this->locksUnreadableOnceDisabled && !in_array($appId, $this->enabled, true)) {
				throw new \RuntimeException('database gone');
			}
			return $this->appLocks[$appId] ?? [];
		});
		$rootFolder = $this->createStub(IRootFolder::class);
		$rootFolder->method('getFirstNodeById')->willReturnCallback(function (int $id): File {
			$file = $this->createStub(File::class);
			$file->method('getId')->willReturn($id);
			return $file;
		});
		$lockManager = $this->createStub(ILockManager::class);
		$lockManager->method('isLockProviderAvailable')->willReturnCallback(fn (): bool => $this->filesLockEnabled);
		$lockManager->method('unlock')->willReturnCallback(function (LockContext $lock): void {
			$owner = $lock->getOwner();
			$fileId = $lock->getNode()->getId();
			$this->calls[] = "unlock $owner #$fileId";
			$this->appLocks[$owner] = array_values(array_diff($this->appLocks[$owner] ?? [], [$fileId]));
		});

		$record = new SwitchRecord($appConfig);
		$availability = new EditingAvailability($appManager, $appConfig, $this->createStub(IConfig::class));
		return new EditingSwitch(
			new SwitchPreflight($availability, $appConfig, $this->createStub(IConfig::class), $holds, $record),
			$discovery, $appManager, $appConfig, $config,
			new LegacyAppLockRelease($holds, $rootFolder, $lockManager, new NullLogger()),
			$record,
			$this->logger(),
		);
	}

	private function logger(): LoggerInterface {
		$logger = $this->createStub(LoggerInterface::class);
		$logger->method('error')->willReturnCallback(function (string|\Stringable $message, array $context = []): void {
			$cause = $context['exception'] ?? null;
			$this->errors[] = $message . ': ' . ($cause instanceof \Throwable ? $cause->getMessage() : 'no cause');
		});
		return $logger;
	}

	private function storedEnabled(string $app, string $default): string {
		if (isset($this->storedEnabled[$app])) {
			return $this->storedEnabled[$app];
		}
		if (!in_array($app, $this->enabled, true)) {
			return $default;
		}
		return 'yes';
	}

	private function refusal(): SwitchRefusedException {
		try {
			$this->switch()->activate();
		} catch (SwitchRefusedException $e) {
			return $e;
		}
		$this->fail('activation was not refused');
	}

	public function testRecordsTheSwitchThenDisablesTheLegacyAppsInAFixedOrder(): void {
		$this->enabled = ['officeonline', 'eurooffice', 'richdocuments'];

		$disabled = $this->switch()->activate()->disabled;

		$this->assertSame(['richdocuments', 'eurooffice', 'officeonline'], $disabled);
		// Flag first: editing stays off while any of them is enabled, so a process killed
		// part-way leaves the rest of them working rather than nobody with an editor.
		$this->assertSame([
			'discovery',
			'set office/switch_pending={"activated":false,"apps":{"richdocuments":"yes","eurooffice":"yes","officeonline":"yes"}}',
			'set office/editing_activated=yes',
			'disable richdocuments', 'disable eurooffice', 'disable officeonline',
			'set office/switch_pending={"release":["richdocuments","eurooffice","officeonline"]}',
			'delete office/switch_pending',
		], $this->calls);
	}

	public function testActivatesWithNothingToDisable(): void {
		$this->assertSame([], $this->switch()->activate()->disabled);
		$this->assertSame([
			'discovery',
			'set office/switch_pending={"activated":false,"apps":[]}',
			'set office/editing_activated=yes',
			'set office/switch_pending={"release":[]}',
			'delete office/switch_pending',
		], $this->calls);
	}

	public function testRefusedWithoutAConnection(): void {
		$this->config['office']['wopi_url'] = '';
		$this->enabled = ['richdocuments'];

		$this->assertSame(SwitchRefusedException::NO_CONNECTION, $this->refusal()->reason);
		$this->assertSame([], $this->calls);
	}

	public function testRefusedWhileALegacyAppEnforcesAControl(): void {
		$this->enabled = ['richdocuments'];
		$this->config['files'] = ['watermark_enabled' => 'yes'];

		$e = $this->refusal();

		$this->assertSame(SwitchRefusedException::CONTROLS_IN_USE, $e->reason);
		$this->assertSame('files/watermark_enabled', $e->details['blocking_controls'][0]['setting']);
		$this->assertSame([], $this->calls);
	}

	public function testRefusedWhenTheEditorCannotBeReachedNow(): void {
		$this->enabled = ['richdocuments'];
		$this->editorReachable = false;

		$this->assertSame(SwitchRefusedException::EDITOR_UNREACHABLE, $this->refusal()->reason);
		$this->assertSame(['discovery'], $this->calls);
	}

	public function testAFailedDisableReEnablesWhatWasDisabledAndTakesBackTheSwitch(): void {
		$this->enabled = ['richdocuments', 'eurooffice', 'onlyoffice'];
		$this->failToDisable = 'eurooffice';

		$e = $this->refusal();

		$this->assertSame(SwitchRefusedException::DISABLE_FAILED, $e->reason);
		$this->assertSame(['app' => 'eurooffice', 'restored' => ['richdocuments', 'eurooffice'], 'not_restored' => []], $e->details);
		$this->assertSame([
			'discovery',
			'set office/switch_pending={"activated":false,"apps":{"richdocuments":"yes","eurooffice":"yes","onlyoffice":"yes"}}',
			'set office/editing_activated=yes',
			'disable richdocuments', 'disable eurooffice',
			'enable richdocuments', 'enable eurooffice',
			'delete office/editing_activated',
			'delete office/switch_pending',
		], $this->calls);
	}

	public function testTheCauseOfAFailureIsLogged(): void {
		// The command points to the log for both.
		$this->enabled = ['richdocuments'];
		$this->failToDisable = 'richdocuments';
		$this->refusal();
		$this->assertSame(['Could not disable richdocuments for the switch to Nextcloud Office: uninstall step failed'], $this->errors);

		$this->errors = [];
		$this->failToActivate = true;
		$this->refusal();
		$this->assertSame(['Could not record the switch to Nextcloud Office: database gone'], $this->errors);
	}

	public function testAFailedDisableAfterARollbackKeepsTheEarlierSwitch(): void {
		// Switched before, then eurooffice was enabled again; switching again fails.
		$this->config['office']['editing_activated'] = 'yes';
		$this->enabled = ['eurooffice'];
		$this->failToDisable = 'eurooffice';

		$this->refusal();

		$this->assertNotContains('delete office/editing_activated', $this->calls);
		$this->assertSame('yes', $this->config['office']['editing_activated']);
	}

	public function testARestoredAppGetsItsStoredGroupRestrictionBackAsItWas(): void {
		// Core refuses enableAppForGroups for the legacy apps (protected types), so a restriction
		// can only have come from a raw write; it goes back the same way.
		$this->enabled = ['richdocuments', 'eurooffice'];
		$this->storedEnabled = ['richdocuments' => '["staff","editors"]'];
		$this->failToDisable = 'eurooffice';

		$e = $this->refusal();

		$this->assertSame(['richdocuments', 'eurooffice'], $e->details['restored']);
		$this->assertContains('set untyped richdocuments/enabled=["staff","editors"]', $this->calls);
		$this->assertNotContains('enable richdocuments', $this->calls, 'never widened to everyone');
	}

	public function testARestrictionToGroupsThatAreGoneIsPutBackAsItWas(): void {
		$this->enabled = ['richdocuments', 'eurooffice'];
		$this->storedEnabled = ['richdocuments' => '["deleted"]'];
		$this->failToDisable = 'eurooffice';

		$e = $this->refusal();

		$this->assertContains('richdocuments', $e->details['restored']);
		$this->assertContains('set untyped richdocuments/enabled=["deleted"]', $this->calls);
		$this->assertNotContains('enable richdocuments', $this->calls);
	}

	public function testAFailedFlagWriteDisablesNothing(): void {
		$this->enabled = ['richdocuments'];
		$this->failToActivate = true;

		$e = $this->refusal();

		$this->assertSame(SwitchRefusedException::ACTIVATE_FAILED, $e->reason);
		$this->assertSame(['richdocuments'], $this->enabled);
		$this->assertArrayNotHasKey('switch_pending', $this->config['office'], 'nothing is left for a rerun to finish');
	}

	public function testFinishingAKilledRunFirstRecordsThatTheSwitchIsMade(): void {
		// Killed after its last disable, before it could record that. If finishing it fails too, an
		// app enabled again must still count as a rollback.
		$this->config['office'] += ['editing_activated' => 'yes', 'switch_pending' => '{"activated":false,"apps":{"richdocuments":"yes"}}'];
		$this->failToForget = true;

		$this->switch()->releaseLeftLocks();

		$this->assertSame('{"release":["richdocuments"]}', $this->config['office']['switch_pending']);
	}

	public function testAReapplyThatCanNotBeRecordedKeepsTheListOfLocksLeft(): void {
		$this->config['office'] += ['editing_activated' => 'yes', 'switch_pending' => '{"release":["richdocuments"]}'];
		$this->enabled = ['eurooffice'];
		$this->failToActivate = true;

		$this->refusal();

		$this->assertSame('{"release":["richdocuments"]}', $this->config['office']['switch_pending']);
	}

	public function testAReapplyWhoseChangeCanNotBeRecordedLeavesAnOlderRecordAsItWas(): void {
		// Killed after its last disable; eurooffice was enabled since. richdocuments may still hold locks.
		$record = '{"activated":false,"apps":{"richdocuments":"yes"}}';
		$this->config['office'] += ['editing_activated' => 'yes', 'switch_pending' => $record];
		$this->enabled = ['eurooffice'];
		$this->failToRecord = true;

		$this->refusal();

		$this->assertSame($record, $this->config['office']['switch_pending']);
	}

	public function testAFailedReapplyKeepsTheListOfLocksLeft(): void {
		$this->config['office'] += ['editing_activated' => 'yes', 'switch_pending' => '{"release":["richdocuments"]}'];
		$this->enabled = ['eurooffice'];
		$this->failToDisable = 'eurooffice';

		$this->refusal();

		$this->assertSame('{"release":["richdocuments"]}', $this->config['office']['switch_pending']);
	}

	public function testAFailedReapplyThatCanNotPutTheListBackLeavesNoRecordOfAChange(): void {
		// The record of the change would make a rerun disable eurooffice, which was enabled again.
		$this->config['office'] += ['editing_activated' => 'yes', 'switch_pending' => '{"release":["richdocuments"]}'];
		$this->enabled = ['eurooffice'];
		$this->failToDisable = 'eurooffice';
		$this->failToRecordTheMadeSwitch = true;

		$this->refusal();

		$this->assertArrayNotHasKey('switch_pending', $this->config['office']);
	}

	public function testAListThatCanNotBeRewrittenIsKept(): void {
		$this->config['office'] += ['editing_activated' => 'yes', 'switch_pending' => '{"release":["richdocuments"]}'];
		$this->appLocks = ['richdocuments' => [5]];
		$this->filesLockEnabled = false;
		$this->failToRecord = true;

		$this->switch()->releaseLeftLocks();

		$this->assertSame('{"release":["richdocuments"]}', $this->config['office']['switch_pending']);
	}

	public function testAnAppThatCouldNotBeEnabledAgainKeepsItsLocksOnRecord(): void {
		$this->enabled = ['richdocuments', 'eurooffice'];
		$this->failToDisable = 'eurooffice';
		$this->failToEnable = 'richdocuments';

		$this->assertSame(['richdocuments'], $this->refusal()->details['not_restored']);
		$this->assertSame('{"release":["richdocuments"]}', $this->config['office']['switch_pending']);
		$this->assertArrayNotHasKey('editing_activated', $this->config['office']);
	}

	public function testAFailedFlagWriteKeepsTheRecordOfAnEarlierKilledRun(): void {
		$this->config['office']['switch_pending'] = '{"activated":false,"apps":{"richdocuments":"yes","eurooffice":"yes"}}';
		$this->enabled = ['eurooffice'];
		$this->failToActivate = true;

		$this->refusal();

		$this->assertSame('{"activated":false,"apps":{"richdocuments":"yes","eurooffice":"yes"}}', $this->config['office']['switch_pending']);
	}

	public function testAnAppStoredAsEnabledForNoGroupGetsThatBackNotEveryone(): void {
		// getAppRestriction() answers [] for both 'yes' and '[]'.
		$this->enabled = ['richdocuments', 'eurooffice'];
		$this->storedEnabled = ['richdocuments' => '[]'];
		$this->failToDisable = 'eurooffice';

		$e = $this->refusal();

		$this->assertContains('set untyped richdocuments/enabled=[]', $this->calls);
		$this->assertNotContains('enable richdocuments', $this->calls);
	}

	public function testRecordsWhatItIsAboutToChangeBeforeTheFirstChange(): void {
		$this->enabled = ['eurooffice', 'richdocuments'];

		$this->switch()->activate();

		$this->assertSame([
			'discovery',
			'set office/switch_pending={"activated":false,"apps":{"richdocuments":"yes","eurooffice":"yes"}}',
			'set office/editing_activated=yes',
			'disable richdocuments', 'disable eurooffice',
			'set office/switch_pending={"release":["richdocuments","eurooffice"]}',
			'delete office/switch_pending',
		], $this->calls);
	}

	public function testAfterAnInterruptedRunAFailingRerunRestoresWhatTheFirstRunDisabled(): void {
		// Run 1 recorded both, set the flag, disabled richdocuments and was killed.
		$this->config['office']['switch_pending'] = '{"activated":false,"apps":{"richdocuments":"yes","eurooffice":"yes"}}';
		$this->config['office']['editing_activated'] = 'yes';
		$this->enabled = ['eurooffice'];
		$this->failToDisable = 'eurooffice';

		$e = $this->refusal();

		$this->assertSame(SwitchRefusedException::DISABLE_FAILED, $e->reason);
		$this->assertEqualsCanonicalizing(['richdocuments', 'eurooffice'], $e->details['restored']);
		$this->assertContains('enable richdocuments', $this->calls);
		// The flag wasn't set before run 1, so it is taken back.
		$this->assertContains('delete office/editing_activated', $this->calls);
		$this->assertContains('delete office/switch_pending', $this->calls);
	}

	public function testAfterAnInterruptedRunASuccessfulRerunReportsWhatTheFirstRunDisabled(): void {
		$this->config['office']['switch_pending'] = '{"activated":false,"apps":{"richdocuments":"yes","eurooffice":"yes"}}';
		$this->config['office']['editing_activated'] = 'yes';
		$this->enabled = ['eurooffice'];

		$disabled = $this->switch()->activate()->disabled;

		$this->assertSame(['richdocuments', 'eurooffice'], $disabled);
		$this->assertContains('delete office/switch_pending', $this->calls);
	}

	public function testARecordThatCanNotBeWrittenStopsTheSwitchBeforeAnyChange(): void {
		$this->enabled = ['richdocuments'];
		$this->failToRecord = true;

		$this->assertSame(SwitchRefusedException::ACTIVATE_FAILED, $this->refusal()->reason);
		$this->assertSame(['discovery'], $this->calls);
	}

	public function testReleasesTheDisabledAppsFilesLocksOnceTheSwitchIsDone(): void {
		$this->enabled = ['richdocuments', 'eurooffice'];
		$this->appLocks = ['richdocuments' => [5, 6], 'eurooffice' => [7], 'onlyoffice' => [8]];

		$result = $this->switch()->activate();

		$this->assertSame(['richdocuments' => 2, 'eurooffice' => 1], $result->released);
		$this->assertSame([
			'disable richdocuments', 'disable eurooffice',
			// The switch is made: from here a rerun has only the locks left.
			'set office/switch_pending={"release":["richdocuments","eurooffice"]}',
			'unlock richdocuments #5', 'unlock richdocuments #6', 'unlock eurooffice #7',
			// Only now: a run killed while releasing leaves the record for the next one.
			'delete office/switch_pending',
		], array_slice($this->calls, -7));
	}

	public function testLocksThatCanNotBeReadAreReportedAndDoNotStopTheSwitch(): void {
		$this->enabled = ['richdocuments'];
		$this->locksUnreadableOnceDisabled = true;

		$result = $this->switch()->activate();

		$this->assertSame(['richdocuments'], $result->disabled);
		$this->assertSame(['richdocuments' => null], $result->notReleased);
		$this->assertSame('{"release":["richdocuments"]}', $this->config['office']['switch_pending']);
	}

	public function testAFailedSwitchReleasesNoLock(): void {
		$this->enabled = ['richdocuments', 'eurooffice'];
		$this->appLocks = ['richdocuments' => [5]];
		$this->failToDisable = 'eurooffice';

		$this->refusal();

		$this->assertSame([], array_values(array_filter($this->calls, static fn (string $call): bool => str_starts_with($call, 'unlock'))));
	}

	public function testReleasesTheLocksOfAnAppAnInterruptedRunDisabled(): void {
		$this->config['office']['switch_pending'] = '{"activated":false,"apps":{"richdocuments":"yes","eurooffice":"yes"}}';
		$this->config['office']['editing_activated'] = 'yes';
		$this->enabled = ['eurooffice'];
		$this->appLocks = ['richdocuments' => [5]];

		$result = $this->switch()->activate();

		$this->assertSame(['richdocuments' => 1, 'eurooffice' => 0], $result->released);
		$this->assertContains('unlock richdocuments #5', $this->calls);
	}

	public function testReleasesOnlyTheLocksAMadeSwitchLeft(): void {
		$this->config['office'] += ['editing_activated' => 'yes', 'switch_pending' => '{"release":["richdocuments"]}'];
		$this->appLocks = ['richdocuments' => [5], 'eurooffice' => [7]];
		$this->editorReachable = false;

		$result = $this->switch()->releaseLeftLocks();

		$this->assertSame([], $result->disabled);
		$this->assertSame(['richdocuments' => 1], $result->released);
		$this->assertSame(['set office/switch_pending={"release":["richdocuments"]}', 'unlock richdocuments #5', 'delete office/switch_pending'], $this->calls);
	}

	public function testReapplyingARollbackReleasesTheLocksTheFirstSwitchLeft(): void {
		// Killed while releasing both apps' locks, then an admin enabled eurooffice again.
		$this->config['office'] += ['editing_activated' => 'yes', 'switch_pending' => '{"release":["richdocuments","eurooffice"]}'];
		$this->enabled = ['eurooffice'];
		$this->appLocks = ['richdocuments' => [5], 'eurooffice' => [7]];

		$result = $this->switch()->activate();

		$this->assertSame(['eurooffice'], $result->disabled);
		$this->assertEqualsCanonicalizing(['richdocuments' => 1, 'eurooffice' => 1], $result->released);
		$this->assertArrayNotHasKey('switch_pending', $this->config['office']);
	}

	/** @return iterable<string, array{'failToActivate'|'failToDisable'}> */
	public static function failuresOfAReapply(): iterable {
		yield 'recording it' => ['failToActivate'];
		yield 'disabling the app' => ['failToDisable'];
	}

	#[DataProvider('failuresOfAReapply')]
	public function testAFailedReapplyReleasesNoLock(string $failure): void {
		$this->config['office'] += ['editing_activated' => 'yes', 'switch_pending' => '{"release":["richdocuments"]}'];
		$this->enabled = ['eurooffice'];
		$this->appLocks = ['richdocuments' => [5], 'eurooffice' => [7]];
		$this->{$failure} = $failure === 'failToDisable' ? 'eurooffice' : true;

		$this->refusal();

		$this->assertSame([], array_values(array_filter($this->calls, static fn (string $call): bool => str_starts_with($call, 'unlock'))));
	}

	public function testAReapplyRecordsTheLocksTheFirstSwitchLeftAlongWithItsOwnChange(): void {
		// Killed at any point, it must leave them for the next run.
		$this->config['office'] += ['editing_activated' => 'yes', 'switch_pending' => '{"release":["richdocuments"]}'];
		$this->enabled = ['eurooffice'];

		$this->switch()->activate();

		$this->assertSame([
			'discovery',
			'set office/switch_pending={"activated":true,"apps":{"eurooffice":"yes"},"release":["richdocuments"]}',
			'set office/editing_activated=yes',
			'disable eurooffice',
			'set office/switch_pending={"release":["eurooffice","richdocuments"]}',
			'delete office/switch_pending',
		], $this->calls);
	}

	public function testFinishingAKilledReapplyReleasesTheLocksTheFirstSwitchLeft(): void {
		$this->config['office'] += ['editing_activated' => 'yes', 'switch_pending' => '{"activated":true,"apps":{"eurooffice":"yes"},"release":["richdocuments"]}'];
		$this->enabled = ['eurooffice'];
		$this->appLocks = ['richdocuments' => [5], 'eurooffice' => [7]];

		$this->assertSame(['eurooffice' => 1, 'richdocuments' => 1], $this->switch()->activate()->released);
	}

	public function testAFailedReapplyKeepsAnAppOfTheFirstSwitchDisabled(): void {
		$this->config['office'] += ['editing_activated' => 'yes', 'switch_pending' => '{"release":["richdocuments"]}'];
		$this->enabled = ['eurooffice'];
		$this->failToDisable = 'eurooffice';

		$this->assertSame(['eurooffice'], $this->refusal()->details['restored']);
		$this->assertNotContains('enable richdocuments', $this->calls);
		$this->assertNotContains('delete office/editing_activated', $this->calls);
	}

	public function testLocksThatCouldNotBeReleasedAreTriedAgainByTheNextRun(): void {
		$this->enabled = ['richdocuments', 'eurooffice'];
		$this->appLocks = ['richdocuments' => [5]];
		$this->filesLockEnabled = false;

		$this->assertSame(['richdocuments' => [5]], $this->switch()->activate()->notReleased);
		$this->assertSame('{"release":["richdocuments"]}', $this->config['office']['switch_pending']);

		$this->assertSame(['richdocuments' => [5]], $this->switch()->releaseLeftLocks()->notReleased);
		$this->assertSame('{"release":["richdocuments"]}', $this->config['office']['switch_pending']);

		$this->filesLockEnabled = true;
		$this->assertSame(['richdocuments' => 1], $this->switch()->releaseLeftLocks()->released);
		$this->assertArrayNotHasKey('switch_pending', $this->config['office']);
	}

	public function testAMadeSwitchThatCanNotBeRecordedStillCountsAndLeavesNoOldRecord(): void {
		// The old record says the switch is being made: a rerun would undo a rollback.
		$this->enabled = ['richdocuments'];
		$this->appLocks = ['richdocuments' => [5]];
		$this->filesLockEnabled = false;
		$this->failToRecordTheMadeSwitch = true;

		$this->assertSame(['richdocuments'], $this->switch()->activate()->disabled);
		$this->assertArrayNotHasKey('switch_pending', $this->config['office']);
		$this->assertSame(['Could not record which Files locks the switch to Nextcloud Office has left: database gone'], array_values(array_unique($this->errors)));
	}

	public function testAFailedReapplyAfterAKilledRunThatMadeTheSwitchKeepsIt(): void {
		// Killed between its last disable and recording it; eurooffice, which it didn't name, was enabled since.
		$this->config['office'] += ['editing_activated' => 'yes', 'switch_pending' => '{"activated":false,"apps":{"richdocuments":"yes"}}'];
		$this->enabled = ['eurooffice'];
		$this->failToDisable = 'eurooffice';

		$this->assertSame(['eurooffice'], $this->refusal()->details['restored']);
		$this->assertSame('yes', $this->config['office']['editing_activated']);
		$this->assertSame('{"release":["richdocuments"]}', $this->config['office']['switch_pending']);
	}

	public function testARecordThatCanNotBeClearedStillSaysTheSwitchIsMade(): void {
		$this->enabled = ['richdocuments'];
		$this->failToForget = true;

		$this->assertSame(['richdocuments'], $this->switch()->activate()->disabled);
		$this->assertSame('{"release":["richdocuments"]}', $this->config['office']['switch_pending']);
	}

	public function testAFailingRerunPutsBackWhatTheAdminSetSinceTheKilledRun(): void {
		// The killed run recorded 'yes'; the admin has restricted the app to a group since.
		$this->config['office'] += ['editing_activated' => 'yes', 'switch_pending' => '{"activated":false,"apps":{"richdocuments":"yes","eurooffice":"yes"}}'];
		$this->enabled = ['richdocuments', 'eurooffice'];
		$this->storedEnabled = ['richdocuments' => '["staff"]'];
		$this->failToDisable = 'eurooffice';

		$this->refusal();

		$this->assertContains('set untyped richdocuments/enabled=["staff"]', $this->calls);
		$this->assertNotContains('enable richdocuments', $this->calls);
	}
}
