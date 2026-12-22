<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Wopi;

/**
 * A link the user's browser opens, built while answering the editor server, which may reach
 * Nextcloud by another address (callback_url).
 */
final class BrowserFacingUrl {
	/**
	 * @param string $serverHost the address the browser opened the editor from, with the web root, as the session keeps it
	 * @param string $webroot the web root of the request at hand
	 * @param string $path what IURLGenerator::linkToRoute() gave
	 * @return ?string null when $serverHost isn't an http(s) address
	 */
	public static function build(string $serverHost, string $webroot, string $path): ?string {
		if (preg_match('#^https?://#i', $serverHost) !== 1) {
			return null;
		}
		if ($webroot !== '' && str_starts_with($path, $webroot)) {
			$path = substr($path, strlen($webroot));
		}
		// Whether Nextcloud's links carry /index.php depends on the web server of the request at
		// hand, and the editor server's may rewrite to the front controller where the browser's
		// doesn't. A link through /index.php works on both.
		if (!str_starts_with($path, '/index.php/')) {
			$path = '/index.php' . $path;
		}
		return rtrim($serverHost, '/') . $path;
	}
}
