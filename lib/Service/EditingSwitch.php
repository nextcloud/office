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
use OCP\IConfig;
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
		private IConfig $config,
		private LegacyAppLockRelease $lockRelease,
		private SwitchRecord $record,
		private LoggerInterface $logger,
	) {
	}

	/**
	 * @throws SwitchRefusedException
	 */
	public function activate(): SwitchResult {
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

		// disableApp overwrites the stored 'enabled' value; undo writes it back as it was. A run
		// that was killed part-way left its record: the apps it had disabled by then are no longer
		// enabled, so only the record knows them, and whether the switch had been made before.
		$pending = $report->switchInProgress ? $this->record->change() : null;
		$previous = $pending['apps'] ?? [];
		foreach ($apps as $appId) {
			$previous[$appId] = $this->appConfig->getValueString($appId, 'enabled', 'no');
		}
		$wasActivated = $pending['activated'] ?? $report->activated;
		$earlier = array_values(array_diff(array_keys($previous), $apps));
		// Apps an earlier switch disabled, with locks still to release. Recorded along, and left
		// until every app is disabled, so that a run that fails before it has changed nothing.
		$others = array_values(array_diff($report->locksLeft ?? [], array_keys($previous)));

		// Recorded first, then the flag: editing stays off while any legacy app is enabled, so a
		// process killed part-way leaves the ones not yet disabled working, and running the
		// switch again finishes it.
		try {
			$this->record->changing($wasActivated, $previous, $others);
		} catch (\Throwable $e) {
			// An older record stays as it is.
			$this->logger->error('Could not record the switch to Nextcloud Office', ['exception' => $e]);
			throw new SwitchRefusedException(SwitchRefusedException::ACTIVATE_FAILED, [], $e);
		}
		try {
			$this->appConfig->setValueString(Application::APP_ID, EditingAvailability::ACTIVATED, 'yes');
		} catch (\Throwable $e) {
			$this->logger->error('Could not record the switch to Nextcloud Office', ['exception' => $e]);
			if ($pending === null) {
				$this->recordLeft($report->locksLeft ?? []);
			}
			// Otherwise it still names the apps the killed run disabled.
			throw new SwitchRefusedException(SwitchRefusedException::ACTIVATE_FAILED, [], $e);
		}

		$disabled = $earlier;
		foreach ($apps as $appId) {
			try {
				$this->appManager->disableApp($appId);
				$disabled[] = $appId;
			} catch (\Throwable $e) {
				$this->logger->error("Could not disable $appId for the switch to Nextcloud Office", ['exception' => $e]);
				// disableApp may have failed after setting the app disabled (in its uninstall steps).
				$touched = [...$disabled, $appId];
				$restored = $this->restore($touched, $previous);
				if (!$wasActivated) {
					$this->takeBackTheSwitch();
				}
				$notRestored = array_values(array_diff($touched, $restored));
				// These stay disabled, so their Files locks are still for a later run to release.
				$this->recordLeft([...$report->locksLeft ?? [], ...$notRestored]);
				throw new SwitchRefusedException(SwitchRefusedException::DISABLE_FAILED, [
					'app' => $appId,
					'restored' => $restored,
					'not_restored' => $notRestored,
				], $e);
			}
		}

		$this->logger->warning('Switched editing to Nextcloud Office; disabled: {apps}', ['apps' => implode(', ', $disabled) ?: 'none']);

		// The switch is made. From here an app that is enabled again is the admin's rollback, and a
		// rerun has only the locks left to release, for which it needs no editor server.
		// Only now: an undo enables the apps again, and their locks with them are theirs to keep.
		$outcome = $this->releaseAndRecordTheRest([...$disabled, ...$others]);
		return new SwitchResult($disabled, $outcome['released'], $outcome['not_released']);
	}

	/**
	 * Releases the Files locks earlier runs left, killed or unable to. For a switch that is made
	 * (PreflightReport::isSwitched()): it disables nothing.
	 */
	public function releaseLeftLocks(): SwitchResult {
		$outcome = $this->releaseAndRecordTheRest($this->preflight->run()->locksLeft ?? []);
		return new SwitchResult([], $outcome['released'], $outcome['not_released']);
	}

	/**
	 * Records that the switch is made, releases these apps' Files locks, and keeps on record the
	 * apps with a lock that couldn't be released or read, for the next run.
	 *
	 * @param list<string> $appIds
	 * @return array{released: array<string, int>, not_released: array<string, list<int>|null>}
	 */
	private function releaseAndRecordTheRest(array $appIds): array {
		$this->recordReleasing($appIds);
		$outcome = $this->releaseLocks($appIds);
		$this->recordLeft(array_keys($outcome['not_released']));
		return $outcome;
	}

	/**
	 * @param list<string> $appIds
	 * @return array{released: array<string, int>, not_released: array<string, list<int>|null>}
	 */
	private function releaseLocks(array $appIds): array {
		$released = [];
		$notReleased = [];
		foreach ($appIds as $appId) {
			$outcome = $this->lockRelease->release($appId);
			$released[$appId] = $outcome['released'];
			if ($outcome['not_released'] !== []) {
				$notReleased[$appId] = $outcome['not_released'];
			}
		}
		return ['released' => $released, 'not_released' => $notReleased];
	}

	/**
	 * @param list<string> $appIds
	 * @return bool whether it could be written
	 */
	private function recordReleasing(array $appIds): bool {
		try {
			$this->record->releasing($appIds);
			return true;
		} catch (\Throwable $e) {
			$this->logger->error('Could not record which Files locks the switch to Nextcloud Office has left', ['exception' => $e]);
			return false;
		}
	}

	/** @param list<string> $appIds disabled apps that may still hold Files locks */
	private function recordLeft(array $appIds): void {
		if ($appIds !== [] && ($this->recordReleasing($appIds) || $this->record->change() === null)) {
			return;
		}
		// Also where the record can't be replaced and still says a switch is being made: a rerun
		// would undo a rollback, which is worse than forgetting which locks are left.
		$this->forgetRecord();
	}

	private function forgetRecord(): void {
		try {
			$this->record->forget();
		} catch (\Throwable $e) {
			$this->logger->error('Could not clear the record of the switch to Nextcloud Office', ['exception' => $e]);
		}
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
	 * happened, so the apps' background jobs are still registered.
	 *
	 * @param list<string> $appIds
	 * @param array<string, string> $previous each app's stored 'enabled' value before the switch
	 * @return list<string> the ones enabled again
	 */
	private function restore(array $appIds, array $previous): array {
		$restored = [];
		foreach ($appIds as $appId) {
			try {
				$this->reEnable($appId, $previous[$appId] ?? 'no');
				$restored[] = $appId;
			} catch (\Throwable $e) {
				$this->logger->error("Could not enable $appId again after a failed switch to Nextcloud Office", ['exception' => $e]);
			}
		}
		return $restored;
	}

	private function reEnable(string $appId, string $previous): void {
		if ($previous === 'yes') {
			$this->appManager->enableApp($appId);
			return;
		}
		if ($previous === 'no') {
			throw new \RuntimeException("$appId had no stored 'enabled' value to put back");
		}
		// A group list, even an empty one or one naming groups that are gone: what the admin had.
		// enableAppForGroups() can't write it: the legacy apps declare protected types, and core
		// refuses group restrictions for those. Written untyped, as core writes 'enabled': a typed
		// write would make core's next write to it throw a type conflict.
		/** @psalm-suppress DeprecatedMethod OCP's IAppConfig has no untyped setter */
		$this->config->setAppValue($appId, 'enabled', $previous);
	}
}
