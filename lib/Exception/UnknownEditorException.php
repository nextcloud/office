<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Exception;

/**
 * A WOPI request while nothing stored is about the configured editor server.
 */
final class UnknownEditorException extends \Exception {
	public function __construct() {
		parent::__construct('Nothing is stored about the editor server address');
	}
}
