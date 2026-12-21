<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Service;

/**
 * What the switch to Nextcloud Office would do, as SwitchPreflight found it.
 */
final class PreflightReport {
	public const SECURE_VIEW = 'secure_view_watermarks';
	public const GROUP_LIMITS = 'group_limits';
	public const SHARE_PERMISSIONS = 'share_permissions';
	public const DOWNLOAD_BLOCK = 'download_block';

	/**
	 * @param list<string> $legacyApps enabled legacy apps, in the order the switch disables them
	 * @param list<array{app: string, control: string, setting: string}> $blockingControls
	 * @param bool $switchInProgress a run of the switch was killed part-way and left its record
	 * @param array<string, int> $appLocks files each app to disable holds a Files lock on
	 * @param array<string, int> $openFiles files with an unexpired session in each app that tracks them
	 */
	public function __construct(
		public readonly bool $connectionConfigured,
		public readonly bool $activated,
		public readonly array $legacyApps,
		public readonly array $blockingControls,
		public readonly bool $switchInProgress = false,
		public readonly array $appLocks = [],
		public readonly array $openFiles = [],
	) {
	}

	public function canSwitch(): bool {
		return $this->connectionConfigured && $this->blockingControls === [];
	}

	/**
	 * The switch was made, and an admin has enabled a legacy app again since: the rollback, which
	 * the switch leaves alone unless asked to reapply it.
	 */
	public function isRolledBack(): bool {
		return $this->activated && $this->legacyApps !== [] && !$this->switchInProgress;
	}

	/**
	 * The switch was made and finished, and nothing has been enabled since that it would disable.
	 * After a run killed once every app was disabled, Files locks may be left to release.
	 */
	public function isSwitched(): bool {
		return $this->connectionConfigured && $this->activated && $this->legacyApps === [] && !$this->switchInProgress;
	}
}
