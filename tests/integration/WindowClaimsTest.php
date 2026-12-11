<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Tests\Integration;

use OCA\Office\Db\WindowClaims;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\Server;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Against the real database. Each test uses windows of its own, removed afterwards.
 */
final class WindowClaimsTest extends TestCase {
	use ConnectionInterleaving;

	private int $now = 1793016000;
	/** @var list<string> */
	private array $names = [];

	protected function tearDown(): void {
		$this->closeConnections();
		$qb = Server::get(IDBConnection::class)->getQueryBuilder();
		$qb->delete('office_claims')
			->where($qb->expr()->in('name', $qb->createNamedParameter($this->names, IQueryBuilder::PARAM_STR_ARRAY)))
			->executeStatement();
		parent::tearDown();
	}

	public function testAWindowIsClaimedOnceUntilItEnds(): void {
		$name = $this->newName();
		$claims = $this->claims(Server::get(IDBConnection::class));

		$this->assertTrue($claims->claim($name, 300), 'first claim');
		$this->assertFalse($claims->claim($name, 300), 'claimed again at once');
		$this->now += 299;
		$this->assertFalse($claims->claim($name, 300), 'claimed again just before the window ends');
		$this->now += 1;
		$this->assertTrue($claims->claim($name, 300), 'claimed again once the window ended');
		$this->assertFalse($claims->claim($name, 300), 'the new window holds');
	}

	public function testAClaimFromAClockFarAheadIsTakenOver(): void {
		$name = $this->newName();
		$claims = $this->claims(Server::get(IDBConnection::class));
		$now = $this->now;

		$this->now = $now + 10 * 365 * 86400;
		$this->assertTrue($claims->claim($name, 300), 'claimed by a server whose clock is years ahead');
		$this->now = $now;
		$this->assertTrue($claims->claim($name, 300), 'taken over at the right time');
		$this->assertFalse($claims->claim($name, 300), 'the new window holds');
	}

	/** @return array<string, array{int}> */
	public static function clockDifferences(): array {
		return [
			'one second' => [1],
			'a whole window' => [300],
		];
	}

	#[DataProvider('clockDifferences')]
	public function testAClaimFromAClockSlightlyAheadHolds(int $ahead): void {
		$name = $this->newName();
		$claims = $this->claims(Server::get(IDBConnection::class));
		$now = $this->now;

		$this->now = $now + $ahead;
		$this->assertTrue($claims->claim($name, 300), "claimed by a server whose clock is {$ahead} s ahead");
		$this->now = $now;
		$this->assertFalse($claims->claim($name, 300), 'still held for a server whose clock is behind');
	}

	public function testWindowsWithDifferentNamesAreIndependent(): void {
		$claims = $this->claims(Server::get(IDBConnection::class));

		$this->assertTrue($claims->claim($this->newName(), 300));
		$this->assertTrue($claims->claim($this->newName(), 300));
	}

	/**
	 * Whether the window was claimed before and has ended, and after how many of A's queries
	 * B runs.
	 *
	 * @return array<string, array{bool, int}>
	 */
	public static function startingStates(): array {
		return [
			'never claimed' => [false, 1],
			'never claimed, B after two of A\'s queries' => [false, 2],
			// Over an ended claim A wins with its first statement and makes no second query.
			'an ended claim' => [true, 1],
		];
	}

	/**
	 * Two requests claim the same window at once, each at its own web server.
	 */
	#[DataProvider('startingStates')]
	public function testTwoRequestsClaimingAtOnceHaveOneWinner(bool $endedClaim, int $afterQueries): void {
		$name = $this->newName();
		if ($endedClaim) {
			$this->assertTrue($this->claims(Server::get(IDBConnection::class))->claim($name, 300));
			$this->now += 300;
		}

		$wonB = null;
		$claimB = function () use (&$wonB, $name): void {
			$wonB = $this->claims($this->newConnection())->claim($name, 300);
		};
		$wonA = $this->claims($this->appConnectionThen($claimB, $afterQueries))->claim($name, 300);

		$this->assertIsBool($wonB, "request B didn't run: request A made too few queries");
		$this->assertSame(1, (int)$wonA + (int)$wonB, sprintf('exactly one request claims the window (A: %s, B: %s)', var_export($wonA, true), var_export($wonB, true)));
		$this->assertFalse($this->claims(Server::get(IDBConnection::class))->claim($name, 300), 'the window holds afterwards');
	}

	private function claims(IDBConnection $db): WindowClaims {
		$time = $this->createMock(ITimeFactory::class);
		$time->method('getTime')->willReturnCallback(fn (): int => $this->now);

		return new WindowClaims($db, $time);
	}

	private function newName(): string {
		$name = 'test-' . bin2hex(random_bytes(6));
		$this->names[] = $name;
		return $name;
	}
}
