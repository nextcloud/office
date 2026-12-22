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
 * How far a switch to Nextcloud Office got, kept in one app config key so that a run killed
 * part-way can be finished: first what it is changing, and once every legacy app is disabled only
 * the apps whose Files locks are left to release. The second replaces the first in one write: an
 * app enabled again after that write is the admin's rollback. A run killed just before it is taken
 * as made while every app it names is disabled, and as unfinished once one is enabled. The list
 * stays while an app on it has a lock that couldn't be released.
 */
final class SwitchRecord {
	private const KEY = 'switch_pending';

	public function __construct(
		private IAppConfig $appConfig,
	) {
	}

	/**
	 * @param bool $activated whether the switch had been made before
	 * @param array<string, string> $apps each app's stored 'enabled' value before the switch
	 * @param list<string> $left apps an earlier switch disabled, with Files locks left to release
	 */
	public function changing(bool $activated, array $apps, array $left): void {
		$this->write(['activated' => $activated, 'apps' => $apps] + ($left === [] ? [] : ['release' => $left]));
	}

	/** @param list<string> $apps the apps whose Files locks are left to release */
	public function releasing(array $apps): void {
		$this->write(['release' => $apps]);
	}

	public function forget(): void {
		$this->appConfig->deleteKey(Application::APP_ID, self::KEY);
	}

	/**
	 * What a switch that hasn't disabled every app yet is changing, or null.
	 *
	 * @return array{activated: bool, apps: array<string, string>}|null
	 */
	public function change(): ?array {
		$record = $this->read();
		$activated = $record['activated'] ?? null;
		$stored = $record['apps'] ?? null;
		if (!is_bool($activated) || !is_array($stored)) {
			return null;
		}
		$apps = [];
		foreach (EditingAvailability::LEGACY_APPS as $appId) {
			if (isset($stored[$appId]) && is_string($stored[$appId])) {
				$apps[$appId] = $stored[$appId];
			}
		}
		return ['activated' => $activated, 'apps' => $apps];
	}

	/**
	 * The disabled apps with Files locks left to release, or null if none are recorded. During a
	 * change, only those of an earlier switch.
	 *
	 * @return list<string>|null
	 */
	public function release(): ?array {
		/** @var mixed $apps */
		$apps = $this->read()['release'] ?? null;
		return is_array($apps) ? array_values(array_intersect(EditingAvailability::LEGACY_APPS, $apps)) : null;
	}

	/** @return array<array-key, mixed> empty without a record, or with one that can't be read */
	private function read(): array {
		/** @var mixed $record */
		$record = json_decode($this->appConfig->getValueString(Application::APP_ID, self::KEY, '', lazy: true), true);
		return is_array($record) ? $record : [];
	}

	/** @param array<string, mixed> $record */
	private function write(array $record): void {
		$this->appConfig->setValueString(Application::APP_ID, self::KEY, json_encode($record, JSON_THROW_ON_ERROR), lazy: true);
	}
}
