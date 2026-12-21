<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Service;

/**
 * Waiting between retries, as a service so tests can count the waits instead of sleeping.
 */
class Sleeper {
	public function sleep(int $microseconds): void {
		usleep($microseconds);
	}
}
