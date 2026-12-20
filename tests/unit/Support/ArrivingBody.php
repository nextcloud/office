<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Tests\Unit\Support;

/**
 * A request body that runs a callback once its last byte has been read, to stand in for
 * something that happens while a save is uploaded.
 */
final class ArrivingBody {
	private const SCHEME = 'office-test-arriving-body';

	/** @var array<string, array{string, \Closure(): void}> */
	private static array $pending = [];
	private static int $next = 0;

	/** @var resource|null set by PHP */
	public $context;
	private string $bytes = '';
	private int $position = 0;
	/** @var ?\Closure(): void */
	private ?\Closure $afterLastByte = null;

	/**
	 * @param \Closure(): void $afterLastByte
	 * @return resource
	 */
	public static function open(string $bytes, \Closure $afterLastByte) {
		if (!in_array(self::SCHEME, stream_get_wrappers(), true)) {
			stream_wrapper_register(self::SCHEME, self::class);
		}
		$id = (string)self::$next++;
		self::$pending[$id] = [$bytes, $afterLastByte];
		$stream = fopen(self::SCHEME . '://' . $id, 'rb');
		if ($stream === false) {
			throw new \RuntimeException('Could not open the test body');
		}
		return $stream;
	}

	public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool {
		$id = substr($path, strlen(self::SCHEME) + 3);
		if (!isset(self::$pending[$id])) {
			return false;
		}
		[$this->bytes, $this->afterLastByte] = self::$pending[$id];
		unset(self::$pending[$id]);
		return true;
	}

	public function stream_read(int $count): string {
		$chunk = substr($this->bytes, $this->position, $count);
		$this->position += strlen($chunk);
		if ($this->position >= strlen($this->bytes) && $this->afterLastByte !== null) {
			$afterLastByte = $this->afterLastByte;
			$this->afterLastByte = null;
			$afterLastByte();
		}
		return $chunk;
	}

	public function stream_eof(): bool {
		return $this->position >= strlen($this->bytes);
	}

	/** @return array<never> */
	public function stream_stat(): array {
		return [];
	}
}
