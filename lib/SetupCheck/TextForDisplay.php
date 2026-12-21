<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\SetupCheck;

/** Settings and results as the occ commands print them in plain output. */
final class TextForDisplay {
	/** The text with each run of control characters as one space. */
	public static function of(string $text): string {
		// Scrubbed first: the pattern needs UTF-8, and text that isn't is still shown.
		return (string)preg_replace('/\p{Cc}+/u', ' ', mb_scrub($text, 'UTF-8'));
	}
}
