<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Db;

use OCA\Office\Wopi\Rights;
use OCP\AppFramework\Db\Entity;
use OCP\DB\Types;

/**
 * @method void setOwnerUid(string $uid)
 * @method string|null getOwnerUid()
 * @method void setEditorUid(?string $uid)
 * @method string|null getEditorUid()
 * @method void setGuestDisplayname(?string $name)
 * @method string|null getGuestDisplayname()
 * @method void setFileid(int $fileid)
 * @method int getFileid()
 * @method void setVersion(string $version)
 * @method string getVersion()
 * @method void setServerHost(string $host)
 * @method string getServerHost()
 * @method void setTokenHash(string $tokenHash)
 * @method string getTokenHash()
 * @method void setPrincipal(?string $principal)
 * @method string|null getPrincipal()
 * @method void setRightsCeiling(?string $rightsCeiling)
 * @method string|null getRightsCeiling()
 * @method void setConnectionId(string $connectionId)
 * @method string getConnectionId()
 * @method void setLinkPasswordFp(?string $linkPasswordFp)
 * @method string|null getLinkPasswordFp()
 * @method void setExpiry(int $expiry)
 * @method int getExpiry()
 * @method void setShareToken(?string $shareToken)
 * @method string|null getShareToken()
 */
final class Wopi extends Entity {
	public const int TOKEN_TYPE_USER = 0;
	public const int TOKEN_TYPE_GUEST = 1;

	/** Opened by a logged-in user on a file in their own folder. */
	public const string PRINCIPAL_USER = 'user';
	/** Opened through a share link; the share decides on every request. */
	public const string PRINCIPAL_LINK = 'link';

	/** @var string|null */
	protected $ownerUid;

	/** @var string|null */
	protected $editorUid;

	/** @var string|null */
	protected $guestDisplayname;

	/** @var int */
	protected $fileid;

	/** @var string */
	protected $version = '0';

	/** @var string */
	protected $serverHost;

	/** @var string lowercase hex SHA-256 of the access token */
	protected $tokenHash;

	/** @var string|null */
	protected $principal;

	/** @var string|null the rights the session was issued with, as Rights::names() wrote them */
	protected $rightsCeiling;

	/** @var string */
	protected $connectionId = 'default';

	/** @var string|null a link session's linkPasswordFingerprint() of its share's password when it opened */
	protected $linkPasswordFp;

	/** @var int|null */
	protected $expiry;

	/** @var string|null */
	protected $shareToken;

	public function __construct() {
		$this->addType('ownerUid', Types::STRING);
		$this->addType('editorUid', Types::STRING);
		$this->addType('guestDisplayname', Types::STRING);
		$this->addType('fileid', Types::INTEGER);
		$this->addType('version', Types::STRING);
		$this->addType('serverHost', Types::STRING);
		$this->addType('tokenHash', Types::STRING);
		$this->addType('principal', Types::STRING);
		$this->addType('rightsCeiling', Types::STRING);
		$this->addType('connectionId', Types::STRING);
		$this->addType('linkPasswordFp', Types::STRING);
		$this->addType('expiry', Types::INTEGER);
		$this->addType('shareToken', Types::STRING);
	}

	/**
	 * Opened through a share link: file access and rights come from the share,
	 * re-checked on every request, whether or not the visitor is logged in.
	 */
	public function isShareSession(): bool {
		return $this->shareToken !== null;
	}

	/**
	 * No Nextcloud user behind the session (an anonymous share-link visitor).
	 */
	public function isAnonymous(): bool {
		return $this->editorUid === null;
	}

	/**
	 * Whether the row says consistently who opened it: a link session names its share,
	 * a user session doesn't. Anything else is refused.
	 */
	public function hasValidPrincipal(): bool {
		return match ($this->principal) {
			self::PRINCIPAL_USER => $this->shareToken === null,
			self::PRINCIPAL_LINK => $this->shareToken !== null,
			default => false,
		};
	}

	/** The most the session may ever do, whatever today's permissions allow. */
	public function ceiling(): Rights {
		return Rights::fromNames($this->rightsCeiling);
	}

	/**
	 * What a link session keeps of its share's password: a SHA-256 of the share's stored
	 * password hash, or of '' for a link without one. Never the password itself.
	 */
	public static function linkPasswordFingerprint(
		#[\SensitiveParameter]
		?string $sharePassword,
	): string {
		return hash('sha256', $sharePassword ?? '');
	}

	/**
	 * Whether the share still has the password the session was opened under: setting,
	 * changing or removing it ends the share's sessions.
	 */
	public function wasOpenedWithLinkPassword(
		#[\SensitiveParameter]
		?string $sharePassword,
	): bool {
		return $this->linkPasswordFp !== null
			&& hash_equals($this->linkPasswordFp, self::linkPasswordFingerprint($sharePassword));
	}

	public function isExpired(): bool {
		return $this->expiry !== null && $this->expiry < time();
	}
}
