<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Service;

/**
 * When discovery was last fetched from one editor server, and how the latest failed fetch
 * failed: its problem and, for one without a usable answer, the HTTP status or cURL error
 * ("HTTP status 502", "cURL error 28") when there was one. Times are Unix timestamps; null for
 * never.
 *
 * @psalm-api Read by the setup checks.
 */
final class DiscoveryFetchState {
	public function __construct(
		public readonly ?int $succeededAt,
		public readonly ?int $failedAt,
		public readonly ?DiscoveryFetchProblem $problem,
		public readonly string $detail,
	) {
	}

	/** Whether the latest fetch failed. */
	public function isFailing(): bool {
		return $this->failedAt !== null && ($this->succeededAt === null || $this->failedAt >= $this->succeededAt);
	}
}
