<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Tests\Unit\Support;

use OCP\IRequest;

/** IRequest with the magic read behind its $urlParams, so a test double can answer it. */
interface RoutedRequest extends IRequest {
	public function __get(string $name): mixed;
}
