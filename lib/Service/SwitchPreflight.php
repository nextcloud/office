<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Service;

use OCA\Office\Db\LegacyAppHolds;
use OCP\IAppConfig;
use OCP\IConfig;

/**
 * What the switch to Nextcloud Office would do: the legacy apps it would disable, and the controls
 * they enforce that office doesn't have yet. A control in use refuses the switch, so nothing an
 * admin relies on lapses silently.
 */
final class SwitchPreflight {
	/**
	 * Controls a legacy app enforces itself and office doesn't yet, by the app that enforces them:
	 * [app config namespace, key, how a value counts as "in use", control].
	 *
	 * @var array<string, list<array{string, string, 'flag'|'list'|'json'|'true', string}>>
	 */
	private const CONTROLS = [
		'richdocuments' => [
			// Secure view and watermarks both hang off this key (richdocuments' SecureViewService).
			['files', 'watermark_enabled', 'flag', PreflightReport::SECURE_VIEW],
			['richdocuments', 'use_groups', 'list', PreflightReport::GROUP_LIMITS],
			['richdocuments', 'edit_groups', 'list', PreflightReport::GROUP_LIMITS],
		],
		'eurooffice' => [
			['files', 'watermark_enabled', 'flag', PreflightReport::SECURE_VIEW],
			['eurooffice', 'groups', 'json', PreflightReport::GROUP_LIMITS],
			// "Advanced" sharing: review, comment and form-filling permissions on shares that can edit.
			['eurooffice', 'advanced', 'true', PreflightReport::SHARE_PERMISSIONS],
		],
		'onlyoffice' => [
			['files', 'watermark_enabled', 'flag', PreflightReport::SECURE_VIEW],
			['onlyoffice', 'groups', 'json', PreflightReport::GROUP_LIMITS],
			['onlyoffice', 'advanced', 'true', PreflightReport::SHARE_PERMISSIONS],
		],
		'officeonline' => [
			['officeonline', 'use_groups', 'list', PreflightReport::GROUP_LIMITS],
			['officeonline', 'edit_groups', 'list', PreflightReport::GROUP_LIMITS],
		],
	];

	/**
	 * Controls in config.php, as `'<app>' => ['disable_download' => true]`: download and print
	 * blocked for everyone (eurooffice's and onlyoffice's getDisableDownload()).
	 */
	private const DOWNLOAD_BLOCKS = ['eurooffice', 'onlyoffice'];

	public function __construct(
		private EditingAvailability $availability,
		private IAppConfig $appConfig,
		private IConfig $config,
		private LegacyAppHolds $holds,
		private SwitchRecord $record,
	) {
	}

	public function run(): PreflightReport {
		$apps = $this->availability->enabledLegacyApps();

		$controls = [];
		$appLocks = [];
		foreach ($apps as $appId) {
			$appLocks[$appId] = count($this->holds->appLockedFileIds($appId));
			foreach (self::CONTROLS[$appId] as [$namespace, $key, $kind, $control]) {
				if ($this->inUse($namespace, $key, $kind)) {
					$controls[] = ['app' => $appId, 'control' => $control, 'setting' => "$namespace/$key"];
				}
			}
			if (in_array($appId, self::DOWNLOAD_BLOCKS, true) && $this->blocksDownload($appId)) {
				$controls[] = ['app' => $appId, 'control' => PreflightReport::DOWNLOAD_BLOCK, 'setting' => "config.php $appId.disable_download"];
			}
		}

		$activated = $this->availability->isActivated();
		$change = $this->record->change();
		$locksLeft = $this->record->release();
		if ($change !== null && $activated && array_intersect($apps, array_keys($change['apps'])) === []) {
			// Killed between the last disable and recording it: only the locks can be left. An app
			// the record doesn't name was enabled since, as after any other switch.
			$locksLeft = [...array_keys($change['apps']), ...$locksLeft ?? []];
			$change = null;
		}

		return new PreflightReport(
			connectionConfigured: $this->availability->isConnectionConfigured(),
			activated: $activated,
			legacyApps: $apps,
			blockingControls: $controls,
			switchInProgress: $change !== null,
			locksLeft: $locksLeft,
			appLocks: $appLocks,
			// Only richdocuments keeps its sessions where they can be counted.
			openFiles: in_array('richdocuments', $apps, true) ? ['richdocuments' => $this->holds->filesOpenInRichdocuments()] : [],
		);
	}

	private function blocksDownload(string $appId): bool {
		// As the app reads it: (bool) of the key in its config.php array.
		/** @var mixed $values config.php can hold anything here */
		$values = $this->config->getSystemValue($appId, []);
		return is_array($values) && array_key_exists('disable_download', $values) && (bool)$values['disable_download'];
	}

	/**
	 * @param 'flag'|'list'|'json'|'true' $kind
	 */
	private function inUse(string $namespace, string $key, string $kind): bool {
		// getAllValues reads lazy keys too and doesn't throw on a value stored as another type.
		$value = $this->appConfig->getAllValues($namespace)[$key] ?? null;
		if ($value === null) {
			return false;
		}
		if (!is_string($value)) {
			// Not the type the app writes: unreadable here, so treated as in use.
			return true;
		}
		// Each as the enforcing app reads it, so nothing it enforces is missed:
		return match ($kind) {
			// richdocuments' SecureViewService: anything but exactly 'no' is on.
			'flag' => $value !== 'no',
			// richdocuments and officeonline: anything but exactly '' restricts.
			'list' => $value !== '',
			// eurooffice's and onlyoffice's getAdvanced(): only exactly 'true' is on.
			'true' => $value === 'true',
			// eurooffice's and onlyoffice's getLimitGroups: a non-empty JSON array restricts.
			'json' => json_validate($value) && is_array(json_decode($value, true)) && json_decode($value, true) !== [],
		};
	}
}
