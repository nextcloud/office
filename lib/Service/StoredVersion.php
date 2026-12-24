<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Service;

/** An entry in a file's version list. */
final readonly class StoredVersion {
	/**
	 * @param int $time when its content was saved; the entry of the current content has the file's own time
	 * @param string $name what someone called it, or ''
	 * @param string $author user ID, or '' when the list names nobody
	 */
	public function __construct(
		public int $time,
		public string $name = '',
		public string $author = '',
	) {
	}
}
