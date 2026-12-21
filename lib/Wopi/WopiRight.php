<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Wopi;

/**
 * Something a WOPI request may do with its file. Which ones a request has is worked out
 * for that request from the user's or the share's current permissions.
 */
enum WopiRight {
	case Read;
	case Write;
	case Rename;
	case Download;
	case Print;
	case Copy;
	case Export;
	/** Create a new file from the session's document (PutRelativeFile: Save As, export, convert). */
	case WriteRelative;
}
