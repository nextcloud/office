<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Db;

use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\Files\Lock\ILock;
use OCP\IDBConnection;

/**
 * What the legacy apps hold on files, read from other apps' tables: no public API lists a lock
 * provider's locks by owner, or richdocuments' sessions. Each read answers nothing when the table
 * isn't there (the app was never installed).
 *
 * Not final: unit tests stand in for it.
 */
class LegacyAppHolds {
	/** files_lock's table (nextcloud/files_lock LocksRequest::TABLE_LOCKS). */
	private const string FILES_LOCK = 'files_lock';
	/** richdocuments' session table (nextcloud/richdocuments WopiMapper). */
	private const string RICHDOCUMENTS_WOPI = 'richdocuments_wopi';

	public function __construct(
		private IDBConnection $db,
		private ITimeFactory $timeFactory,
	) {
	}

	/**
	 * The files an app holds a files_lock app lock on. files_lock keeps the owner of an app lock,
	 * the app id, in its user_id column.
	 *
	 * @return list<int>
	 */
	public function appLockedFileIds(string $appId): array {
		if (!$this->db->tableExists(self::FILES_LOCK)) {
			return [];
		}
		$qb = $this->db->getQueryBuilder();
		$qb->select('file_id')
			->from(self::FILES_LOCK)
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($appId)))
			->andWhere($qb->expr()->eq('type', $qb->createNamedParameter(ILock::TYPE_APP, IQueryBuilder::PARAM_INT)));
		$result = $qb->executeQuery();
		$ids = array_map(intval(...), $result->fetchFirstColumn());
		$result->closeCursor();
		return $ids;
	}

	/**
	 * How many files have an unexpired richdocuments session: issued, not necessarily still open.
	 */
	public function filesOpenInRichdocuments(): int {
		if (!$this->db->tableExists(self::RICHDOCUMENTS_WOPI)) {
			return 0;
		}
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->createFunction('COUNT(DISTINCT ' . $qb->getColumnName('fileid') . ')'))
			->from(self::RICHDOCUMENTS_WOPI)
			->where($qb->expr()->gt('expiry', $qb->createNamedParameter($this->timeFactory->getTime(), IQueryBuilder::PARAM_INT)));
		$result = $qb->executeQuery();
		$count = (int)$result->fetchOne();
		$result->closeCursor();
		return $count;
	}
}
