<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Service;

use OCA\Office\Db\Wopi;

/**
 * A new WOPI session and its access token. The token goes to the editor: it is never stored, and it is
 * kept out of exception traces and out of what Nextcloud's log serialiser reads from an object argument.
 * Editors that send it in the request URL still put it in every log line of that request; sending it in
 * a header avoids that.
 */
final readonly class IssuedToken {
	public function __construct(
		public Wopi $session,
		#[\SensitiveParameter]
		private string $token,
	) {
	}

	public function token(): string {
		return $this->token;
	}
}
