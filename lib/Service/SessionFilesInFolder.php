<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Service;

use OCA\Office\Db\WopiLockMapper;
use OCA\Office\Db\WopiMapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\Files\Cache\IFileAccess;

/**
 * Finds the files under a folder that have a live token or lock. It reads the files office holds
 * live rows for and asks the file cache which of them are in the folder, so the cost grows with
 * the number of open sessions on the instance, not with the size of the folder. Expired rows are
 * left to the cleanup job.
 */
class SessionFilesInFolder {
	private const int PAGE = IQueryBuilder::MAX_IN_PARAMETERS;

	public function __construct(
		private IFileAccess $fileAccess,
		private WopiMapper $wopiMapper,
		private WopiLockMapper $wopiLockMapper,
	) {
	}

	/**
	 * IDs of the files below the folder, at any depth, that have a live token or lock.
	 *
	 * @return int[]
	 */
	public function find(int $folderId): array {
		$folder = $this->fileAccess->getByFileId($folderId);
		if ($folder === null) {
			return [];
		}
		// The slash keeps a sibling whose name starts with the folder's ("a" and "ab") out.
		return $this->findBelow($folder->getStorageId(), $folder->getPath() === '' ? '' : $folder->getPath() . '/');
	}

	/**
	 * IDs of the files in a storage, such as a user's home, that have a live token or lock.
	 *
	 * @return int[]
	 */
	public function findInStorage(int $storageId): array {
		return $this->findBelow($storageId, '');
	}

	/** @return int[] */
	private function findBelow(int $storageId, string $prefix): array {
		$found = [];
		foreach ([$this->wopiMapper, $this->wopiLockMapper] as $mapper) {
			$after = 0;
			do {
				$fileIds = $mapper->getLiveFileIdsAfter($after, self::PAGE);
				if ($fileIds === []) {
					break;
				}
				foreach ($this->fileAccess->getByFileIdsInStorage($fileIds, $storageId) as $entry) {
					if (str_starts_with($entry->getPath(), $prefix)) {
						$found[$entry->getId()] = true;
					}
				}
				$after = $fileIds[count($fileIds) - 1];
			} while (count($fileIds) === self::PAGE);
		}

		return array_keys($found);
	}
}
