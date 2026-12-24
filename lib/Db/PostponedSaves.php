<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Db;

use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * Files with a save that was told to come again later, until a later save of the same file is
 * stored or the file is deleted. Only the file ID and the time are kept. They are rows of office_claims that end after a day. In the database rather than in app
 * config, which another web server may read up to three seconds late: an editor tries again after one.
 */
class PostponedSaves {
	private const string NAME = 'postponed-save-';
	public const int KEPT = 24 * 3600;

	public function __construct(
		private IDBConnection $db,
	) {
	}

	public function add(int $fileId, int $at): void {
		$this->db->insertIgnoreConflict('office_claims', ['name' => self::NAME . $fileId, 'expiry' => $at + self::KEPT]);
		// There already: the last refusal counts.
		$qb = $this->db->getQueryBuilder();
		$qb->update('office_claims')
			->set('expiry', $qb->createNamedParameter($at + self::KEPT, IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('name', $qb->createNamedParameter(self::NAME . $fileId)))
			->andWhere($qb->expr()->lt('expiry', $qb->createNamedParameter($at + self::KEPT, IQueryBuilder::PARAM_INT)));
		$qb->executeStatement();
	}

	/**
	 * A save of the file was stored.
	 *
	 * @param int $arrived when it reached the server. A save refused since then can hold newer content,
	 *                     so it stays: two saves of a file can overlap.
	 */
	public function settle(int $fileId, int $arrived): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete('office_claims')
			->where($qb->expr()->eq('name', $qb->createNamedParameter(self::NAME . $fileId)))
			->andWhere($qb->expr()->lt('expiry', $qb->createNamedParameter($arrived + self::KEPT, IQueryBuilder::PARAM_INT)));
		$qb->executeStatement();
	}

	/** When the last one was refused, of any file. */
	public function lastAt(): ?int {
		$qb = $this->db->getQueryBuilder();
		$qb->select('expiry')
			->from('office_claims')
			->where($qb->expr()->like('name', $qb->createNamedParameter($this->db->escapeLikeParameter(self::NAME) . '%')))
			->orderBy('expiry', 'DESC')
			->setMaxResults(1);
		$result = $qb->executeQuery();
		$expiries = array_map('intval', $result->fetchFirstColumn());
		$result->closeCursor();

		return $expiries === [] ? null : $expiries[0] - self::KEPT;
	}

	/** @param int[] $fileIds deleted files: nobody can save them any more */
	public function deleteByFileIds(array $fileIds): void {
		foreach (array_chunk($fileIds, IQueryBuilder::MAX_IN_PARAMETERS) as $chunk) {
			$names = array_map(static fn (int $fileId): string => self::NAME . $fileId, $chunk);
			$qb = $this->db->getQueryBuilder();
			$qb->delete('office_claims')
				->where($qb->expr()->in('name', $qb->createNamedParameter($names, IQueryBuilder::PARAM_STR_ARRAY)));
			$qb->executeStatement();
		}
	}

	public function forgetExpired(int $now): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete('office_claims')
			->where($qb->expr()->like('name', $qb->createNamedParameter($this->db->escapeLikeParameter(self::NAME) . '%')))
			->andWhere($qb->expr()->lt('expiry', $qb->createNamedParameter($now, IQueryBuilder::PARAM_INT)));
		$qb->executeStatement();
	}
}
