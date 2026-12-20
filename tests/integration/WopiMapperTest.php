<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Tests\Integration;

use OCA\Office\Db\Wopi;
use OCA\Office\Db\WopiMapper;
use OCA\Office\Exception\UnknownTokenException;
use OCA\Office\Service\IssuedToken;
use OCA\Office\Service\WopiTokenIssuer;
use OCA\Office\Wopi\Rights;
use OCA\Office\Wopi\WopiRight;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\Server;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * How a session is stored and found again, against the real database.
 */
final class WopiMapperTest extends TestCase {
	private const int FILE_ID = 2_000_000_101;

	private WopiMapper $sessions;

	protected function setUp(): void {
		$this->sessions = Server::get(WopiMapper::class);
		$this->deleteRows();
	}

	protected function tearDown(): void {
		$this->deleteRows();
	}

	public function testTheAccessTokenIsStoredOnlyAsItsHash(): void {
		$issued = $this->forUser(WopiTokenIssuer::ceiling(canWrite: true, hideDownload: false, throughLink: false));

		$row = $this->row($issued);

		$this->assertSame(hash('sha256', $issued->token()), $row['token_hash']);
		foreach ($row as $column => $value) {
			$this->assertNotSame($issued->token(), (string)$value, "column $column holds the access token");
		}
	}

	/** A copy's session ends with the one that saved it; it is never longer than a fresh session. */
	public function testASessionEndsNoLaterThanTheOneItIsBoundBy(): void {
		$ceiling = WopiTokenIssuer::ceiling(canWrite: true, hideDownload: false, throughLink: false);
		$soon = time() + 60;

		$fresh = (int)$this->row($this->forUser($ceiling))['expiry'];
		$bound = (int)$this->row($this->forUser($ceiling, expiresBy: $soon))['expiry'];
		$boundLate = (int)$this->row($this->forUser($ceiling, expiresBy: $soon + 365 * 86400))['expiry'];

		$this->assertSame($soon, $bound);
		$this->assertGreaterThan($soon, $fresh);
		$this->assertLessThanOrEqual($fresh + 5, $boundLate, 'no longer than a fresh session');
	}

	public function testTheTokenFindsItsSession(): void {
		$issued = $this->forShareLink();

		$this->assertSame($issued->session->getId(), $this->sessions->getWopiForToken($issued->token())->getId());
	}

	public function testTheStoredHashIsNotAToken(): void {
		$issued = $this->forUser(WopiTokenIssuer::ceiling(canWrite: true, hideDownload: false, throughLink: false));

		$this->expectException(UnknownTokenException::class);
		$this->sessions->getWopiForToken($this->row($issued)['token_hash']);
	}

	public function testWhatASessionMayDoIsStoredAsIssued(): void {
		$issued = $this->forUser(WopiTokenIssuer::ceiling(canWrite: false, hideDownload: false, throughLink: false));

		$row = $this->row($issued);

		$this->assertSame('user', $row['principal']);
		$this->assertSame('Read,Download,Print,Copy,Export,WriteRelative', $row['rights_ceiling']);
		$this->assertSame('default', $row['connection_id']);
		$this->assertNull($row['link_password_fp']);
		$link = $this->row($this->forShareLink());
		$this->assertSame('link', $link['principal']);
		$this->assertSame(hash('sha256', 'stored-password-hash'), $link['link_password_fp']);
	}

	/** @return array<string, array{bool, ?string}> */
	public static function principalsThatContradictTheRow(): array {
		return [
			'user session with none' => [false, null],
			'link session with none' => [true, null],
			'user session claiming a link' => [false, Wopi::PRINCIPAL_LINK],
			'link session claiming a user' => [true, Wopi::PRINCIPAL_USER],
			'neither' => [false, 'admin'],
		];
	}

	/** A row that doesn't say consistently who opened it opens no session. */
	#[DataProvider('principalsThatContradictTheRow')]
	public function testASessionThatContradictsItsPrincipalIsUnknown(bool $throughLink, ?string $principal): void {
		$issued = $throughLink ? $this->forShareLink() : $this->forUser(WopiTokenIssuer::ceiling(canWrite: true, hideDownload: false, throughLink: false));
		$this->sessions->getWopiForToken($issued->token());
		$this->setPrincipal($issued, $principal);

		$this->expectException(UnknownTokenException::class);
		$this->sessions->getWopiForToken($issued->token());
	}

	private function forUser(Rights $ceiling, ?int $expiresBy = null): IssuedToken {
		return $this->sessions->generateFileToken(
			fileId: self::FILE_ID,
			ownerUid: 'owner',
			editorUid: 'owner',
			version: '1',
			ceiling: $ceiling,
			serverHost: 'http://nc.local/',
			expiresBy: $expiresBy,
		);
	}

	private function forShareLink(): IssuedToken {
		return $this->sessions->generateGuestToken(
			fileId: self::FILE_ID,
			ownerUid: 'owner',
			shareToken: 'share-token',
			editorUid: null,
			guestDisplayname: 'Guest',
			version: '1',
			ceiling: Rights::of(WopiRight::Read),
			serverHost: 'http://nc.local/',
			linkPasswordFp: Wopi::linkPasswordFingerprint('stored-password-hash'),
		);
	}

	/** @return array<string, mixed> */
	private function row(IssuedToken $issued): array {
		$qb = Server::get(IDBConnection::class)->getQueryBuilder();
		$result = $qb->select('*')
			->from('office_wopi')
			->where($qb->expr()->eq('id', $qb->createNamedParameter($issued->session->getId(), IQueryBuilder::PARAM_INT)))
			->executeQuery();
		$row = $result->fetch();
		$result->closeCursor();
		$this->assertIsArray($row);
		return $row;
	}

	private function setPrincipal(IssuedToken $issued, ?string $principal): void {
		$qb = Server::get(IDBConnection::class)->getQueryBuilder();
		$qb->update('office_wopi')
			->set('principal', $qb->createNamedParameter($principal))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($issued->session->getId(), IQueryBuilder::PARAM_INT)))
			->executeStatement();
	}

	private function deleteRows(): void {
		$qb = Server::get(IDBConnection::class)->getQueryBuilder();
		$qb->delete('office_wopi')
			->where($qb->expr()->eq('fileid', $qb->createNamedParameter(self::FILE_ID, IQueryBuilder::PARAM_INT)))
			->executeStatement();
	}
}
