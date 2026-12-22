<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Service;

/**
 * The proof check's outcome for this request, for what runs after it. Null until the check has
 * run: a request turned away before it (by the allowlist) has none.
 */
final class WopiRequestProof {
	private ?WopiProofOutcome $outcome = null;

	public function record(WopiProofOutcome $outcome): void {
		$this->outcome = $outcome;
	}

	public function outcome(): ?WopiProofOutcome {
		return $this->outcome;
	}
}
