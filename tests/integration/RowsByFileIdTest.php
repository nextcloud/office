<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Tests\Integration;

use OCA\Office\Db\WopiLockMapper;
use OCA\Office\Db\WopiMapper;
use OCA\Office\Service\WopiTokenIssuer;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\Server;
use PHPUnit\Framework\TestCase;

/**
 * Which files a folder or user delete looks at, on the real database: those with a live token or
 * lock, paged in file ID order. Expired rows are the cleanup job's.
 */
final class RowsByFileIdTest extends TestCase {
	private const int FIRST = 2_000_100_001;
	private const int LAST = 2_000_100_009;

	protected function setUp(): void {
		$this->deleteRows();
	}

	protected function tearDown(): void {
		$this->deleteRows();
	}

	public function testListsTheFilesWithLiveTokensOnce(): void {
		$this->token(self::FIRST, time() + 600);
		$this->token(self::FIRST + 1, time() - 1);
		$this->token(self::FIRST + 2, time() + 600);
		$this->token(self::FIRST + 2, time() + 600);
		$this->token(self::FIRST + 3, time() + 600);
		$this->token(self::FIRST + 3, time() - 1);

		$this->assertSame([self::FIRST, self::FIRST + 2, self::FIRST + 3], $this->ours(Server::get(WopiMapper::class)->getLiveFileIdsAfter(self::FIRST - 1, 1000)));
	}

	public function testCountsATokenWithoutAnExpiryAsLive(): void {
		$this->token(self::FIRST, null);

		$this->assertSame([self::FIRST], $this->ours(Server::get(WopiMapper::class)->getLiveFileIdsAfter(self::FIRST - 1, 1000)));
	}

	public function testListsTheFilesWithLiveLocks(): void {
		$this->lock(self::FIRST, time() + 600);
		$this->lock(self::FIRST + 1, time() - 1);
		$this->lock(self::FIRST + 2, time() + 600);

		$this->assertSame([self::FIRST, self::FIRST + 2], $this->ours(Server::get(WopiLockMapper::class)->getLiveFileIdsAfter(self::FIRST - 1, 1000)));
	}

	public function testPagesInFileIdOrder(): void {
		$this->token(self::FIRST + 2, time() + 600);
		$this->token(self::FIRST, time() + 600);
		$this->token(self::FIRST + 1, time() + 600);
		$mapper = Server::get(WopiMapper::class);

		$this->assertSame([self::FIRST, self::FIRST + 1], $mapper->getLiveFileIdsAfter(self::FIRST - 1, 2));
		$this->assertSame([self::FIRST + 2], $this->ours($mapper->getLiveFileIdsAfter(self::FIRST + 1, 2)));
	}

	/**
	 * @param int[] $fileIds
	 * @return int[] those in this test's range
	 */
	private function ours(array $fileIds): array {
		return array_values(array_filter($fileIds, static fn (int $id): bool => $id >= self::FIRST && $id <= self::LAST));
	}

	private function token(int $fileId, ?int $expiry): void {
		$issued = Server::get(WopiMapper::class)->generateFileToken($fileId, 'rows-owner', 'rows-editor', '1', WopiTokenIssuer::ceiling(canWrite: false, hideDownload: false, throughLink: false), 'http://localhost');
		$qb = Server::get(IDBConnection::class)->getQueryBuilder();
		$qb->update('office_wopi')
			->set('expiry', $qb->createNamedParameter($expiry, $expiry === null ? IQueryBuilder::PARAM_NULL : IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($issued->session->getId(), IQueryBuilder::PARAM_INT)))
			->executeStatement();
	}

	private function lock(int $fileId, int $expiry): void {
		$qb = Server::get(IDBConnection::class)->getQueryBuilder();
		$qb->insert('office_wopi_locks')
			->values([
				'fileid' => $qb->createNamedParameter($fileId, IQueryBuilder::PARAM_INT),
				'lock_id' => $qb->createNamedParameter('rows-lock'),
				'expiry' => $qb->createNamedParameter($expiry, IQueryBuilder::PARAM_INT),
			])
			->executeStatement();
	}

	private function deleteRows(): void {
		foreach (['office_wopi', 'office_wopi_locks'] as $table) {
			$qb = Server::get(IDBConnection::class)->getQueryBuilder();
			$qb->delete($table)
				->where($qb->expr()->gte('fileid', $qb->createNamedParameter(self::FIRST, IQueryBuilder::PARAM_INT)))
				->andWhere($qb->expr()->lte('fileid', $qb->createNamedParameter(self::LAST, IQueryBuilder::PARAM_INT)))
				->executeStatement();
		}
	}
}
