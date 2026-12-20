<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Db;

use OCP\AppFramework\Db\QBMapper;
use OCP\DB\QueryBuilder\IQueryBuilder;

/**
 * Reading and deleting a mapper's rows by the file they are for, in its table's fileid column.
 *
 * @psalm-require-extends QBMapper
 */
trait RowsByFileId {
	/**
	 * The distinct file IDs above $afterFileId with a row that hasn't expired, in ascending order,
	 * at most $limit of them: pass the last one back to read the next page. Expired rows are left
	 * to the cleanup job.
	 *
	 * @return int[]
	 */
	public function getLiveFileIdsAfter(int $afterFileId, int $limit): array {
		$qb = $this->db->getQueryBuilder();
		$qb->selectDistinct('fileid')
			->from($this->getTableName())
			->where($qb->expr()->gt('fileid', $qb->createNamedParameter($afterFileId, IQueryBuilder::PARAM_INT)))
			// A token without an expiry never expires (Wopi::isExpired()).
			->andWhere($qb->expr()->orX(
				$qb->expr()->isNull('expiry'),
				$qb->expr()->gte('expiry', $qb->createNamedParameter($this->timeFactory->getTime(), IQueryBuilder::PARAM_INT)),
			))
			->orderBy('fileid', 'ASC')
			->setMaxResults($limit);

		$result = $qb->executeQuery();
		$fileIds = array_map('intval', $result->fetchFirstColumn());
		$result->closeCursor();

		return $fileIds;
	}

	/**
	 * Delete the rows for these files.
	 *
	 * @param int[] $fileIds
	 */
	public function deleteByFileIds(array $fileIds): void {
		foreach (array_chunk($fileIds, IQueryBuilder::MAX_IN_PARAMETERS) as $chunk) {
			$qb = $this->db->getQueryBuilder();
			$qb->delete($this->getTableName())
				->where($qb->expr()->in('fileid', $qb->createNamedParameter($chunk, IQueryBuilder::PARAM_INT_ARRAY)));
			$qb->executeStatement();
		}
	}
}
