<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Wopi;

/**
 * The X-WOPI-Override operations on POST wopi/files/{fileId}, and the right each needs. The gate
 * checks the right from here and WopiController::executeOperation() dispatches on the same cases,
 * so the two can't list different operations.
 */
enum WopiOverride: string {
	case Lock = 'LOCK';
	case Unlock = 'UNLOCK';
	case RefreshLock = 'REFRESH_LOCK';
	case GetLock = 'GET_LOCK';
	case RenameFile = 'RENAME_FILE';
	case PutRelative = 'PUT_RELATIVE';

	public function requiredRight(): WopiRight {
		return match ($this) {
			// Locks are per file, not per session: releasing one ends another session's hold on the file.
			// A session whose write was revoked can't let go either; its lock expires. Editing being
			// off isn't a revoke: see allowedWhileEditingIsOff().
			self::Lock, self::RefreshLock, self::Unlock => WopiRight::Write,
			// The validator and Collabora send it from read-only sessions too.
			self::GetLock => WopiRight::Read,
			self::RenameFile => WopiRight::Rename,
			// A new file from the document, not a write to it.
			self::PutRelative => WopiRight::WriteRelative,
		};
	}

	/**
	 * Whether a session that has the right only had editing been on may still do it. UNLOCK changes
	 * no file, and a lock its session can't let go of refuses the next session's LOCK with a 409
	 * until it expires.
	 */
	public function allowedWhileEditingIsOff(): bool {
		return $this === self::Unlock;
	}
}
