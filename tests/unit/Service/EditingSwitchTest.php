<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Tests\Unit\Service;

use OCA\Office\Exception\SwitchRefusedException;
use OCA\Office\Service\DiscoveryService;
use OCA\Office\Service\EditingAvailability;
use OCA\Office\Service\EditingSwitch;
use OCA\Office\Service\SwitchPreflight;
use OCP\App\IAppManager;
use OCP\IAppConfig;
use OCP\IConfig;
use OCP\IGroup;
use OCP\IGroupManager;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class EditingSwitchTest extends TestCase {
	/** @var list<string> */
	private array $enabled = [];
	/** @var array<string, array<string, string>> */
	private array $config = [];
	/** @var list<string> */
	private array $calls = [];
	private bool $editorReachable = true;
	private ?string $failToDisable = null;
	private bool $failToActivate = false;
	/** @var array<string, list<string>> */
	private array $restrictions = [];
	/** @var array<string, string> app config 'enabled' as stored, where it isn't 'yes' or the restriction */
	private array $storedEnabled = [];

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
			$this->calls[] = "enable $id";
			$this->enabled[] = $id;
		});
		$appManager->method('getAppRestriction')->willReturnCallback(fn (string $id): array => $this->restrictions[$id] ?? []);
		$appManager->method('enableAppForGroups')->willReturnCallback(function (string $id, array $groups): void {
			$this->calls[] = "enable $id for " . implode(',', array_map(static fn (IGroup $g): string => $g->getGID(), $groups));
			$this->enabled[] = $id;
		});
		$appConfig = $this->createStub(IAppConfig::class);
		$appConfig->method('getValueString')->willReturnCallback(
			fn (string $app, string $key, string $default = ''): string => $key === 'enabled' ? $this->storedEnabled($app, $default) : ($this->config[$app][$key] ?? $default),
		);
		$appConfig->method('deleteKey')->willReturnCallback(function (string $app, string $key): void {
			$this->calls[] = "delete $app/$key";
			unset($this->config[$app][$key]);
		});
		$appConfig->method('getAllValues')->willReturnCallback(fn (string $app): array => $this->config[$app] ?? []);
		$appConfig->method('setValueString')->willReturnCallback(function (string $app, string $key, string $value): bool {
			if ($this->failToActivate) {
				throw new \RuntimeException('database gone');
			}
			$this->calls[] = "set $app/$key=$value";
			$this->config[$app][$key] = $value;
			return true;
		});
		$discovery = $this->createStub(DiscoveryService::class);
		$discovery->method('refresh')->willReturnCallback(function (): bool {
			$this->calls[] = 'discovery';
			return $this->editorReachable;
		});

		$groupManager = $this->createStub(IGroupManager::class);
		$groupManager->method('get')->willReturnCallback(function (string $gid): ?IGroup {
			if ($gid === 'deleted') {
				return null;
			}
			$group = $this->createStub(IGroup::class);
			$group->method('getGID')->willReturn($gid);
			return $group;
		});

		$availability = new EditingAvailability($appManager, $appConfig, $this->createStub(IConfig::class));
		return new EditingSwitch(new SwitchPreflight($availability, $appConfig), $discovery, $appManager, $appConfig, $groupManager, new NullLogger());
	}

	private function storedEnabled(string $app, string $default): string {
		if (isset($this->storedEnabled[$app])) {
			return $this->storedEnabled[$app];
		}
		if (!in_array($app, $this->enabled, true)) {
			return $default;
		}
		return isset($this->restrictions[$app]) ? json_encode($this->restrictions[$app], JSON_THROW_ON_ERROR) : 'yes';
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

		$disabled = $this->switch()->activate();

		$this->assertSame(['richdocuments', 'eurooffice', 'officeonline'], $disabled);
		// Flag first: editing stays off while any of them is enabled, so a process killed
		// part-way leaves the rest of them working rather than nobody with an editor.
		$this->assertSame([
			'discovery',
			'set office/editing_activated=yes',
			'disable richdocuments', 'disable eurooffice', 'disable officeonline',
		], $this->calls);
	}

	public function testActivatesWithNothingToDisable(): void {
		$this->assertSame([], $this->switch()->activate());
		$this->assertSame(['discovery', 'set office/editing_activated=yes'], $this->calls);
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
			'set office/editing_activated=yes',
			'disable richdocuments', 'disable eurooffice',
			'enable richdocuments', 'enable eurooffice',
			'delete office/editing_activated',
		], $this->calls);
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

	public function testARestoredAppKeepsItsGroupRestriction(): void {
		$this->enabled = ['richdocuments', 'eurooffice'];
		$this->restrictions = ['richdocuments' => ['staff', 'editors']];
		$this->failToDisable = 'eurooffice';

		$e = $this->refusal();

		$this->assertSame(['richdocuments', 'eurooffice'], $e->details['restored']);
		$this->assertContains('enable richdocuments for staff,editors', $this->calls);
		$this->assertNotContains('enable richdocuments', $this->calls, 'never widened to everyone');
	}

	public function testARestrictionToGroupsThatAreAllGoneIsReportedNotWidened(): void {
		$this->enabled = ['richdocuments', 'eurooffice'];
		$this->restrictions = ['richdocuments' => ['deleted']];
		$this->failToDisable = 'eurooffice';

		$e = $this->refusal();

		$this->assertSame(['richdocuments'], $e->details['not_restored']);
		$this->assertNotContains('enable richdocuments', $this->calls);
	}

	public function testAFailedFlagWriteDisablesNothing(): void {
		$this->enabled = ['richdocuments'];
		$this->failToActivate = true;

		$e = $this->refusal();

		$this->assertSame(SwitchRefusedException::ACTIVATE_FAILED, $e->reason);
		$this->assertSame(['discovery'], $this->calls);
		$this->assertSame(['richdocuments'], $this->enabled);
	}

	public function testAnAppStoredAsEnabledForNoGroupIsNotWidenedOnUndo(): void {
		// getAppRestriction() answers [] for both 'yes' and '[]'.
		$this->enabled = ['richdocuments', 'eurooffice'];
		$this->storedEnabled = ['richdocuments' => '[]'];
		$this->failToDisable = 'eurooffice';

		$e = $this->refusal();

		$this->assertSame(['richdocuments'], $e->details['not_restored']);
		$this->assertNotContains('enable richdocuments', $this->calls);
	}
}
