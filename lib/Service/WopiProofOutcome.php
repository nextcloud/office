<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Service;

/**
 * What the proof check found for one WOPI request.
 */
enum WopiProofOutcome {
	/** The editor publishes no proof keys, so there was nothing to check against. */
	case NoKeys;
	/** Signed with the editor's keys, and fresh. */
	case Verified;
	/** A live token without a valid proof: refused. */
	case Refused;
	/** No valid proof, and no live token either: left to the gate, which refuses it. */
	case Unverified;
}
