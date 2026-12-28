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
	/** @param list<string> $prefixes of the headers it sends, each of them under every one */
	private function __construct(
		public readonly string $name,
		private readonly array $prefixes,
	) {
	}

	public static function euroOffice(): self {
		return new self('euro-office', ['X-LOOL-WOPI-']);
	}

	public static function collabora(): self {
		return new self('collabora', ['X-COOL-WOPI-']);
	}

	/** Collabora with storage.wopi.is_legacy_server switched on, which it isn't by default (read, 26.04.6). */
	public static function legacyCollabora(): self {
		return new self('collabora', ['X-COOL-WOPI-', 'X-LOOL-WOPI-']);
	}

	/**
	 * The time of the file as the editor knows it.
	 *
	 * @return array<string, string>
	 */
	public function timestamp(string $time): array {
		return $this->headers(['Timestamp' => $time]);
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
		return $this->headers(array_map(static fn (bool $flag): string => $flag ? 'true' : 'false', $this->isCollabora() ? $flags : array_filter($flags)));
	}

	/**
	 * @param array<string, string> $values
	 * @return array<string, string>
	 */
	private function headers(array $values): array {
		$headers = [];
		foreach ($this->prefixes as $prefix) {
			foreach ($values as $name => $value) {
				$headers[$prefix . $name] = $value;
			}
		}
		return $headers;
	}

	public function isCollabora(): bool {
		return $this->name === 'collabora';
	}
}
