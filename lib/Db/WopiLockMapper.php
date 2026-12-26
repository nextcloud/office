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
	 * An expired lock counts as none, and what was saved under it isn't the new session's.
	 */
	public function lock(int $fileId, string $lockId, int $seconds = self::LOCK_TTL): ?string {
		$now = $this->timeFactory->getTime();
		$qb = $this->db->getQueryBuilder();
		$expired = $qb->getColumnName('expiry') . ' < ' . (string)$qb->createNamedParameter($now, IQueryBuilder::PARAM_INT);
		$qb->update('office_wopi_locks')
			// Set before expiry: MySQL works from left to right and would already see the new one.
			->set('last_save', $qb->createFunction('CASE WHEN ' . $expired . ' THEN NULL ELSE ' . $qb->getColumnName('last_save') . ' END'))
			->set('lock_id', $qb->createNamedParameter($lockId))
			->set('expiry', $qb->createNamedParameter($now + $seconds, IQueryBuilder::PARAM_INT))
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
		$lock->setExpiry($now + $seconds);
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
	 * Notes the file's Version after a save under this lock. Does nothing if $lockId no longer holds it:
	 * whoever does now hasn't made that save.
	 */
	public function rememberSave(int $fileId, string $lockId, string $version): void {
		$qb = $this->db->getQueryBuilder();
		$qb->update('office_wopi_locks')
			->set('last_save', $qb->createNamedParameter($version))
			->where($this->heldBy($qb, $fileId, $lockId, $this->timeFactory->getTime()));
		$qb->executeStatement();
	}

	/** What rememberSave() last noted in the time $lockId has held the lock, or null. */
	public function lastSave(int $fileId, string $lockId): ?string {
		$lock = $this->findByFileId($fileId);
		return $lock !== null && !$lock->isExpired() && $lock->getLockId() === $lockId ? $lock->getLastSave() : null;
	}

	/**
	 * UnlockAndRelock: replace the lock with $newLockId while $oldLockId holds it.
	 */
	public function relock(int $fileId, string $oldLockId, string $newLockId): ?string {
		$now = $this->timeFactory->getTime();
		$qb = $this->db->getQueryBuilder();
		$qb->update('office_wopi_locks')
			->set('last_save', $qb->createNamedParameter(null, IQueryBuilder::PARAM_NULL))
			->set('lock_id', $qb->createNamedParameter($newLockId))
			->set('expiry', $qb->createNamedParameter($now + self::LOCK_TTL, IQueryBuilder::PARAM_INT))
			->where($this->heldBy($qb, $fileId, $oldLockId, $now));

		return $qb->executeStatement() > 0 ? null : $this->currentLockId($fileId);
	}

	/**
	 * Takes back a lock just granted, while $lockId still holds it: for a LOCK that has to be
	 * refused after all. UNLOCK goes through expire().
	 */
	public function unlock(int $fileId, string $lockId): void {
		$now = $this->timeFactory->getTime();
		$qb = $this->db->getQueryBuilder();
		$qb->delete('office_wopi_locks')
			->where($this->heldBy($qb, $fileId, $lockId, $now));
		$qb->executeStatement();
	}

	/**
	 * UNLOCK's first half: the lock stops counting, but its row stays until the lock is released in
	 * Files (deleteExpiredByFileId()), so that ReleaseExpiredLocksJob retries a release that fails.
	 *
	 * @return string|null null when the caller held the lock, else the current lock ID ('' for none)
	 */
	public function expire(int $fileId, string $lockId): ?string {
		$now = $this->timeFactory->getTime();
		$qb = $this->db->getQueryBuilder();
		$qb->update('office_wopi_locks')
			->set('expiry', $qb->createNamedParameter($now - 1, IQueryBuilder::PARAM_INT))
			->where($this->heldBy($qb, $fileId, $lockId, $now));

		return $qb->executeStatement() > 0 ? null : $this->currentLockId($fileId);
	}

	/**
	 * Expires the locks on these files, whoever holds them: for files being deleted.
	 *
	 * @param int[] $fileIds
	 */
	public function expireByFileIds(array $fileIds): void {
		$past = $this->timeFactory->getTime() - 1;
		foreach (array_chunk($fileIds, IQueryBuilder::MAX_IN_PARAMETERS) as $chunk) {
			$qb = $this->db->getQueryBuilder();
			$qb->update('office_wopi_locks')
				->set('expiry', $qb->createNamedParameter($past, IQueryBuilder::PARAM_INT))
				->where($qb->expr()->in('fileid', $qb->createNamedParameter($chunk, IQueryBuilder::PARAM_INT_ARRAY)))
				->andWhere($qb->expr()->gt('expiry', $qb->createNamedParameter($past, IQueryBuilder::PARAM_INT)));
			$qb->executeStatement();
		}
	}

	/** Deletes the file's lock row if it is still expired: a LOCK may have taken it over since. */
	public function deleteExpiredByFileId(int $fileId): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete('office_wopi_locks')
			->where($qb->expr()->eq('fileid', $qb->createNamedParameter($fileId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->lt('expiry', $qb->createNamedParameter($this->timeFactory->getTime(), IQueryBuilder::PARAM_INT)));
		$qb->executeStatement();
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
	 * Expired lock rows, for the job that removes them, a page at a time in row ID order.
	 *
	 * @param int|null $expiredBefore only rows that expired before this time; null for now
	 * @param int|null $expiredSince only rows that expired at or after this time
	 * @return array<int, int> file IDs by row ID, for rows after $afterId
	 */
	public function getExpiredLocks(int $afterId = 0, int $limit = 500, ?int $expiredBefore = null, ?int $expiredSince = null): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('id', 'fileid')
			->from('office_wopi_locks')
			->where($qb->expr()->lt('expiry', $qb->createNamedParameter($expiredBefore ?? $this->timeFactory->getTime(), IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->gt('id', $qb->createNamedParameter($afterId, IQueryBuilder::PARAM_INT)))
			->orderBy('id')
			->setMaxResults($limit);
		if ($expiredSince !== null) {
			$qb->andWhere($qb->expr()->gte('expiry', $qb->createNamedParameter($expiredSince, IQueryBuilder::PARAM_INT)));
		}

		return $this->fileIdsById($qb);
	}

	/**
	 * Lock rows, expired or not, a page at a time in row ID order.
	 *
	 * @return array<int, int> file IDs by row ID, for rows after $afterId
	 */
	public function lockedFileIds(int $afterId, int $limit): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('id', 'fileid')
			->from('office_wopi_locks')
			->where($qb->expr()->gt('id', $qb->createNamedParameter($afterId, IQueryBuilder::PARAM_INT)))
			->orderBy('id')
			->setMaxResults($limit);

		return $this->fileIdsById($qb);
	}

	/**
	 * Which of these files have a lock row, expired or not.
	 *
	 * @param int[] $fileIds
	 * @return int[]
	 */
	public function lockedAmong(array $fileIds): array {
		$locked = [];
		foreach (array_chunk($fileIds, IQueryBuilder::MAX_IN_PARAMETERS) as $chunk) {
			$qb = $this->db->getQueryBuilder();
			$qb->select('fileid')
				->from('office_wopi_locks')
				->where($qb->expr()->in('fileid', $qb->createNamedParameter($chunk, IQueryBuilder::PARAM_INT_ARRAY)));
			$result = $qb->executeQuery();
			$locked = [...$locked, ...array_map(intval(...), $result->fetchFirstColumn())];
			$result->closeCursor();
		}
		return $locked;
	}

	/** @return array<int, int> */
	private function fileIdsById(IQueryBuilder $qb): array {
		$result = $qb->executeQuery();
		$fileIds = [];
		while (($row = $result->fetch()) !== false) {
			$fileIds[(int)$row['id']] = (int)$row['fileid'];
		}
		$result->closeCursor();
		return $fileIds;
	}

	/**
	 * Delete the lock rows with these primary-key IDs that are still expired: a LOCK may have
	 * taken one over since getExpiredLocks() read it.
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
