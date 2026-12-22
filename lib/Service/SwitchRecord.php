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
 * app enabled again after that write is the admin's rollback. A run killed before it looks
 * unfinished, even if its last app was already disabled.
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
	 */
	public function changing(bool $activated, array $apps): void {
		$this->write(['activated' => $activated, 'apps' => $apps]);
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
	 * The apps whose Files locks a switch that disabled every app was still releasing, or null.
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
