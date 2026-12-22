<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Service;

use OCA\Office\Db\Wopi;
use OCA\Office\Db\WopiMapper;
use OCA\Office\Exception\ExpiredTokenException;
use OCA\Office\Exception\UnknownTokenException;
use OCA\Office\Http\AccessTokenReader;

/**
 * The token row of the current request, looked up once. The proof check and the endpoints
 * both need it; the container shares one instance per request, so they share the query.
 */
final class WopiTokenLookup {
	private ?string $token = null;
	private Wopi|UnknownTokenException|ExpiredTokenException|null $outcome = null;

	public function __construct(
		private AccessTokenReader $accessToken,
		private WopiMapper $wopiMapper,
	) {
	}

	/**
	 * @throws UnknownTokenException
	 * @throws ExpiredTokenException
	 */
	public function find(): Wopi {
		$token = $this->accessToken->read();
		if ($this->outcome === null || $token !== $this->token) {
			$this->token = $token;
			try {
				$this->outcome = $this->wopiMapper->getWopiForToken($token);
			} catch (UnknownTokenException|ExpiredTokenException $e) {
				$this->outcome = $e;
			}
		}

		if ($this->outcome instanceof Wopi) {
			return $this->outcome;
		}
		throw $this->outcome;
	}

	/**
	 * Whether this request's token was already looked up and is one this server issued, live or
	 * expired. Never queries: a request turned away before anyone looked its token up (the
	 * allowlist, a missing token) answers false.
	 */
	public function foundIssuedToken(): bool {
		return $this->outcome !== null
			&& !$this->outcome instanceof UnknownTokenException
			&& $this->token === $this->accessToken->read();
	}
}
