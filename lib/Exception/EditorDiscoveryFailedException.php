<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Exception;

/**
 * The editor settings were saved, and reading the editor server's discovery or capabilities then
 * failed with an error rather than an unreachable editor. The previous exception says why.
 */
final class EditorDiscoveryFailedException extends \RuntimeException {
}
