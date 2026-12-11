<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Db;

use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\Exception;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * Named time windows, each claimed by one request at a time, also across web servers that
 * share the database.
 */
class WindowClaims {
	public function __construct(
		private IDBConnection $db,
		private ITimeFactory $timeFactory,
	) {
	}

	/**
	 * Claim the window $name for the next $seconds. True for the one request that gets it,
	 * false while an earlier claim still holds. Decided by one statement, or for a window
	 * never claimed before by the unique index on its name, so two requests can't both win.
	 *
	 * A claim ending more than two windows from now can only come from a server whose clock
	 * was far ahead, and is taken over rather than holding the window until then. The margin
	 * tolerates clock differences of up to one window between servers.
	 */
	public function claim(string $name, int $seconds): bool {
		$now = $this->timeFactory->getTime();
		$qb = $this->db->getQueryBuilder();
		$qb->update('office_claims')
			->set('expiry', $qb->createNamedParameter($now + $seconds, IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('name', $qb->createNamedParameter($name)))
			->andWhere($qb->expr()->orX(
				$qb->expr()->lte('expiry', $qb->createNamedParameter($now, IQueryBuilder::PARAM_INT)),
				$qb->expr()->gt('expiry', $qb->createNamedParameter($now + 2 * $seconds, IQueryBuilder::PARAM_INT)),
			));
		if ($qb->executeStatement() > 0) {
			return true;
		}

		// Still claimed: refused without trying the insert, which would fail and log a database error.
		if ($this->exists($name)) {
			return false;
		}

		$qb = $this->db->getQueryBuilder();
		$qb->insert('office_claims')
			->values([
				'name' => $qb->createNamedParameter($name),
				'expiry' => $qb->createNamedParameter($now + $seconds, IQueryBuilder::PARAM_INT),
			]);
		try {
			$qb->executeStatement();
			return true;
		} catch (Exception $e) {
			if ($e->getReason() !== Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
				throw $e;
			}
			return false;
		}
	}

	private function exists(string $name): bool {
		$qb = $this->db->getQueryBuilder();
		$qb->select('id')
			->from('office_claims')
			->where($qb->expr()->eq('name', $qb->createNamedParameter($name)));
		$result = $qb->executeQuery();
		$found = $result->fetchOne() !== false;
		$result->closeCursor();

		return $found;
	}
}
