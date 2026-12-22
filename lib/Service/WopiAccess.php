<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Service;

use OCA\Office\Wopi\Rights;
use OCP\Files\File;
use OCP\IUser;

/**
 * What a WOPI token reaches right now: the file, the live rights on it and the editor's
 * account (null for an anonymous link visitor).
 */
final readonly class WopiAccess {
	/**
	 * @param ?Rights $withEditingOn while editing is off, the rights had it been on
	 *                               (WopiSessionAccess); null while it's on
	 */
	public function __construct(
		public File $file,
		public Rights $rights,
		public ?IUser $editor,
		public ?Rights $withEditingOn = null,
	) {
	}
}
