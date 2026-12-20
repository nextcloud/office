<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Wopi;

use OCA\Office\Db\Wopi;
use OCP\Files\File;
use OCP\IUser;

/**
 * What the gate established for one WOPI request: the token row, the file it reaches, the rights
 * this request has, the editor's account (null for an anonymous link visitor) and, on
 * POST wopi/files/{fileId}, the override it asked for.
 */
final readonly class WopiRequestContext {
	public function __construct(
		public Wopi $token,
		public File $file,
		public Rights $rights,
		public ?IUser $editor,
		public ?WopiOverride $override = null,
	) {
	}
}
