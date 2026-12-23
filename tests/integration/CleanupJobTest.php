<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * Token expiry behavior and CleanupJob, invoked directly (not through cron/
 * IJobList::start(), which would depend on this job's last-run timestamp in
 * the live job table - reflection on the protected run() method is the
 * direct, deterministic way to exercise it, per the plan).
 */

namespace OCA\Office\Tests\Integration;

use OCA\Office\BackgroundJob\CleanupJob;
use OCA\Office\BackgroundJob\ReleaseExpiredLocksJob;
use OCA\Office\BackgroundJob\RetryStuckLocksJob;
use OCA\Office\Db\PostponedSaves;
use OCA\Office\Db\WopiLockMapper;
use OCA\Office\Db\WopiMapper;
use OCA\Office\Exception\UnknownTokenException;
use OCA\Office\Service\ExpiredLocks;
use OCA\Office\Service\FilesLockMirror;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJobList;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IAppConfig;
use OCP\IDBConnection;
use OCP\Server;

class CleanupJobTest extends IntegrationTestCase {
	private function runCleanupJob(): void {
		$this->runJob(Server::get(CleanupJob::class));
		$this->runJob(Server::get(ReleaseExpiredLocksJob::class));
	}

	private function runJob(CleanupJob|ReleaseExpiredLocksJob $job): void {
		(new \ReflectionMethod($job, 'run'))->invoke($job, null);
	}

	public function testCheckFileInfoReturns401ForExpiredToken(): void {
		$file = $this->createTestFile('expired-token.docx');
		$wopiMapper = Server::get(WopiMapper::class);
		$issued = $this->generateToken($file);
		$issued->session->setExpiry(time() - 60);
		$wopiMapper->update($issued->session);

		$response = static::$http->get($this->wopiFilesUrl($file->getId(), $issued->token()));

		$this->assertSame(401, $response->getStatusCode());
	}

	public function testCleanupJobPurgesExpiredToken(): void {
		$file = $this->createTestFile('cleanup-token.docx');
		$wopiMapper = Server::get(WopiMapper::class);
		$issued = $this->generateToken($file);
		$issued->session->setExpiry(time() - 3700); // past getExpiredTokenIds()'s 60s grace window too
		$wopiMapper->update($issued->session);

		$this->runCleanupJob();

		$this->expectException(UnknownTokenException::class);
		$wopiMapper->getWopiForToken($issued->token());
	}

	public function testCleanupJobPurgesExpiredLock(): void {
		$file = $this->createTestFile('cleanup-lock.docx');
		$wopiLockMapper = Server::get(WopiLockMapper::class);
		$this->assertNull($wopiLockMapper->lock($file->getId(), 'expiring-lock'));
		$lock = $wopiLockMapper->findByFileId($file->getId());
		$this->assertNotNull($lock);
		$lock->setExpiry(time() - 60);
		$wopiLockMapper->update($lock);

		$this->runCleanupJob();

		$this->assertNull($wopiLockMapper->findByFileId($file->getId()));
	}

	public function testCleanupJobLeavesUnexpiredTokensAndLocksAlone(): void {
		$file = $this->createTestFile('cleanup-keep.docx');
		$wopiMapper = Server::get(WopiMapper::class);
		$wopiLockMapper = Server::get(WopiLockMapper::class);
		$issued = $this->generateToken($file);
		$this->assertNull($wopiLockMapper->lock($file->getId(), 'still-active'));

		$this->runCleanupJob();

		// Neither throws nor returns null - both survive.
		$survivingWopi = $wopiMapper->getWopiForToken($issued->token());
		$this->assertSame($file->getId(), $survivingWopi->getFileid());
		$this->assertNotNull($wopiLockMapper->findByFileId($file->getId()));
	}

	/**
	 * More expired rows than one batch holds, in batches of 2: one run of each job deletes them
	 * all, tokens and locks, and leaves live rows alone. Other tests share the tables, so this
	 * counts expired rows rather than looking for its own.
	 */
	public function testOneRunDeletesEveryExpiredRowBatchByBatch(): void {
		$start = time();
		$liveToken = $this->seedExpiredRows(7, 5);
		// Cutoffs at or before any the job can use, so every row counted is one it should delete.
		$this->assertGreaterThanOrEqual(7, $this->countWhereExpiryBefore('office_wopi', $start - 61));
		$this->assertGreaterThanOrEqual(5, $this->countWhereExpiryBefore('office_wopi_locks', $start - 1));

		$this->runJob($this->smallBatchJob());
		$this->runJob($this->smallBatchLockJob());

		$this->assertSame(0, $this->countWhereExpiryBefore('office_wopi', $start - 61));
		$this->assertSame(0, $this->countWhereExpiryBefore('office_wopi_locks', $start - 1));
		$this->assertSame(WopiMapper::hash($liveToken), Server::get(WopiMapper::class)->getWopiForToken($liveToken)->getTokenHash());
		$this->assertNotNull(Server::get(WopiLockMapper::class)->findByFileId(self::LOCK_FILE_IDS + 99));
	}

	/** With its time already spent, a run still deletes one batch of tokens, and no more. */
	public function testARunStopsWhenItsTimeBudgetIsSpent(): void {
		$this->seedExpiredRows(5, 0);
		// One cutoff past any the job can use, before and after, so the count includes whatever
		// it deletes; live rows expire far later.
		$cutoff = time() + 5;
		$tokensBefore = $this->countWhereExpiryBefore('office_wopi', $cutoff);

		$this->runJob($this->smallBatchJob(timeBudget: 0));

		$this->assertSame($tokensBefore - 2, $this->countWhereExpiryBefore('office_wopi', $cutoff));
	}

	private const int LOCK_FILE_IDS = 2_000_000_100;

	protected function tearDown(): void {
		$qb = Server::get(IDBConnection::class)->getQueryBuilder();
		$qb->delete('office_wopi_locks')
			->where($qb->expr()->gte('fileid', $qb->createNamedParameter(self::LOCK_FILE_IDS, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->lt('fileid', $qb->createNamedParameter(self::LOCK_FILE_IDS + 100, IQueryBuilder::PARAM_INT)))
			->executeStatement();
		parent::tearDown();
	}

	private function smallBatchJob(int $timeBudget = 15): CleanupJob {
		return new CleanupJob(
			Server::get(ITimeFactory::class),
			Server::get(WopiMapper::class),
			Server::get(PostponedSaves::class),
			batchSize: 2,
			timeBudget: $timeBudget,
		);
	}

	private function smallBatchLockJob(): ReleaseExpiredLocksJob {
		return new ReleaseExpiredLocksJob(
			Server::get(ITimeFactory::class),
			new ExpiredLocks(Server::get(WopiLockMapper::class), Server::get(FilesLockMirror::class), Server::get(ITimeFactory::class), Server::get(IAppConfig::class), batchSize: 2),
		);
	}

	/**
	 * Expired tokens on one file and expired locks on files that need not exist, plus one live
	 * token and one live lock.
	 *
	 * @return string the live token
	 */
	private function seedExpiredRows(int $tokens, int $locks): string {
		$file = $this->createTestFile('cleanup-batches-' . bin2hex(random_bytes(4)) . '.docx');
		$wopiMapper = Server::get(WopiMapper::class);
		for ($i = 0; $i < $tokens; $i++) {
			$issued = $this->generateToken($file);
			$issued->session->setExpiry(time() - 3700);
			$wopiMapper->update($issued->session);
		}
		for ($i = 0; $i < $locks; $i++) {
			$this->insertLock(self::LOCK_FILE_IDS + $i, time() - 60);
		}
		$this->insertLock(self::LOCK_FILE_IDS + 99, time() + 600);
		return $this->generateToken($file)->token();
	}

	private function insertLock(int $fileId, int $expiry): void {
		$qb = Server::get(IDBConnection::class)->getQueryBuilder();
		$qb->insert('office_wopi_locks')
			->values([
				'fileid' => $qb->createNamedParameter($fileId, IQueryBuilder::PARAM_INT),
				'lock_id' => $qb->createNamedParameter('cleanup-' . $fileId),
				'expiry' => $qb->createNamedParameter($expiry, IQueryBuilder::PARAM_INT),
			])
			->executeStatement();
	}

	private function countWhereExpiryBefore(string $table, int $time): int {
		$qb = Server::get(IDBConnection::class)->getQueryBuilder();
		$qb->select($qb->func()->count('*'))
			->from($table)
			->where($qb->expr()->lt('expiry', $qb->createNamedParameter($time, IQueryBuilder::PARAM_INT)));
		return (int)$qb->executeQuery()->fetchOne();
	}

	public function testCleanupJobIsRegisteredInJobList(): void {
		$jobList = Server::get(IJobList::class);

		$this->assertTrue($jobList->has(CleanupJob::class, null));
		$this->assertTrue($jobList->has(ReleaseExpiredLocksJob::class, null));
		$this->assertTrue($jobList->has(RetryStuckLocksJob::class, null));
	}
}
