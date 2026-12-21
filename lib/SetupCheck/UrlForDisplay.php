<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\SetupCheck;

/**
 * A configured URL as the setup checks show it: without a user name or password, which occ can
 * set although the admin settings refuse them.
 */
final class UrlForDisplay {
	public static function withoutCredentials(string $url): string {
		// The user info ends at the last @ before the first / \ ? or #, after any white space and a scheme
		// with its run of slashes: occ takes any string, and a mistyped one is quoted on the invalid-URL path.
		return (string)preg_replace('#^(\s*(?:[a-z][a-z0-9+.-]*:[/\\\\]+|[/\\\\]*))[^/\\\\?\#]*@#i', '$1', $url);
	}
}
