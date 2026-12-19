<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Exception;

use OCP\AppFramework\Http;

/**
 * A WOPI request the gate turns away, with the status it answers. The statuses are decided in
 * WopiGateMiddleware alone.
 */
final class WopiRequestRefused extends \Exception {
	/**
	 * @param 401|403|404|500|501|503 $status
	 */
	private function __construct(
		string $reason,
		public readonly int $status,
		?\Throwable $previous = null,
	) {
		parent::__construct($reason, 0, $previous);
	}

	/** No token, or one that is unknown or expired. */
	public static function unauthorized(string $reason): self {
		return new self($reason, Http::STATUS_UNAUTHORIZED);
	}

	/** Another file's token, or the file, share or editor is gone or out of reach. */
	public static function notFound(string $reason, ?\Throwable $previous = null): self {
		return new self($reason, Http::STATUS_NOT_FOUND, $previous);
	}

	/** The request needs a right this session doesn't have. */
	public static function forbidden(string $reason): self {
		return new self($reason, Http::STATUS_FORBIDDEN);
	}

	public static function notImplemented(string $reason): self {
		return new self($reason, Http::STATUS_NOT_IMPLEMENTED);
	}

	/** The file's storage can't be reached right now; the editor may try again. */
	public static function unavailable(string $reason, \Throwable $previous): self {
		return new self($reason, Http::STATUS_SERVICE_UNAVAILABLE, $previous);
	}

	/** Anything the gate didn't expect; logged, never echoed. */
	public static function failed(\Throwable $previous): self {
		return new self('Unexpected failure in the WOPI gate', Http::STATUS_INTERNAL_SERVER_ERROR, $previous);
	}
}
