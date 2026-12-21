<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Command;

/**
 * An occ command's report as JSON, for scripts. Kept apart from the commands so it can be tested
 * without Symfony Console, which the unit tests don't load.
 */
final class JsonReport {
	/**
	 * Settings are saved before the report is written, and a saved value can hold bytes that
	 * aren't UTF-8: they are replaced, so the report still comes out.
	 *
	 * @param array<string, mixed> $report
	 */
	public static function encode(array $report, bool $pretty): string {
		return json_encode($report, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | ($pretty ? JSON_PRETTY_PRINT : 0));
	}
}
