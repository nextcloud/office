<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Middleware\Attribute;

use OCA\Office\Wopi\WopiRight;

/**
 * A WOPI endpoint and the right a request to it needs. $reports lists the further rights the
 * endpoint tells the editor about, so they are worked out for it too. WopiGateMiddleware refuses
 * a WopiController method that carries neither this nor WopiOverrideEndpoint.
 */
#[\Attribute(\Attribute::TARGET_METHOD)]
final readonly class WopiEndpoint {
	/**
	 * @param list<WopiRight> $reports
	 */
	public function __construct(
		public WopiRight $requires,
		public array $reports = [],
	) {
	}
}
