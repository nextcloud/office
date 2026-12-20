<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Tests\Unit\Support;

/**
 * A file that opens but takes no bytes, like one on a full disk.
 */
final class FullDisk {
	private const string SCHEME = 'office-test-full-disk';

	/** @var resource|null set by PHP for every stream wrapper */
	public $context;

	/** A path on the full disk; opening it registers the wrapper if needed. */
	public static function path(): string {
		if (!in_array(self::SCHEME, stream_get_wrappers(), true)) {
			stream_wrapper_register(self::SCHEME, self::class);
		}
		return self::SCHEME . '://spool';
	}

	public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool {
		return true;
	}

	public function stream_write(string $data): int {
		return 0;
	}

	public function stream_read(int $count): string {
		return '';
	}

	public function stream_eof(): bool {
		return true;
	}

	public function stream_seek(int $offset, int $whence): bool {
		return true;
	}

	public function stream_tell(): int {
		return 0;
	}

	/** @return array<int|string, int> */
	public function stream_stat(): array {
		return [];
	}

	public function unlink(string $path): bool {
		return true;
	}
}
