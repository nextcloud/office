<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Service;

/**
 * The configured editor server, once something stored is about its address.
 */
final class KnownEditor {
	public function __construct(
		/** null when it publishes none, so its requests aren't signed */
		public readonly ?WopiProofKeys $proofKeys,
	) {
	}
}
