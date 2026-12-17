<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Http;

use OCP\IRequest;

/**
 * The WOPI access token of the current request. Every reader of the token goes through here,
 * so the proof check and the endpoints can't disagree about which token a request carries.
 */
final class AccessTokenReader {
	// Editors that keep the token out of WOPI URLs send it in this header (the access_header
	// form field). Not Authorization: Bearer, which Nextcloud would treat as a login attempt.
	// Euro-Office accepts only X- names that aren't X-WOPI-, X-LOOL- or X-COOL-.
	public const string HEADER = 'X-Office-Access-Token';

	public function __construct(
		private IRequest $request,
	) {
	}

	/**
	 * The access_token request parameter (query string or POST field) wins: some URLs
	 * carry their own token. Anything but a non-empty string falls back to the header.
	 */
	public function read(): string {
		/** @var mixed $param an array for ?access_token[]=x */
		$param = $this->request->getParam('access_token');
		return is_string($param) && $param !== '' ? $param : $this->request->getHeader(self::HEADER);
	}
}
