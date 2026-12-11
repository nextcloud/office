<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Tests\Integration;

use OC\DB\ArrayResult;
use OC\DB\Connection;
use OC\DB\ConnectionAdapter;
use OC\DB\ConnectionFactory;
use OC\DB\QueryBuilder\QueryBuilder;
use OC\SystemConfig;
use OCA\Office\Controller\WopiController;
use OCA\Office\Db\WopiLockMapper;
use OCA\Office\Db\WopiMapper;
use OCA\Office\Service\WopiAccessResolver;
use OCA\Office\Service\WopiUserScope;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Response;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\IResult;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\Files\Lock\ILockManager;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\IRequest;
use OCP\IUserManager;
use OCP\Server;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\LoggerInterface;

/**
 * Two lock requests for one file arriving at the same moment, each at its own web server, with
 * one shared database. Reproduced on one server and without timing: request B runs whole, on a
 * second database connection, right after one of request A's queries on the lock table, and then
 * A carries on. The outcome must be one a single server could give with the requests one after
 * the other.
 */
final class WopiLockRaceTest extends IntegrationTestCase {
	/** @var list<Connection> */
	private array $connections = [];
	/** @var list<int> */
	private array $fileIds = [];

	protected function tearDown(): void {
		foreach ($this->connections as $connection) {
			$connection->close();
		}
		$qb = Server::get(IDBConnection::class)->getQueryBuilder();
		$qb->delete('office_wopi_locks')
			->where($qb->expr()->in('fileid', $qb->createNamedParameter($this->fileIds, IQueryBuilder::PARAM_INT_ARRAY)))
			->executeStatement();
		parent::tearDown();
	}

	/**
	 * The starting lock row, and after how many of A's queries B runs.
	 *
	 * @return array<string, array{bool, int}>
	 */
	public static function startingStates(): array {
		return [
			'no lock on the file' => [false, 1],
			'an expired lock on the file' => [true, 1],
			'no lock on the file, B after two of A\'s queries' => [false, 2],
		];
	}

	#[DataProvider('startingStates')]
	public function testTwoEditorsLockingAtOnceHaveOneWinner(bool $expiredLock, int $afterQueries): void {
		$fileId = $this->newFile();
		if ($expiredLock) {
			$this->insertLock($fileId, 'abandoned-lock', time() - 60);
		}

		[$responseA, $responseB] = $this->interleave(
			$fileId,
			['X-WOPI-Override' => 'LOCK', 'X-WOPI-Lock' => 'lock-a'],
			['X-WOPI-Override' => 'LOCK', 'X-WOPI-Lock' => 'lock-b'],
			$afterQueries,
		);

		$statuses = [$responseA->getStatus(), $responseB->getStatus()];
		sort($statuses);
		$this->assertSame([Http::STATUS_OK, Http::STATUS_CONFLICT], $statuses, 'exactly one editor gets the lock');
		[$winner, $loser] = $responseA->getStatus() === Http::STATUS_OK ? ['lock-a', $responseB] : ['lock-b', $responseA];
		$this->assertSame($winner, $loser->getHeaders()['X-WOPI-Lock'] ?? null, 'the other editor is told who holds the lock');
		$this->assertSame($winner, $this->lockOfRecord($fileId), "the stored lock is the winner's");
	}

	/** @return array<string, array{string}> */
	public static function refreshes(): array {
		return [
			'REFRESH_LOCK' => ['REFRESH_LOCK'],
			'LOCK with the lock already held' => ['LOCK'],
		];
	}

	/**
	 * An editor closing the document unlocks while its periodic refresh is still in flight on
	 * another server: both succeed, and the file must end up unlocked.
	 */
	#[DataProvider('refreshes')]
	public function testUnlockDuringARefreshLeavesTheFileUnlocked(string $refresh): void {
		$fileId = $this->newFile();
		$this->insertLock($fileId, 'lock-a', time() + 600);

		[$responseA, $responseB] = $this->interleave(
			$fileId,
			['X-WOPI-Override' => $refresh, 'X-WOPI-Lock' => 'lock-a'],
			['X-WOPI-Override' => 'UNLOCK', 'X-WOPI-Lock' => 'lock-a'],
		);

		$this->assertSame(Http::STATUS_OK, $responseA->getStatus(), $refresh);
		$this->assertSame(Http::STATUS_OK, $responseB->getStatus(), 'UNLOCK');
		$this->assertNull($this->lockOfRecord($fileId), 'the unlock came last, so no lock is left');
	}

	private function newFile(): int {
		$fileId = $this->createTestFile('lock-race-' . bin2hex(random_bytes(4)) . '.odt')->getId();
		$this->fileIds[] = $fileId;
		return $fileId;
	}

	/**
	 * Send request A with request B run inside it, after A's first query on the lock table or
	 * after $afterQueries of them, each request with its own token.
	 *
	 * @param array<string, string> $headersA
	 * @param array<string, string> $headersB
	 * @return array{Response, Response}
	 */
	private function interleave(int $fileId, array $headersA, array $headersB, int $afterQueries = 1): array {
		$file = static::$userFolder->getFirstNodeById($fileId);
		$this->assertInstanceOf(\OCP\Files\File::class, $file);
		$tokenA = $this->generateToken($file)->getToken();
		$tokenB = $this->generateToken($file)->getToken();

		$responseB = null;
		$sendB = function () use (&$responseB, $fileId, $tokenB, $headersB): void {
			$responseB = $this->send($this->newConnection(), $fileId, $tokenB, $headersB);
		};
		$responseA = $this->send($this->appConnectionThen($sendB, $afterQueries), $fileId, $tokenA, $headersA);

		$this->assertInstanceOf(Response::class, $responseB, "request B didn't run: request A made no query on the lock table");
		return [$responseA, $responseB];
	}

	/** @param array<string, string> $headers */
	private function send(IDBConnection $connection, int $fileId, string $token, array $headers): Response {
		$request = $this->createMock(IRequest::class);
		$request->method('getParam')->willReturnCallback(static fn (string $name): ?string => $name === 'access_token' ? $token : null);
		$request->method('getHeader')->willReturnCallback(static fn (string $name): string => $headers[$name] ?? '');
		$controller = new WopiController(
			'office',
			$request,
			Server::get(WopiAccessResolver::class),
			Server::get(WopiMapper::class),
			new WopiLockMapper($connection, Server::get(ITimeFactory::class)),
			Server::get(IUserManager::class),
			Server::get(ILockManager::class),
			Server::get(LoggerInterface::class),
			Server::get(WopiUserScope::class),
		);

		return $controller->executeOperation($fileId);
	}

	/** A connection of its own, as another web server has. */
	private function newConnection(): IDBConnection {
		$factory = Server::get(ConnectionFactory::class);
		$connection = $factory->getConnection(Server::get(IConfig::class)->getSystemValueString('dbtype', 'sqlite'), []);
		$this->connections[] = $connection;
		return new ConnectionAdapter($connection);
	}

	/**
	 * The app's connection, running $between once, right after the $afterQueries-th query made
	 * through it (a read's rows are fetched first, so nothing is left open while $between runs).
	 */
	private function appConnectionThen(callable $between, int $afterQueries): IDBConnection {
		$app = Server::get(IDBConnection::class);
		$this->assertInstanceOf(ConnectionAdapter::class, $app);

		return new class($app->getInner(), $between, $afterQueries) extends ConnectionAdapter {
			/** @var callable|null */
			private $between;

			public function __construct(
				Connection $inner,
				callable $between,
				private int $queriesLeft,
			) {
				parent::__construct($inner);
				$this->between = $between;
			}

			#[\Override]
			public function getQueryBuilder(): IQueryBuilder {
				// The server's own builder would run its queries on an adapter of its own, past this one.
				return new QueryBuilder($this, Server::get(SystemConfig::class), Server::get(LoggerInterface::class));
			}

			#[\Override]
			public function executeQuery(string $sql, array $params = [], $types = []): IResult {
				$rows = parent::executeQuery($sql, $params, $types)->fetchAll();
				$this->runBetween();
				return new ArrayResult($rows);
			}

			#[\Override]
			public function executeStatement($sql, array $params = [], array $types = []): int {
				$affected = parent::executeStatement($sql, $params, $types);
				$this->runBetween();
				return $affected;
			}

			private function runBetween(): void {
				if (--$this->queriesLeft > 0) {
					return;
				}
				$between = $this->between;
				$this->between = null;
				if ($between !== null) {
					$between();
				}
			}
		};
	}

	private function insertLock(int $fileId, string $lockId, int $expiry): void {
		$qb = Server::get(IDBConnection::class)->getQueryBuilder();
		$qb->insert('office_wopi_locks')
			->values([
				'fileid' => $qb->createNamedParameter($fileId, IQueryBuilder::PARAM_INT),
				'lock_id' => $qb->createNamedParameter($lockId),
				'expiry' => $qb->createNamedParameter($expiry, IQueryBuilder::PARAM_INT),
			])
			->executeStatement();
	}

	/** The stored lock ID, expired or not, or null without a row. */
	private function lockOfRecord(int $fileId): ?string {
		$qb = Server::get(IDBConnection::class)->getQueryBuilder();
		$qb->select('lock_id')
			->from('office_wopi_locks')
			->where($qb->expr()->eq('fileid', $qb->createNamedParameter($fileId, IQueryBuilder::PARAM_INT)));
		$lockId = $qb->executeQuery()->fetchOne();
		return $lockId === false ? null : (string)$lockId;
	}
}
