<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Wopi;

use OCP\Files\IFilenameValidator;
use OCP\Files\InvalidPathException;

/**
 * File names that arrive in WOPI headers: UTF-7 on the wire, checked by Nextcloud's rules before use.
 */
final class WopiFileName {
	/**
	 * The header's name as UTF-8, or null when it isn't valid UTF-7: decoding that would turn
	 * it into '?' characters instead of failing.
	 */
	public static function decode(string $header): ?string {
		if (!mb_check_encoding($header, 'UTF-7')) {
			return null;
		}
		return (string)mb_convert_encoding($header, 'UTF-8', 'UTF-7');
	}

	/** Whether $name may name a file in Nextcloud. */
	public static function isAllowed(IFilenameValidator $validator, string $name): bool {
		try {
			$validator->validateFilename($name);
			return true;
		} catch (InvalidPathException) {
			return false;
		}
	}
}
