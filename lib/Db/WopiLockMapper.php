<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Db;

use OCP\AppFramework\Db\QBMapper;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\QueryBuilder\ICompositeExpression;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/** @template-extends QBMapper<WopiLock> */
class WopiLockMapper extends QBMapper {
	use RowsByFileId;

	// WOPI spec: locks are valid for 30 minutes; editor must refresh before expiry.
	public const int LOCK_TTL = 1800;

	public function __construct(
		IDBConnection $db,
		private ITimeFactory $timeFactory,
	) {
		parent::__construct($db, 'office_wopi_locks', WopiLock::class);
	}

	/**
	 * Return the current non-expired lock for a file, or null if none exists.
	 */
	public function findByFileId(int $fileId): ?WopiLock {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from('office_wopi_locks')
			->where($qb->expr()->eq('fileid', $qb->createNamedParameter($fileId, IQueryBuilder::PARAM_INT)));

		try {
			$lock = $this->findEntity($qb);
			return $lock;
		} catch (\OCP\AppFramework\Db\DoesNotExistException) {
			return null;
		}
	}

	/*
	 * Each lock operation below is decided by one statement, so requests for the same file on
	 * several web servers sharing the database can't both act on what they read before the
	 * other wrote. Each returns null when it succeeded, and otherwise the lock ID that holds
	 * the file ('' for none), for the X-WOPI-Lock header of the 409.
	 */

	/**
	 * LOCK: take the file's lock for $lockId, or extend it when $lockId already holds it.
	 * An expired lock counts as none.
	 */
	public function lock(int $fileId, string $lockId): ?string {
		$now = $this->timeFactory->getTime();
		$qb = $this->db->getQueryBuilder();
		$qb->update('office_wopi_locks')
			->set('lock_id', $qb->createNamedParameter($lockId))
			->set('expiry', $qb->createNamedParameter($now + self::LOCK_TTL, IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('fileid', $qb->createNamedParameter($fileId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->orX(
				$qb->expr()->eq('lock_id', $qb->createNamedParameter($lockId)),
				$qb->expr()->lt('expiry', $qb->createNamedParameter($now, IQueryBuilder::PARAM_INT)),
			));
		if ($qb->executeStatement() > 0) {
			return null;
		}

		// Refused without trying the insert, which would fail and log a database error.
		$holder = $this->currentLockId($fileId);
		if ($holder !== '') {
			return $holder;
		}

		// No lock row: the unique index on fileid lets only one insert through, and a request
		// that loses the race is refused rather than overwriting the winner.
		$lock = new WopiLock();
		$lock->setFileid($fileId);
		$lock->setLockId($lockId);
		$lock->setExpiry($now + self::LOCK_TTL);
		try {
			$this->insert($lock);
			return null;
		} catch (\OCP\DB\Exception $e) {
			if ($e->getReason() !== \OCP\DB\Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
				throw $e;
			}
		}

		return $this->currentLockId($fileId);
	}

	/**
	 * REFRESH_LOCK: extend the lock while $lockId holds it.
	 */
	public function refresh(int $fileId, string $lockId): ?string {
		$now = $this->timeFactory->getTime();
		$qb = $this->db->getQueryBuilder();
		$qb->update('office_wopi_locks')
			->set('expiry', $qb->createNamedParameter($now + self::LOCK_TTL, IQueryBuilder::PARAM_INT))
			->where($this->heldBy($qb, $fileId, $lockId, $now));

		return $qb->executeStatement() > 0 ? null : $this->currentLockId($fileId);
	}

	/**
	 * UnlockAndRelock: replace the lock with $newLockId while $oldLockId holds it.
	 */
	public function relock(int $fileId, string $oldLockId, string $newLockId): ?string {
		$now = $this->timeFactory->getTime();
		$qb = $this->db->getQueryBuilder();
		$qb->update('office_wopi_locks')
			->set('lock_id', $qb->createNamedParameter($newLockId))
			->set('expiry', $qb->createNamedParameter($now + self::LOCK_TTL, IQueryBuilder::PARAM_INT))
			->where($this->heldBy($qb, $fileId, $oldLockId, $now));

		return $qb->executeStatement() > 0 ? null : $this->currentLockId($fileId);
	}

	/**
	 * UNLOCK: release the lock while $lockId holds it.
	 */
	public function unlock(int $fileId, string $lockId): ?string {
		$now = $this->timeFactory->getTime();
		$qb = $this->db->getQueryBuilder();
		$qb->delete('office_wopi_locks')
			->where($this->heldBy($qb, $fileId, $lockId, $now));

		return $qb->executeStatement() > 0 ? null : $this->currentLockId($fileId);
	}

	private function heldBy(IQueryBuilder $qb, int $fileId, string $lockId, int $now): ICompositeExpression {
		return $qb->expr()->andX(
			$qb->expr()->eq('fileid', $qb->createNamedParameter($fileId, IQueryBuilder::PARAM_INT)),
			$qb->expr()->eq('lock_id', $qb->createNamedParameter($lockId)),
			$qb->expr()->gte('expiry', $qb->createNamedParameter($now, IQueryBuilder::PARAM_INT)),
		);
	}

	private function currentLockId(int $fileId): string {
		$lock = $this->findByFileId($fileId);
		return $lock !== null && !$lock->isExpired() ? $lock->getLockId() : '';
	}

	/**
	 * Return IDs of expired lock rows for the cleanup job.
	 *
	 * @return int[]
	 */
	public function getExpiredLockIds(int $limit = 500): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('id')
			->from('office_wopi_locks')
			->where($qb->expr()->lt('expiry', $qb->createNamedParameter($this->timeFactory->getTime(), IQueryBuilder::PARAM_INT)))
			->setMaxResults($limit);

		return array_map('intval', array_column($qb->executeQuery()->fetchAll(), 'id'));
	}

	/**
	 * Delete the lock rows with these primary-key IDs that are still expired: a LOCK may have
	 * taken one over since getExpiredLockIds() read it.
	 *
	 * @param int[] $ids
	 */
	public function deleteExpiredByIds(array $ids): void {
		if (empty($ids)) {
			return;
		}
		$qb = $this->db->getQueryBuilder();
		$qb->delete('office_wopi_locks')
			->where($qb->expr()->in('id', $qb->createNamedParameter($ids, IQueryBuilder::PARAM_INT_ARRAY)))
			->andWhere($qb->expr()->lt('expiry', $qb->createNamedParameter($this->timeFactory->getTime(), IQueryBuilder::PARAM_INT)));
		$qb->executeStatement();
	}
}
