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
 * Saves through the editor are allowed with per-user encryption keys, but they come without a login
 * session. One by the owner or by someone the file is shared with can then make all of the file's
 * earlier versions unreadable: warn the admin.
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
		return SetupResult::warning($this->l10n->t('Encryption uses per-user keys. When the owner of a document, or someone it is shared with, saves it through Nextcloud Office, all its earlier versions can become unreadable. The document itself is not affected.'));
	}
}
