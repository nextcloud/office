<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Db;

use OCA\Office\Exception\ExpiredTokenException;
use OCA\Office\Exception\UnknownTokenException;
use OCA\Office\Service\IssuedToken;
use OCA\Office\Wopi\Rights;
use OCP\AppFramework\Db\QBMapper;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\Security\ISecureRandom;
use Psr\Log\LoggerInterface;

/** @template-extends QBMapper<Wopi> */
class WopiMapper extends QBMapper {
	use RowsByFileId;

	private const int TOKEN_TTL = 36000; // 10 hours

	public function __construct(
		IDBConnection $db,
		private ISecureRandom $random,
		private LoggerInterface $logger,
		private ITimeFactory $timeFactory,
	) {
		parent::__construct($db, 'office_wopi', Wopi::class);
	}

	/**
	 * Store a session for an authenticated user and return it with its access token.
	 * Only the token's hash is stored.
	 */
	public function generateFileToken(
		int $fileId,
		string $ownerUid,
		string $editorUid,
		string $version,
		Rights $ceiling,
		string $serverHost,
		?int $expiresBy = null,
	): IssuedToken {
		$token = $this->newToken();

		$wopi = $this->insert(Wopi::fromParams([
			'fileid' => $fileId,
			'ownerUid' => $ownerUid,
			'editorUid' => $editorUid,
			'version' => $version,
			'principal' => Wopi::PRINCIPAL_USER,
			'rightsCeiling' => $ceiling->names(),
			'serverHost' => $serverHost,
			'tokenHash' => self::hash($token),
			'expiry' => $expiresBy === null ? $this->newExpiry() : min($expiresBy, $this->newExpiry()),
		]));

		return new IssuedToken($wopi, $token);
	}

	/**
	 * Store a share-link session, bound to the share, and return it with its access token.
	 * $editorUid is the logged-in visitor, or null for an anonymous guest. Only the token's hash is stored.
	 */
	public function generateGuestToken(
		int $fileId,
		string $ownerUid,
		#[\SensitiveParameter]
		string $shareToken,
		?string $editorUid,
		string $guestDisplayname,
		string $version,
		Rights $ceiling,
		string $serverHost,
		string $linkPasswordFp,
	): IssuedToken {
		$token = $this->newToken();

		$wopi = $this->insert(Wopi::fromParams([
			'fileid' => $fileId,
			'ownerUid' => $ownerUid,
			'editorUid' => $editorUid,
			'guestDisplayname' => $guestDisplayname,
			'shareToken' => $shareToken,
			'version' => $version,
			'principal' => Wopi::PRINCIPAL_LINK,
			'rightsCeiling' => $ceiling->names(),
			'linkPasswordFp' => $linkPasswordFp,
			'serverHost' => $serverHost,
			'tokenHash' => self::hash($token),
			'expiry' => $this->newExpiry(),
		]));

		return new IssuedToken($wopi, $token);
	}

	/**
	 * Look up and validate a WOPI token.
	 *
	 * @throws UnknownTokenException
	 * @throws ExpiredTokenException
	 */
	public function getWopiForToken(
		#[\SensitiveParameter]
		string $token,
	): Wopi {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from('office_wopi')
			->where($qb->expr()->eq('token_hash', $qb->createNamedParameter(self::hash($token))));

		$result = $qb->executeQuery();
		$row = $result->fetch();
		$result->closeCursor();

		if ($row === false) {
			throw new UnknownTokenException('Could not find token.');
		}

		// Only identifiers: the row also holds the share token, a credential.
		$this->logger->debug('Loaded WOPI token record {id} for file {fileId}.', ['id' => $row['id'] ?? null, 'fileId' => $row['fileid'] ?? null]);

		$wopi = Wopi::fromRow($row);

		if (!$wopi->hasValidPrincipal()) {
			throw new UnknownTokenException('The token\'s session does not say consistently who opened it.');
		}
		if ($wopi->isExpired()) {
			throw new ExpiredTokenException('Provided token is expired.');
		}

		return $wopi;
	}

	/**
	 * Return IDs of tokens that expired more than 60 seconds ago, for cleanup jobs.
	 *
	 * @return int[]
	 */
	public function getExpiredTokenIds(?int $limit = null, ?int $offset = null): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('id')
			->from('office_wopi')
			->where($qb->expr()->lt('expiry', $qb->createNamedParameter(time() - 60, IQueryBuilder::PARAM_INT)))
			->setFirstResult($offset ?? 0)
			->setMaxResults($limit);

		return array_map('intval', array_column($qb->executeQuery()->fetchAll(), 'id'));
	}

	/**
	 * Delete WOPI rows by their primary-key IDs.
	 *
	 * @param int[] $ids
	 */
	public function deleteByIds(array $ids): void {
		if (empty($ids)) {
			return;
		}
		$qb = $this->db->getQueryBuilder();
		$qb->delete('office_wopi')
			->where($qb->expr()->in('id', $qb->createNamedParameter($ids, IQueryBuilder::PARAM_INT_ARRAY)));
		$qb->executeStatement();
	}

	/**
	 * Delete the tokens of the sessions opened through this share link.
	 */
	public function deleteByShareToken(
		#[\SensitiveParameter]
		string $shareToken,
	): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete('office_wopi')
			->where($qb->expr()->eq('share_token', $qb->createNamedParameter($shareToken)));
		$qb->executeStatement();
	}

	/**
	 * Delete the tokens where $uid is the editor or the file's owner.
	 */
	public function deleteByUser(string $uid): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete('office_wopi')
			->where($qb->expr()->orX(
				$qb->expr()->eq('editor_uid', $qb->createNamedParameter($uid)),
				$qb->expr()->eq('owner_uid', $qb->createNamedParameter($uid)),
			));
		$qb->executeStatement();
	}

	/** 32 characters of [A-Za-z0-9]: about 190 bits, so a plain SHA-256 is enough to store it. */
	private function newToken(): string {
		return $this->random->generate(32, ISecureRandom::CHAR_LOWER . ISecureRandom::CHAR_UPPER . ISecureRandom::CHAR_DIGITS);
	}

	/** What is stored for, and looked up by, an access token. */
	public static function hash(
		#[\SensitiveParameter]
		string $token,
	): string {
		return hash('sha256', $token);
	}

	private function newExpiry(): int {
		return $this->timeFactory->getTime() + self::TOKEN_TTL;
	}
}
