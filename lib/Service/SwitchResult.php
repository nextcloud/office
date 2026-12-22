<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Service;

/**
 * What a finished switch did.
 */
final class SwitchResult {
	/**
	 * @param list<string> $disabled the legacy apps it disabled, including any an interrupted
	 *                               earlier run had disabled
	 * @param array<string, int> $released Files locks released, by app
	 * @param array<string, list<int>|null> $notReleased files whose lock an app still holds, by
	 *                                                   app; null if they couldn't be read
	 */
	public function __construct(
		public readonly array $disabled,
		public readonly array $released = [],
		public readonly array $notReleased = [],
	) {
	}
}
