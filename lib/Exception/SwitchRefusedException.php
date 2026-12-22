<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Exception;

/**
 * The switch to Nextcloud Office was refused, or failed and was undone as far as it could be.
 * ACTIVATE_FAILED comes before anything was disabled; DISABLE_FAILED after.
 */
final class SwitchRefusedException extends \Exception {
	public const NO_CONNECTION = 'no_connection';
	public const CONTROLS_IN_USE = 'controls_in_use';
	public const EDITOR_UNREACHABLE = 'editor_unreachable';
	public const DISABLE_FAILED = 'disable_failed';
	public const ACTIVATE_FAILED = 'activate_failed';

	/**
	 * @param self::* $reason
	 * @param array{app?: string, restored?: list<string>, not_restored?: list<string>, blocking_controls?: list<array{app: string, control: string, setting: string}>} $details
	 */
	public function __construct(
		public readonly string $reason,
		public readonly array $details = [],
		?\Throwable $previous = null,
	) {
		parent::__construct($reason, 0, $previous);
	}
}
