<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Service;

use OCA\Office\AppInfo\Application;
use OCP\IAppConfig;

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
	 * @var array<string, list<array{string, string, 'flag'|'list'|'json', string}>>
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
		],
		'onlyoffice' => [
			['files', 'watermark_enabled', 'flag', PreflightReport::SECURE_VIEW],
			['onlyoffice', 'groups', 'json', PreflightReport::GROUP_LIMITS],
		],
		'officeonline' => [
			['officeonline', 'use_groups', 'list', PreflightReport::GROUP_LIMITS],
			['officeonline', 'edit_groups', 'list', PreflightReport::GROUP_LIMITS],
		],
	];

	public function __construct(
		private EditingAvailability $availability,
		private IAppConfig $appConfig,
	) {
	}

	public function run(): PreflightReport {
		$apps = $this->availability->enabledLegacyApps();

		$controls = [];
		foreach ($apps as $appId) {
			foreach (self::CONTROLS[$appId] as [$namespace, $key, $kind, $control]) {
				if ($this->inUse($namespace, $key, $kind)) {
					$controls[] = ['app' => $appId, 'control' => $control, 'setting' => "$namespace/$key"];
				}
			}
		}

		return new PreflightReport(
			connectionConfigured: $this->availability->isConnectionConfigured(),
			activated: $this->availability->isActivated(),
			legacyApps: $apps,
			blockingControls: $controls,
			switchInProgress: $this->appConfig->getValueString(Application::APP_ID, EditingSwitch::PENDING, '', lazy: true) !== '',
		);
	}

	/**
	 * @param 'flag'|'list'|'json' $kind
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
			// eurooffice's and onlyoffice's getLimitGroups: a non-empty JSON array restricts.
			'json' => json_validate($value) && is_array(json_decode($value, true)) && json_decode($value, true) !== [],
		};
	}
}
