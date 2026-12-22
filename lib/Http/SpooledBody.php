<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Http;

/**
 * A WOPI request body that arrived whole, copied to a temporary file and rewound for reading.
 */
final class SpooledBody {
	/**
	 * @param resource $stream
	 */
	public function __construct(
		public readonly mixed $stream,
		public readonly int $size,
		private readonly string $path,
	) {
	}

	/** Close the copy, if whoever read it hasn't, and delete it. */
	public function discard(): void {
		// putContent() may close the stream internally; guard to avoid a warning.
		$stream = $this->stream;
		/** @psalm-suppress RedundantConditionGivenDocblockType psalm can't see putContent() closing it */
		if (is_resource($stream)) {
			fclose($stream);
		}
		@unlink($this->path);
	}
}
