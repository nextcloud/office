<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Service;

use OCP\Encryption\IManager as IEncryptionManager;
use OCP\IAppConfig;

final class EncryptionMode {
	public function __construct(
		private IEncryptionManager $encryptionManager,
		private IAppConfig $appConfig,
	) {
	}

	/** Server-side encryption with a key per user rather than the master key. */
	public function usesPerUserKeys(): bool {
		// The encryption app's own setting and default, read the way that app reads it.
		return $this->encryptionManager->isEnabled()
			&& !$this->appConfig->getValueBool('encryption', 'useMasterKey', true);
	}
}
