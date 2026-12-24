<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Http;

use OCP\IRequest;

/**
 * Whether a PutFile is the one an editor sends once the last person has left, without waiting for the
 * answer to an earlier one. Only Euro-Office does that. Collabora marks such a save too, as
 * X-COOL-WOPI-IsExitSave, but uploads one save of a document at a time (both read), so it needs no
 * special treatment.
 */
final class ClosingSave {
	public static function is(IRequest $request): bool {
		return $request->getHeader('X-LOOL-WOPI-IsExitSave') === 'true';
	}

	/**
	 * Whether Euro-Office says that this save isn't its closing one, as it does with every other one (read,
	 * and seen in each of its saves). Collabora sends its own header as well, for every save it makes under a
	 * lock (read), so its saves don't count.
	 */
	public static function isRuledOut(IRequest $request): bool {
		return $request->getHeader('X-LOOL-WOPI-IsExitSave') === 'false' && $request->getHeader('X-COOL-WOPI-IsExitSave') === '';
	}
}
