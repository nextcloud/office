<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Tests\Integration;

/** Why an editor saves, as far as its headers show. */
enum SaveKind {
	/** By itself, while people are editing. */
	case Timed;
	/** Someone pressed Save. */
	case SaveButton;
	/** The last person has left, and something was typed since the save before. */
	case Closing;
	/** The last person has left, and nothing was. */
	case ClosingUnchanged;
}
