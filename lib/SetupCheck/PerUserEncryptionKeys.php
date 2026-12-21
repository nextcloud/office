<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\SetupCheck;

use OCA\Office\AppInfo\Application;
use OCA\Office\Service\EncryptionMode;
use OCP\IAppConfig;
use OCP\IL10N;
use OCP\SetupCheck\ISetupCheck;
use OCP\SetupCheck\SetupResult;

/**
 * Saves through the editor are allowed with per-user encryption keys, but for a write without a
 * login session the server can lose or corrupt the previous version in that mode: warn the admin.
 */
final class PerUserEncryptionKeys implements ISetupCheck {
	public function __construct(
		private IL10N $l10n,
		private EncryptionMode $encryptionMode,
		private IAppConfig $appConfig,
	) {
	}

	#[\Override]
	public function getCategory(): string {
		return 'office';
	}

	#[\Override]
	public function getName(): string {
		return $this->l10n->t('Encryption with per-user keys');
	}

	#[\Override]
	public function run(): SetupResult {
		// Without an editor server nothing is saved through it, and the admin overview stays quiet
		// about office until one is set up, as office's other checks do.
		if ($this->appConfig->getValueString(Application::APP_ID, 'wopi_url', '') === '' || !$this->encryptionMode->usesPerUserKeys()) {
			return SetupResult::success();
		}
		return SetupResult::warning($this->l10n->t('Encryption uses per-user keys. Documents saved through Nextcloud Office can lose or corrupt their previous version in this mode. This is a limitation of server-side encryption with per-user keys, not of Nextcloud Office.'));
	}
}
