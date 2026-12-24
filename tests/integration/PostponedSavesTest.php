<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Tests\Integration;

use OCA\Office\Db\PostponedSaves;
use OCA\Office\Db\WindowClaims;
use OCP\IDBConnection;
use OCP\Server;
use PHPUnit\Framework\TestCase;

/** Against the real database, in a time far ahead of the other tests' rows. */
final class PostponedSavesTest extends TestCase {
	private const int FILE = 2_000_000_200;
	private const int NOW = 4_000_000_000;

	private PostponedSaves $saves;

	protected function setUp(): void {
		$this->saves = Server::get(PostponedSaves::class);
	}

	protected function tearDown(): void {
		$this->saves->deleteByFileIds([self::FILE, self::FILE + 1]);
		$qb = Server::get(IDBConnection::class)->getQueryBuilder();
		$qb->delete('office_claims')
			->where($qb->expr()->eq('name', $qb->createNamedParameter('postponedXsave')))
			->executeStatement();
		parent::tearDown();
	}

	public function testTheLastRefusalOfAFileCounts(): void {
		$this->saves->add(self::FILE, self::NOW);
		$this->saves->add(self::FILE, self::NOW + 30);
		$this->assertSame(self::NOW + 30, $this->saves->lastAt());

		$this->saves->add(self::FILE, self::NOW + 10);
		$this->assertSame(self::NOW + 30, $this->saves->lastAt(), 'a slower server\'s earlier one');
	}

	public function testOnlyALaterSaveOfTheSameFileSettlesIt(): void {
		$this->saves->add(self::FILE, self::NOW);

		$this->saves->settle(self::FILE + 1, self::NOW + 10);
		$this->assertSame(self::NOW, $this->saves->lastAt(), 'another file');
		$this->saves->settle(self::FILE, self::NOW);
		$this->assertSame(self::NOW, $this->saves->lastAt(), 'a save that was already there when the other was refused');
		$this->saves->settle(self::FILE, self::NOW + 1);
		$this->assertNotSame(self::NOW, $this->saves->lastAt());
	}

	public function testOneFilesSaveDoesNotHideAnothers(): void {
		$this->saves->add(self::FILE, self::NOW);
		$this->saves->add(self::FILE + 1, self::NOW + 5);

		$this->saves->settle(self::FILE + 1, self::NOW + 10);

		$this->assertSame(self::NOW, $this->saves->lastAt());
	}

	public function testExpiredOnesAreForgottenAndTheWindowsInTheSameTableStay(): void {
		$claims = Server::get(WindowClaims::class);
		$this->assertTrue($claims->claim('postponedXsave', 300));
		$this->saves->add(self::FILE, self::NOW);

		$this->saves->forgetExpired(self::NOW + PostponedSaves::KEPT);
		$this->assertSame(self::NOW, $this->saves->lastAt(), 'a day old');
		$this->saves->forgetExpired(self::NOW + PostponedSaves::KEPT + 1);
		$this->assertNotSame(self::NOW, $this->saves->lastAt());
		$this->assertFalse($claims->claim('postponedXsave', 300), 'the window is still claimed');
	}
}
