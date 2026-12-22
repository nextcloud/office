<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Service;

/**
 * Why the last fetch of the editor server's discovery wasn't stored.
 */
enum DiscoveryFetchProblem: string {
	/** No answer, an error status, or a refused redirect. */
	case Unreachable = 'unreachable';
	/** An answer over the size limit. */
	case TooLarge = 'too-large';
	/** An answer that isn't a WOPI discovery document, such as a proxy's login page. */
	case NotDiscovery = 'not-discovery';
	/** A discovery document without the proof keys the stored one has; the stored one is kept. */
	case ProofKeysDropped = 'proof-keys-dropped';
}
