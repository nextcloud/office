<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Http;

use OCP\IRequest;

/**
 * Whether a PutFile is the one Euro-Office sends once the last person has left, without waiting for the
 * answer to an earlier one. Collabora marks such a save too, but uploads one save of a document at a time
 * (both read), so it counts as any other, whichever headers mark it (CollaboraSave).
 */
final class ClosingSave {
	public static function is(IRequest $request): bool {
		return $request->getHeader('X-LOOL-WOPI-IsExitSave') === 'true' && !CollaboraSave::is($request);
	}

	/**
	 * Whether it also brings nothing new: Euro-Office 9.3.10 then leaves IsModifiedByUser out, and sends the
	 * document of the last save again (measured). Anything else than "false" there counts as something new.
	 */
	public static function isUnchanged(IRequest $request): bool {
		return self::is($request) && in_array($request->getHeader('X-LOOL-WOPI-IsModifiedByUser'), ['', 'false'], true);
	}
}
