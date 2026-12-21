<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Tests\Integration;

use OCA\Office\Db\WopiLockMapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\Server;
use PHPUnit\Framework\TestCase;

/**
 * The lock operations' SQL on the real database: what holds a file's lock, and when it expires.
 */
final class WopiLockMapperTest extends TestCase {
	private const int FILE_ID = 2_000_000_001;

	private WopiLockMapper $locks;

	protected function setUp(): void {
		$this->locks = Server::get(WopiLockMapper::class);
		$this->deleteRow();
	}

	protected function tearDown(): void {
		$this->deleteRow();
	}

	public function testLockTakesAFreeFile(): void {
		$this->assertNull($this->locks->lock(self::FILE_ID, 'a'));
		$this->assertSame('a', $this->locks->findByFileId(self::FILE_ID)?->getLockId());
	}

	public function testLockWithTheHeldIdExtendsIt(): void {
		$this->setRow('a', time() + 10);

		$this->assertNull($this->locks->lock(self::FILE_ID, 'a'));
		$this->assertGreaterThan(time() + 10, $this->locks->findByFileId(self::FILE_ID)?->getExpiry());
	}

	public function testLockWithAnotherIdIsRefusedAndNamesTheHolder(): void {
		$this->setRow('a', time() + 600);

		$this->assertSame('a', $this->locks->lock(self::FILE_ID, 'b'));
		$this->assertSame('a', $this->locks->findByFileId(self::FILE_ID)?->getLockId());
	}

	public function testLockTakesOverAnExpiredLock(): void {
		$this->setRow('a', time() - 1);

		$this->assertNull($this->locks->lock(self::FILE_ID, 'b'));
		$this->assertSame('b', $this->locks->findByFileId(self::FILE_ID)?->getLockId());
	}

	public function testRefreshExtendsTheHeldLock(): void {
		$this->setRow('a', time() + 10);

		$this->assertNull($this->locks->refresh(self::FILE_ID, 'a'));
		$this->assertGreaterThan(time() + 10, $this->locks->findByFileId(self::FILE_ID)?->getExpiry());
	}

	public function testRefreshWithAnotherIdIsRefused(): void {
		$this->setRow('a', time() + 600);

		$this->assertSame('a', $this->locks->refresh(self::FILE_ID, 'b'));
	}

	public function testRefreshOfAnExpiredLockIsRefusedAndNamesNoHolder(): void {
		$this->setRow('a', time() - 1);

		$this->assertSame('', $this->locks->refresh(self::FILE_ID, 'a'));
	}

	public function testRefreshOfAFreeFileIsRefused(): void {
		$this->assertSame('', $this->locks->refresh(self::FILE_ID, 'a'));
		$this->assertNull($this->locks->findByFileId(self::FILE_ID));
	}

	public function testRelockReplacesTheHeldLock(): void {
		$this->setRow('a', time() + 600);

		$this->assertNull($this->locks->relock(self::FILE_ID, 'a', 'b'));
		$this->assertSame('b', $this->locks->findByFileId(self::FILE_ID)?->getLockId());
	}

	public function testRelockFromAnotherIdIsRefused(): void {
		$this->setRow('a', time() + 600);

		$this->assertSame('a', $this->locks->relock(self::FILE_ID, 'x', 'b'));
		$this->assertSame('a', $this->locks->findByFileId(self::FILE_ID)?->getLockId());
	}

	public function testRelockOfAnExpiredLockIsRefused(): void {
		$this->setRow('a', time() - 1);

		$this->assertSame('', $this->locks->relock(self::FILE_ID, 'a', 'b'));
	}

	public function testUnlockReleasesTheHeldLock(): void {
		$this->setRow('a', time() + 600);

		$this->locks->unlock(self::FILE_ID, 'a');

		$this->assertNull($this->locks->findByFileId(self::FILE_ID));
	}

	public function testUnlockWithAnotherIdIsRefused(): void {
		$this->setRow('a', time() + 600);

		$this->locks->unlock(self::FILE_ID, 'b');

		$this->assertNotNull($this->locks->findByFileId(self::FILE_ID));
	}

	public function testUnlockOfAnExpiredLockIsRefused(): void {
		$this->setRow('a', time() - 1);

		$this->locks->unlock(self::FILE_ID, 'a');

		$this->assertNotNull($this->locks->findByFileId(self::FILE_ID), 'an expired row is the job\'s');
	}

	public function testCleanupLeavesALockTakenOverAfterItWasListed(): void {
		$this->setRow('a', time() - 1);
		$expired = array_keys($this->locks->getExpiredLocks());
		$this->assertNotSame([], $expired);

		$this->assertNull($this->locks->lock(self::FILE_ID, 'b'));
		$this->locks->deleteExpiredByIds($expired);

		$this->assertSame('b', $this->locks->findByFileId(self::FILE_ID)?->getLockId());
	}

	public function testCleanupDeletesAListedLockThatIsStillExpired(): void {
		$this->setRow('a', time() - 1);

		$this->locks->deleteExpiredByIds(array_keys($this->locks->getExpiredLocks()));

		$this->assertNull($this->locks->findByFileId(self::FILE_ID));
	}

	public function testExpireEndsTheHeldLockButKeepsItsRow(): void {
		$this->setRow('a', time() + 600);

		$this->assertNull($this->locks->expire(self::FILE_ID, 'a'));
		$this->assertTrue($this->locks->findByFileId(self::FILE_ID)?->isExpired());
	}

	public function testExpireWithAnotherIdIsRefusedAndNamesTheHolder(): void {
		$this->setRow('a', time() + 600);

		$this->assertSame('a', $this->locks->expire(self::FILE_ID, 'b'));
		$this->assertFalse($this->locks->findByFileId(self::FILE_ID)?->isExpired());
	}

	public function testExpireByFileIdsEndsWhoeverHoldsTheLock(): void {
		$this->setRow('a', time() + 600);

		$this->locks->expireByFileIds([self::FILE_ID]);

		$this->assertTrue($this->locks->findByFileId(self::FILE_ID)?->isExpired());
	}

	public function testDeleteExpiredByFileIdLeavesALockTakenOverSince(): void {
		$this->setRow('a', time() + 600);
		$this->locks->expire(self::FILE_ID, 'a');
		$this->assertNull($this->locks->lock(self::FILE_ID, 'b'));

		$this->locks->deleteExpiredByFileId(self::FILE_ID);

		$this->assertSame('b', $this->locks->findByFileId(self::FILE_ID)?->getLockId());
	}

	public function testDeleteExpiredByFileIdDeletesAnExpiredLock(): void {
		$this->setRow('a', time() - 1);

		$this->locks->deleteExpiredByFileId(self::FILE_ID);

		$this->assertNull($this->locks->findByFileId(self::FILE_ID));
	}

	public function testExpiredLocksCanBeLimitedToThoseExpiredLongAgo(): void {
		$this->setRow('a', time() - 100);

		$this->assertContains(self::FILE_ID, $this->locks->getExpiredLocks(expiredBefore: time() - 50));
		$this->assertNotContains(self::FILE_ID, $this->locks->getExpiredLocks(expiredBefore: time() - 200));
	}

	public function testExpiredLocksCanBeLimitedToThoseExpiredSinceATime(): void {
		$this->setRow('a', time() - 100);

		$this->assertContains(self::FILE_ID, $this->locks->getExpiredLocks(expiredSince: time() - 200));
		$this->assertNotContains(self::FILE_ID, $this->locks->getExpiredLocks(expiredSince: time() - 50));
	}

	private function setRow(string $lockId, int $expiry): void {
		$qb = Server::get(IDBConnection::class)->getQueryBuilder();
		$qb->insert('office_wopi_locks')
			->values([
				'fileid' => $qb->createNamedParameter(self::FILE_ID, IQueryBuilder::PARAM_INT),
				'lock_id' => $qb->createNamedParameter($lockId),
				'expiry' => $qb->createNamedParameter($expiry, IQueryBuilder::PARAM_INT),
			])
			->executeStatement();
	}

	private function deleteRow(): void {
		$qb = Server::get(IDBConnection::class)->getQueryBuilder();
		$qb->delete('office_wopi_locks')
			->where($qb->expr()->eq('fileid', $qb->createNamedParameter(self::FILE_ID, IQueryBuilder::PARAM_INT)))
			->executeStatement();
	}
}
