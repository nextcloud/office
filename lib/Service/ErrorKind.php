<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Service;

/**
 * What to log of an error that office expects or gets past, such as a locked file, instead of the exception
 * itself. An exception puts the paths of users' files in the log: in its message, and in the arguments of
 * its trace, which core logs too. An error that fails the request unexpectedly is logged whole, because its
 * cause can't be found without the trace.
 */
final class ErrorKind {
	/** The class of the error and those of what caused it, each with the place in the code that threw it. */
	public static function of(\Throwable $error): string {
		$kinds = [];
		for ($next = $error; $next !== null; $next = $next->getPrevious()) {
			$kinds[] = $next::class . ' (' . basename($next->getFile()) . ':' . $next->getLine() . ')';
		}
		return implode(', caused by ', $kinds);
	}
}
