<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Tests\Integration;

/**
 * The WOPI dialect a fake editor speaks. Holds only what office's code tells apart: the header an
 * editor echoes CheckFileInfo's LastModifiedTime in when it saves. Both editors lock before saving
 * (office advertises SupportsLocks and refuses to save a non-empty file without a lock).
 */
final class EditorProfile {
	private function __construct(
		public readonly string $name,
		public readonly string $timestampHeader,
	) {
	}

	public static function euroOffice(): self {
		return new self('euro-office', 'X-LOOL-WOPI-Timestamp');
	}

	public static function collabora(): self {
		return new self('collabora', 'X-COOL-WOPI-Timestamp');
	}

	public function isCollabora(): bool {
		return $this->name === 'collabora';
	}
}
