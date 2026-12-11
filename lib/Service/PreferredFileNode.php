<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Service;

use OCP\Files\File;
use OCP\Files\Node;

/**
 * Which of a user's paths to a file to work through. The same file can reach a user along
 * several paths with different rights; opening the file and every later WOPI request pick
 * the same one.
 */
final class PreferredFileNode {
	/**
	 * The first path the user can write to, else the first they can read, else null. Paths
	 * the user can't read are never chosen.
	 *
	 * @param Node[] $nodes
	 */
	public static function among(array $nodes): ?File {
		$readable = array_values(array_filter(
			$nodes,
			static fn (Node $node): bool => $node instanceof File && $node->isReadable(),
		));
		foreach ($readable as $node) {
			if ($node->isUpdateable()) {
				return $node;
			}
		}

		return $readable[0] ?? null;
	}
}
