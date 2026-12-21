<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Exception;

/** The free name PutRelativeFile chose for a copy is not an allowed file name, e.g. too long once " (2)" is added. */
final class RelativeTargetNotAllowedException extends \Exception {
}
