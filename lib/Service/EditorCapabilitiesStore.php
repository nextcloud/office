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
 * The editor server's capabilities, kept in app config so every node reads the same copy and
 * nothing is fetched while a page renders. Stored with the editor URL they came from: after
 * `wopi_url` changes, the previous editor's capabilities read as unknown. Lazy, since only
 * the code that needs a capability loads them.
 */
final class EditorCapabilitiesStore {
	private const string CONFIG = 'capabilities';

	/** @psalm-suppress PossiblyUnusedMethod Constructed by the DI container */
	public function __construct(
		private IAppConfig $appConfig,
	) {
	}

	public function put(string $editorUrl, EditorCapabilities $capabilities): void {
		$this->appConfig->setValueArray(Application::APP_ID, self::CONFIG, [
			'url' => $editorUrl,
			'capabilities' => $capabilities->toArray(),
		], lazy: true);
	}

	/**
	 * The capabilities of the configured editor server, or null while none are stored for it.
	 * Never fetches.
	 *
	 * @psalm-api Read by the template creators (#224 3.1) and the admin status (#235 7.1).
	 */
	public function get(): ?EditorCapabilities {
		$stored = $this->appConfig->getValueArray(Application::APP_ID, self::CONFIG, lazy: true);
		$capabilities = $stored['capabilities'] ?? null;
		if (($stored['url'] ?? null) !== $this->editorUrl() || !is_array($capabilities)) {
			return null;
		}
		return EditorCapabilities::fromArray($capabilities);
	}

	public function clear(): void {
		$this->appConfig->deleteKey(Application::APP_ID, self::CONFIG);
	}

	private function editorUrl(): string {
		return rtrim($this->appConfig->getValueString(Application::APP_ID, 'wopi_url', ''), '/');
	}
}
