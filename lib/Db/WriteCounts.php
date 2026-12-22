<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Db;

use OCP\DB\Exception;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * How often each file opened in office has been written since it was first opened. A file never
 * opened in office has no row, so counting a write to it is one UPDATE that finds nothing.
 */
class WriteCounts {
	public function __construct(
		private IDBConnection $db,
		private string $table = 'office_write_counts',
	) {
	}

	/**
	 * The file's count, started here if it has none. It starts at a random number, so that a count
	 * lost and started again doesn't repeat one given out before.
	 */
	public function of(int $fileId): int {
		$count = $this->find($fileId);
		if ($count !== null) {
			return $count;
		}
		$this->db->insertIgnoreConflict($this->table, ['file_id' => $fileId, 'writes' => random_int(1, 2 ** 40)]);

		// Read back: another request may have started the count first.
		return $this->find($fileId) ?? throw new \RuntimeException('The write count of file ' . $fileId . ' was not stored');
	}

	/**
	 * Count a write, if the file has a count. The caller may be in a transaction that isn't office's;
	 * a failure here is then undone to a savepoint, because PostgreSQL would refuse everything that
	 * follows in that transaction. The savepoint is set by hand: with beginTransaction() the
	 * connection would count a level too many once setting or undoing it fails, and the caller's own
	 * commit or rollback would go wrong.
	 *
	 * @throws Exception
	 */
	public function increase(int $fileId): void {
		$qb = $this->db->getQueryBuilder();
		$qb->update($this->table)
			->set('writes', $qb->func()->add('writes', $qb->createNamedParameter(1, IQueryBuilder::PARAM_INT)))
			->where($qb->expr()->eq('file_id', $qb->createNamedParameter($fileId, IQueryBuilder::PARAM_INT)));
		if (!$this->db->inTransaction()) {
			$qb->executeStatement();
			return;
		}

		$this->db->executeStatement('SAVEPOINT office_write_count');
		try {
			$qb->executeStatement();
		} catch (\Throwable $e) {
			$this->db->executeStatement('ROLLBACK TO SAVEPOINT office_write_count');
			throw $e;
		} finally {
			// PostgreSQL keeps every one, and a lock with it, until the caller commits. Oracle has no RELEASE.
			if ($this->db->getDatabaseProvider() !== IDBConnection::PLATFORM_ORACLE) {
				$this->db->executeStatement('RELEASE SAVEPOINT office_write_count');
			}
		}
	}

	/**
	 * The files above $afterFileId that have a count, in ascending order.
	 *
	 * @return list<int>
	 */
	public function fileIdsAfter(int $afterFileId, int $limit): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('file_id')
			->from($this->table)
			->where($qb->expr()->gt('file_id', $qb->createNamedParameter($afterFileId, IQueryBuilder::PARAM_INT)))
			->orderBy('file_id', 'ASC')
			->setMaxResults($limit);
		$result = $qb->executeQuery();
		$fileIds = array_map('intval', $result->fetchFirstColumn());
		$result->closeCursor();

		return $fileIds;
	}

	/** @param list<int> $fileIds at most IQueryBuilder::MAX_IN_PARAMETERS */
	public function forget(array $fileIds): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->table)
			->where($qb->expr()->in('file_id', $qb->createNamedParameter($fileIds, IQueryBuilder::PARAM_INT_ARRAY)));
		$qb->executeStatement();
	}

	private function find(int $fileId): ?int {
		$qb = $this->db->getQueryBuilder();
		$qb->select('writes')
			->from($this->table)
			->where($qb->expr()->eq('file_id', $qb->createNamedParameter($fileId, IQueryBuilder::PARAM_INT)));
		$result = $qb->executeQuery();
		$counts = array_map('intval', $result->fetchFirstColumn());
		$result->closeCursor();

		return $counts[0] ?? null;
	}
}
