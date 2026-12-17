<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Middleware\Attribute;

/**
 * The WOPI endpoint that dispatches on X-WOPI-Override: the right a request needs is the one
 * OCA\Office\Wopi\WopiOverride gives its override.
 */
#[\Attribute(\Attribute::TARGET_METHOD)]
final readonly class WopiOverrideEndpoint {
}
