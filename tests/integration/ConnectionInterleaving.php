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
use OCP\DB\IResult;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\Server;
use Psr\Log\LoggerInterface;

/**
 * Two requests at once, each at its own web server, with one shared database, reproduced on one
 * server and without timing: the second runs whole, on a connection of its own, right after one
 * of the first one's queries. Call closeConnections() in tearDown().
 */
trait ConnectionInterleaving {
	/** @var list<Connection> */
	private array $connections = [];

	private function closeConnections(): void {
		foreach ($this->connections as $connection) {
			$connection->close();
		}
		$this->connections = [];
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
	private function appConnectionThen(\Closure $between, int $afterQueries): IDBConnection {
		return $this->appConnectionWith([$afterQueries => $between]);
	}

	/**
	 * As appConnectionThen(), at several moments.
	 *
	 * @param array<int, \Closure(): void> $after what runs right after a query, by the query's number from 1
	 * @param array<int, \Closure(): void> $before the same, for right before it
	 */
	private function appConnectionWith(array $after, array $before = []): IDBConnection {
		$app = Server::get(IDBConnection::class);
		$this->assertInstanceOf(ConnectionAdapter::class, $app);

		return new class($app->getInner(), $after, $before) extends ConnectionAdapter {
			private int $queries = 0;

			/**
			 * @param array<int, \Closure(): void> $after
			 * @param array<int, \Closure(): void> $before
			 */
			public function __construct(
				Connection $inner,
				private array $after,
				private array $before,
			) {
				parent::__construct($inner);
			}

			#[\Override]
			public function getQueryBuilder(): IQueryBuilder {
				// The server's own builder would run its queries on an adapter of its own, past this one.
				return new QueryBuilder($this, Server::get(SystemConfig::class), Server::get(LoggerInterface::class));
			}

			#[\Override]
			public function executeQuery(string $sql, array $params = [], $types = []): IResult {
				$query = ++$this->queries;
				($this->before[$query] ?? null)?->__invoke();
				$rows = parent::executeQuery($sql, $params, $types)->fetchAll();
				($this->after[$query] ?? null)?->__invoke();
				return new ArrayResult($rows);
			}

			#[\Override]
			public function executeStatement($sql, array $params = [], array $types = []): int {
				$query = ++$this->queries;
				($this->before[$query] ?? null)?->__invoke();
				$affected = parent::executeStatement($sql, $params, $types);
				($this->after[$query] ?? null)?->__invoke();
				return $affected;
			}
		};
	}
}
