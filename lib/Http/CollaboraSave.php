<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Http;

use OCP\IRequest;

/**
 * Whether a PutFile is from Collabora. It always sends its own X-COOL-WOPI-* headers, and the same under
 * Euro-Office's names, X-LOOL-WOPI-*, only with storage.wopi.is_legacy_server, off by default (read, 26.04.6).
 */
final class CollaboraSave {
	public static function is(IRequest $request): bool {
		foreach (['Timestamp', 'IsModifiedByUser', 'IsAutosave', 'IsExitSave'] as $name) {
			if ($request->getHeader('X-COOL-WOPI-' . $name) !== '') {
				return true;
			}
		}
		return false;
	}
}
