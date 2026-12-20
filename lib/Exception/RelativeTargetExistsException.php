<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Exception;

/** PutRelativeFile named an exact target that already exists, and nothing may be overwritten. */
final class RelativeTargetExistsException extends \Exception {
}
