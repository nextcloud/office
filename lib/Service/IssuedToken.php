<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Service;

use OCA\Office\Db\Wopi;

/**
 * A new WOPI session and its access token. The token goes to the editor and nowhere else:
 * not into logs, not back into storage.
 */
final readonly class IssuedToken {
	public function __construct(
		public Wopi $session,
		#[\SensitiveParameter]
		public string $token,
	) {
	}
}
