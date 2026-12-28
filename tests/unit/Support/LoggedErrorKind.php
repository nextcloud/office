<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Tests\Unit\Support;

use PHPUnit\Framework\Constraint\Callback;

/** The context of a log line with an error's kind (ErrorKind) in place of the exception, and nothing unexpected beside it. */
final class LoggedErrorKind {
	/**
	 * @param array<string, mixed> $besides the rest of the context
	 * @param class-string<\Throwable> ...$classes the error and its causes
	 * @return Callback<array<string, mixed>>
	 */
	public static function with(array $besides, string ...$classes): Callback {
		$kinds = array_map(static fn (string $class): string => preg_quote($class, '/') . ' \(\w+\.php:\d+\)', $classes);
		return new Callback(static function (array $context) use ($besides, $kinds): bool {
			$error = $context['error'] ?? null;
			unset($context['error']);
			return $context === $besides && is_string($error) && preg_match('/^' . implode(', caused by ', $kinds) . '$/', $error) === 1;
		});
	}
}
