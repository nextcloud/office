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
use PHPUnit\Framework\Attributes\DataProvider;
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

	/** @return array<string, array{\Closure(WopiLockMapper): ?string}> what a session does while it goes on */
	public static function duringASession(): array {
		return [
			'REFRESH_LOCK' => [static fn (WopiLockMapper $locks): ?string => $locks->refresh(self::FILE_ID, 'a')],
			'LOCK by the next person, or again' => [static fn (WopiLockMapper $locks): ?string => $locks->lock(self::FILE_ID, 'a')],
			'a LOCK that is refused' => [static fn (WopiLockMapper $locks): ?string => $locks->lock(self::FILE_ID, 'b') === 'a' ? null : 'not refused'],
		];
	}

	/** @param \Closure(WopiLockMapper): ?string $step */
	#[DataProvider('duringASession')]
	public function testTheLastSaveIsKnownForAsLongAsTheSessionLasts(\Closure $step): void {
		$this->locks->lock(self::FILE_ID, 'a');
		$this->assertNull($this->locks->lastSave(self::FILE_ID, 'a'));
		$this->locks->rememberSave(self::FILE_ID, 'a', '1700000000-100-7');

		$this->assertNull($step($this->locks));

		$this->assertSame('1700000000-100-7', $this->locks->lastSave(self::FILE_ID, 'a'));
		$this->assertNull($this->locks->lastSave(self::FILE_ID, 'b'));
	}

	/** @return array<string, array{\Closure(self): void, string}> what ends it, and the ID the next one has */
	public static function betweenSessions(): array {
		$expire = static fn (self $test): ?string => $test->locks->expire(self::FILE_ID, 'a');
		return [
			'UNLOCK, and the same ID again' => [$expire, 'a'],
			'UNLOCK, and another ID' => [$expire, 'b'],
			'nothing heard of it for too long' => [static function (self $test): void {
				$qb = Server::get(IDBConnection::class)->getQueryBuilder();
				$qb->update('office_wopi_locks')
					->set('expiry', $qb->createNamedParameter(time() - 5, IQueryBuilder::PARAM_INT))
					->where($qb->expr()->eq('fileid', $qb->createNamedParameter(self::FILE_ID, IQueryBuilder::PARAM_INT)))
					->executeStatement();
			}, 'a'],
		];
	}

	/** Euro-Office has one lock ID per file, so the ID doesn't tell two sessions apart. */
	#[DataProvider('betweenSessions')]
	public function testTheNextSessionHasNotSavedYet(\Closure $end, string $nextId): void {
		$this->locks->lock(self::FILE_ID, 'a');
		$this->locks->rememberSave(self::FILE_ID, 'a', '1700000000-100-7');

		$end($this);
		$this->assertNull($this->locks->lastSave(self::FILE_ID, 'a'), 'the session is over');
		$this->assertNull($this->locks->lock(self::FILE_ID, $nextId));

		$this->assertNull($this->locks->lastSave(self::FILE_ID, $nextId));
	}

	public function testALockReplacedByAnotherHasNoLastSave(): void {
		$this->locks->lock(self::FILE_ID, 'a');
		$this->locks->rememberSave(self::FILE_ID, 'a', '1700000000-100-7');

		$this->assertNull($this->locks->relock(self::FILE_ID, 'a', 'b'));

		$this->assertNull($this->locks->lastSave(self::FILE_ID, 'b'));
	}

	/** A slow save that ends after its session, say. */
	public function testASaveIsNotRememberedForSomeoneElsesLock(): void {
		$this->locks->lock(self::FILE_ID, 'b');

		$this->locks->rememberSave(self::FILE_ID, 'a', '1700000000-100-7');

		$this->assertNull($this->locks->lastSave(self::FILE_ID, 'b'));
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
