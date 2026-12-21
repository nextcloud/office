<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\SetupCheck;

/** Settings and results as the occ commands print them in plain output. */
final class TextForDisplay {
	/** The text without control characters. */
	public static function of(string $text): string {
		// Byte by byte, so that text which isn't UTF-8 is still shown.
		return (string)preg_replace('/[\x00-\x1F\x7F]/', '', $text);
	}
}
