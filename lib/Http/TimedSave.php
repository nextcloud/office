<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Http;

use OCP\IRequest;

/**
 * Whether a PutFile is one that Euro-Office makes by itself while people are editing.
 *
 * Euro-Office 9.3.10 never sends "false" in an X-LOOL-WOPI-* header: it leaves the header out (measured).
 * A missing header can have other reasons too, so only a "true" counts as a sign. A save from the Save
 * button has none of its own. Collabora can send the same headers besides its own X-COOL-WOPI-* ones (read).
 */
final class TimedSave {
	public static function is(IRequest $request): bool {
		return $request->getHeader('X-LOOL-WOPI-IsAutosave') === 'true' && !ClosingSave::is($request) && !self::isFromCollabora($request);
	}

	private static function isFromCollabora(IRequest $request): bool {
		foreach (['Timestamp', 'IsModifiedByUser', 'IsAutosave', 'IsExitSave'] as $name) {
			if ($request->getHeader('X-COOL-WOPI-' . $name) !== '') {
				return true;
			}
		}
		return false;
	}
}
