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
use OCP\IConfig;

/**
 * Whether editing in Nextcloud Office is on: an editor connection is configured, the switch has
 * been made (EditingSwitch, `occ office:switch --confirm`), and none of the apps that open office
 * files themselves is enabled for anyone. Enabling one of them again turns editing off until it's
 * disabled: that is the rollback, and `occ office:switch --confirm` leaves it alone unless it is
 * given --reapply.
 *
 * Every way into editing asks this class, and WopiSessionAccess takes the write rights away from
 * sessions while it says no; the overview, discovery, cleanup and the admin settings don't ask.
 * The answer comes from app enablement and app config as the server caches them for the request,
 * so a legacy app enabled while a request runs is seen from the next request on, or within a few
 * seconds on other web servers, whose copy of app config lags by up to about 3 s.
 */
final class EditingAvailability {
	/** Apps that open office files themselves, in the order the switch disables them. */
	public const LEGACY_APPS = ['richdocuments', 'eurooffice', 'onlyoffice', 'officeonline'];
	/** App config, 'yes' once the switch has been made. Never set by saving the connection. */
	public const ACTIVATED = 'editing_activated';
	/**
	 * config.php, for development only: true lets editing run while a legacy app is enabled. Kept
	 * out of app config so it can't be switched on from the web or the provisioning API.
	 */
	public const ALLOW_ALONGSIDE_LEGACY_APPS = 'office.dev_allow_alongside_legacy_apps';

	public function __construct(
		private IAppManager $appManager,
		private IAppConfig $appConfig,
		private IConfig $config,
	) {
	}

	public function isActive(): bool {
		return $this->isConnectionConfigured()
			&& $this->isActivated()
			&& ($this->allowsAlongsideLegacyApps() || $this->enabledLegacyApps() === []);
	}

	public function isConnectionConfigured(): bool {
		// Read as DiscoveryService reads it, until the editor connection gets its own class.
		return rtrim($this->appConfig->getValueString(Application::APP_ID, 'wopi_url', ''), '/') !== '';
	}

	/**
	 * The legacy apps enabled for anyone, group-restricted included, whatever the dev setting says.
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

	public function allowsAlongsideLegacyApps(): bool {
		return $this->config->getSystemValueBool(self::ALLOW_ALONGSIDE_LEGACY_APPS, false);
	}
}
