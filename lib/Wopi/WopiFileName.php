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
	/** The longest name Nextcloud's file cache takes. */
	public const int MAX_BYTES = 250;

	/** Endings Nextcloud always forbids, or does by default. They say nothing about the type of a document. */
	private const string PARTIAL_UPLOAD_ENDINGS = '/(\.(file)?part|[. ])+$/i';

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

	/**
	 * The name X-WOPI-SuggestedTarget asks for, as UTF-8: a target that begins with a period ('.pdf',
	 * '.tar.gz') is an extension and goes after $sourceName's base name. '.' and '..' are names, for the
	 * validator to refuse. Null when the header isn't valid UTF-7.
	 */
	public static function suggested(string $header, string $sourceName): ?string {
		$target = self::decode($header);
		if ($target === null) {
			return null;
		}
		// Nextcloud's own repair leaves control characters in. They go before anything is read from the
		// name: "\x01.pdf" is an extension and "\x01.." a path.
		$target = (string)preg_replace('/[\x00-\x1F]/', '', $target);
		return str_starts_with($target, '.') && !in_array($target, ['.', '..'], true)
			? pathinfo($sourceName, PATHINFO_FILENAME) . $target
			: $target;
	}

	/**
	 * $name, changed as little as needed for Nextcloud to allow it: a suggested name must not be refused.
	 * Null when there is nothing to repair: the name is empty or a path. Also null when Nextcloud still
	 * refuses the repaired name, or when the repair would cost the document its type: the admin forbids it.
	 */
	public static function repaired(IFilenameValidator $validator, string $name): ?string {
		$trimmed = trim($name);
		if ($trimmed === '' || $trimmed === '.' || $trimmed === '..' || strpbrk($name, '/\\') !== false) {
			return null;
		}
		$type = self::type($name);
		// One pass can leave a forbidden name behind: "a.filepart.part" loses one ending at a time.
		for ($pass = 0; !self::isAllowed($validator, $name); $pass++) {
			if ($pass > self::MAX_BYTES) {
				return null;
			}
			try {
				$name = self::shortened($validator->sanitizeFilename($name), self::MAX_BYTES);
			} catch (\InvalidArgumentException) {
				// The admin forbids every character that could replace a forbidden one.
				return null;
			}
		}
		return self::type($name) === $type ? $name : null;
	}

	/** The extension that says what a document is, behind any ending a repair may take off. */
	private static function type(string $name): string {
		$name = (string)preg_replace(self::PARTIAL_UPLOAD_ENDINGS, '', $name);
		return (int)strrpos($name, '.') > 0 ? strtolower(pathinfo($name, PATHINFO_EXTENSION)) : '';
	}

	/** $name cut to $maxBytes between two characters, before its extension where that fits. */
	public static function shortened(string $name, int $maxBytes): string {
		if (strlen($name) <= $maxBytes) {
			return $name;
		}
		$dot = (int)strrpos($name, '.');
		$extension = $dot > 0 ? substr($name, $dot) : '';
		if (strlen($extension) >= $maxBytes) {
			return mb_strcut($name, 0, $maxBytes, 'UTF-8');
		}
		return mb_strcut(substr($name, 0, strlen($name) - strlen($extension)), 0, $maxBytes - strlen($extension), 'UTF-8') . $extension;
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
