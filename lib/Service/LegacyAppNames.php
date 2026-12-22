<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Service;

use OCP\App\IAppManager;

/**
 * How admin-facing text names a legacy app: its own name and id, unless that name is missing or
 * is this product's own, "Nextcloud Office" (eurooffice-nextcloud's, and older richdocuments'),
 * where the id and what the app is stand in.
 */
final class LegacyAppNames {
	private const string OWN_NAME = 'Nextcloud Office';
	private const array WHAT_IT_IS = [
		'richdocuments' => 'Collabora Online connector',
		'eurooffice' => 'Euro-Office connector',
		'onlyoffice' => 'ONLYOFFICE connector',
		'officeonline' => 'Office Online connector',
	];

	public function __construct(
		private IAppManager $appManager,
	) {
	}

	public function label(string $appId): string {
		$name = $this->appManager->getAppInfo($appId)['name'] ?? null;
		if (is_string($name) && $name !== '' && $name !== self::OWN_NAME) {
			return "$name ($appId)";
		}
		return $appId . ' (' . (self::WHAT_IT_IS[$appId] ?? 'office app') . ')';
	}

	/** @param list<string> $appIds */
	public function list(array $appIds): string {
		return implode(', ', array_map($this->label(...), $appIds));
	}
}
