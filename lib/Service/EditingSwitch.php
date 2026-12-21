<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Service;

use OCA\Office\AppInfo\Application;
use OCA\Office\Exception\SwitchRefusedException;
use OCP\App\IAppManager;
use OCP\IAppConfig;
use OCP\IGroup;
use OCP\IGroupManager;
use Psr\Log\LoggerInterface;

/**
 * The switch to Nextcloud Office: the one place that disables the legacy apps and sets the flag
 * EditingAvailability reads. Either the whole switch happens, or what it disabled is enabled
 * again.
 */
final class EditingSwitch {
	public function __construct(
		private SwitchPreflight $preflight,
		private DiscoveryService $discoveryService,
		private IAppManager $appManager,
		private IAppConfig $appConfig,
		private IGroupManager $groupManager,
		private LoggerInterface $logger,
	) {
	}

	/**
	 * @return list<string> the legacy apps disabled
	 * @throws SwitchRefusedException
	 */
	public function activate(): array {
		$report = $this->preflight->run();
		$apps = $report->legacyApps;

		if (!$report->connectionConfigured) {
			throw new SwitchRefusedException(SwitchRefusedException::NO_CONNECTION);
		}
		if ($report->blockingControls !== []) {
			throw new SwitchRefusedException(SwitchRefusedException::CONTROLS_IN_USE, ['blocking_controls' => $report->blockingControls]);
		}
		// The connection may never have been reachable, or have gone away since it was saved.
		if (!$this->discoveryService->refresh(force: true)) {
			throw new SwitchRefusedException(SwitchRefusedException::EDITOR_UNREACHABLE);
		}

		// disableApp forgets a group restriction; restoring puts it back. getAppRestriction()
		// answers [] for an app enabled for all and for one stored as enabled for no group.
		$restrictions = [];
		$enabledForAll = [];
		foreach ($apps as $appId) {
			$restrictions[$appId] = $this->appManager->getAppRestriction($appId);
			$enabledForAll[$appId] = $this->appConfig->getValueString($appId, 'enabled', 'no') === 'yes';
		}

		// Recorded first: editing stays off while any legacy app is enabled, so a process killed
		// part-way leaves the ones not yet disabled working, and running the switch again
		// finishes it.
		try {
			$this->appConfig->setValueString(Application::APP_ID, EditingAvailability::ACTIVATED, 'yes');
		} catch (\Throwable $e) {
			throw new SwitchRefusedException(SwitchRefusedException::ACTIVATE_FAILED, [], $e);
		}

		$disabled = [];
		foreach ($apps as $appId) {
			try {
				$this->appManager->disableApp($appId);
				$disabled[] = $appId;
			} catch (\Throwable $e) {
				// disableApp may have failed after setting the app disabled (in its uninstall steps).
				$touched = [...$disabled, $appId];
				$restored = $this->restore($touched, $restrictions, $enabledForAll);
				if (!$report->activated) {
					$this->takeBackTheSwitch();
				}
				throw new SwitchRefusedException(SwitchRefusedException::DISABLE_FAILED, [
					'app' => $appId,
					'restored' => $restored,
					'not_restored' => array_values(array_diff($touched, $restored)),
				], $e);
			}
		}

		$this->logger->warning('Switched editing to Nextcloud Office; disabled: {apps}', ['apps' => implode(', ', $disabled) ?: 'none']);
		return $disabled;
	}

	private function takeBackTheSwitch(): void {
		try {
			$this->appConfig->deleteKey(Application::APP_ID, EditingAvailability::ACTIVATED);
		} catch (\Throwable $e) {
			// Left set with a legacy app enabled again: editing stays off and the setup check says so.
			$this->logger->error('Could not take back the switch to Nextcloud Office after it failed', ['exception' => $e]);
		}
	}

	/**
	 * Enables again what this switch disabled, so users keep an editor. The disable has only just
	 * happened, so the apps' background jobs are still registered and enableApp is enough.
	 *
	 * @param list<string> $appIds
	 * @param array<string, array<array-key, string>> $restrictions group ids each was enabled for
	 * @param array<string, bool> $enabledForAll
	 * @return list<string> the ones enabled again
	 */
	private function restore(array $appIds, array $restrictions, array $enabledForAll): array {
		$restored = [];
		foreach ($appIds as $appId) {
			try {
				$this->reEnable($appId, $restrictions[$appId] ?? [], $enabledForAll[$appId] ?? false);
				$restored[] = $appId;
			} catch (\Throwable $e) {
				$this->logger->error("Could not enable $appId again after a failed switch to Nextcloud Office", ['exception' => $e]);
			}
		}
		return $restored;
	}

	/**
	 * @param array<array-key, string> $groupIds
	 */
	private function reEnable(string $appId, array $groupIds, bool $enabledForAll): void {
		if ($enabledForAll) {
			$this->appManager->enableApp($appId);
			return;
		}
		if ($groupIds === []) {
			throw new \RuntimeException("$appId was enabled for no group; enabling it for all would widen it");
		}
		$groups = array_values(array_filter(array_map($this->groupManager->get(...), $groupIds), static fn (?IGroup $g): bool => $g !== null));
		if ($groups === []) {
			// Every group it was restricted to is gone: enabling it for all would widen it.
			throw new \RuntimeException("None of the groups $appId was enabled for exists any more");
		}
		$this->appManager->enableAppForGroups($appId, $groups);
	}
}
