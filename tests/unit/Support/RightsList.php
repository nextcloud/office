<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Tests\Unit\Support;

use OCA\Office\Wopi\Rights;
use OCA\Office\Wopi\WopiRight;

final class RightsList {
	/** @return list<WopiRight> the rights in the set, in declaration order */
	public static function of(Rights $rights): array {
		return array_values(array_filter(WopiRight::cases(), $rights->has(...)));
	}
}
