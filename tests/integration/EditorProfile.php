<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Tests\Integration;

/**
 * The WOPI dialect a fake editor speaks. Holds only what office's code tells apart: the header an
 * editor echoes CheckFileInfo's LastModifiedTime in when it saves, and those that say why it saves.
 * Both editors lock before saving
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

	/**
	 * What a save says besides the timestamp. For Euro-Office exactly what 9.3.10 sends (recorded): it leaves
	 * out what is false. Collabora sends that too (read).
	 *
	 * @return array<string, string>
	 */
	public function saveHeaders(SaveKind $kind): array {
		$flags = [
			'IsModifiedByUser' => $kind !== SaveKind::ClosingUnchanged,
			'IsAutosave' => $kind === SaveKind::Timed,
			'IsExitSave' => $kind === SaveKind::Closing || $kind === SaveKind::ClosingUnchanged,
		];
		$headers = [];
		foreach ($this->isCollabora() ? $flags : array_filter($flags) as $name => $value) {
			$headers[($this->isCollabora() ? 'X-COOL-WOPI-' : 'X-LOOL-WOPI-') . $name] = $value ? 'true' : 'false';
		}
		return $headers;
	}

	public function isCollabora(): bool {
		return $this->name === 'collabora';
	}
}
