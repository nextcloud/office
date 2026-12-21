<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\SetupCheck;

/**
 * A configured URL as the setup checks show it: never with a user name or password, which occ
 * can set although the admin settings refuse them.
 */
final class UrlForDisplay {
	public const string INVALID = '[invalid URL]';

	/**
	 * An http or https URL rebuilt from its parts without the user info. Any other value is not
	 * shown at all: where a mistyped value's user info ends can't be told.
	 */
	public static function of(string $url): string {
		$parts = parse_url($url);
		$scheme = is_array($parts) ? $parts['scheme'] ?? '' : '';
		$host = is_array($parts) ? $parts['host'] ?? '' : '';
		if (!in_array(strtolower($scheme), ['http', 'https'], true) || $host === '') {
			return self::INVALID;
		}
		return $scheme . '://' . $host
			. (isset($parts['port']) ? ':' . $parts['port'] : '')
			. ($parts['path'] ?? '')
			. (isset($parts['query']) ? '?' . $parts['query'] : '')
			. (isset($parts['fragment']) ? '#' . $parts['fragment'] : '');
	}
}
