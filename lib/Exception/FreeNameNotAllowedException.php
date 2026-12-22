<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Exception;

/** A name is taken, and the admin forbids what the next free one adds to it. */
final class FreeNameNotAllowedException extends \Exception {
}
