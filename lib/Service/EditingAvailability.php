<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Service;

use OCA\Office\AppInfo\Application;
use OCP\App\IAppManager;
use OCP\IAppConfig;

/**
 * Whether editing in Nextcloud Office can be on: an editor connection is configured, the switch
 * has been made (EditingSwitch, `occ office:switch --confirm`), and none of the apps that open
 * office files themselves is enabled for anyone.
 */
final class EditingAvailability {
	/** Apps that open office files themselves, in the order the switch disables them. */
	public const LEGACY_APPS = ['richdocuments', 'eurooffice', 'onlyoffice', 'officeonline'];
	/** App config, 'yes' once the switch has been made. Never set by saving the connection. */
	public const ACTIVATED = 'editing_activated';

	public function __construct(
		private IAppManager $appManager,
		private IAppConfig $appConfig,
	) {
	}

	public function isConnectionConfigured(): bool {
		// Read as DiscoveryService reads it, until the editor connection gets its own class.
		return rtrim($this->appConfig->getValueString(Application::APP_ID, 'wopi_url', ''), '/') !== '';
	}

	/**
	 * The legacy apps enabled for anyone, group-restricted included.
	 *
	 * @return list<string>
	 */
	public function enabledLegacyApps(): array {
		return array_values(array_filter(
			self::LEGACY_APPS,
			fn (string $appId): bool => $this->appManager->isEnabledForAnyone($appId),
		));
	}

	public function isActivated(): bool {
		return $this->appConfig->getValueString(Application::APP_ID, self::ACTIVATED, 'no') === 'yes';
	}
}
