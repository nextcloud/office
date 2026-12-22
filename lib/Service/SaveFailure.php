<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Service;

/**
 * A save from the editor that office refused: which WOPI operation, the HTTP status it was
 * answered with, and when. Nothing about the file or the user, so it can be shown on the
 * admin overview.
 */
final class SaveFailure {
	public const string PUT_FILE = 'PutFile';
	public const string PUT_RELATIVE_FILE = 'PutRelativeFile';

	/**
	 * @param self::PUT_FILE|self::PUT_RELATIVE_FILE $operation
	 */
	public function __construct(
		public readonly string $operation,
		public readonly int $status,
		public readonly int $at,
	) {
	}

	/**
	 * @return array{operation: string, status: int, at: int}
	 */
	public function toArray(): array {
		return ['operation' => $this->operation, 'status' => $this->status, 'at' => $this->at];
	}

	public static function fromArray(array $stored): ?self {
		$operation = $stored['operation'] ?? null;
		$status = $stored['status'] ?? null;
		$at = $stored['at'] ?? null;
		if (!in_array($operation, [self::PUT_FILE, self::PUT_RELATIVE_FILE], true) || !is_int($status) || !is_int($at)) {
			return null;
		}
		return new self($operation, $status, $at);
	}
}
