<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Exception;

use OCP\AppFramework\Http;
use OCP\Lock\LockedException;
use Psr\Log\LogLevel;

/**
 * A WOPI request the gate turns away, with the status it answers. The statuses are decided in
 * WopiGateMiddleware alone.
 */
final class WopiRequestRefused extends \Exception {
	/**
	 * @param 401|403|404|500|501|503 $status
	 * @param LogLevel::* $level how loudly the gate logs it
	 * @param ?int $tokenFileId the file the token was issued for, when the request named another
	 * @param ?int $retryAfter in how many seconds the editor should try again, if it should
	 */
	private function __construct(
		string $reason,
		public readonly int $status,
		public readonly string $level,
		?\Throwable $previous = null,
		public readonly ?int $tokenFileId = null,
		public readonly ?int $retryAfter = null,
	) {
		parent::__construct($reason, 0, $previous);
	}

	/** No token, or one that is unknown or expired: sessions end this way every day. */
	public static function unauthorized(string $reason): self {
		return new self($reason, Http::STATUS_UNAUTHORIZED, LogLevel::DEBUG);
	}

	/** The file, share or editor is gone or out of reach. */
	public static function notFound(string $reason, ?\Throwable $previous = null): self {
		return new self($reason, Http::STATUS_NOT_FOUND, LogLevel::INFO, $previous);
	}

	/**
	 * A valid token sent for a file it wasn't issued for: an editor bug, or someone trying a
	 * token on other files. Answered like a missing file.
	 */
	public static function anotherFilesToken(string $reason, int $tokenFileId): self {
		return new self($reason, Http::STATUS_NOT_FOUND, LogLevel::WARNING, null, $tokenFileId);
	}

	/** The request needs a right this session doesn't have. */
	public static function forbidden(string $reason): self {
		return new self($reason, Http::STATUS_FORBIDDEN, LogLevel::INFO);
	}

	public static function notImplemented(string $reason): self {
		return new self($reason, Http::STATUS_NOT_IMPLEMENTED, LogLevel::INFO);
	}

	/** The file's storage can't be reached right now; the editor may try again. */
	public static function unavailable(string $reason, \Throwable $previous): self {
		return new self($reason, Http::STATUS_SERVICE_UNAVAILABLE, LogLevel::WARNING, $previous);
	}

	/**
	 * Someone is using the file, which passes. Not 409: without X-WOPI-Lock, Collabora takes that for
	 * a changed document and asks the person what to do (before 26.04.4 with the header too), and
	 * Euro-Office doesn't try again after it (both read).
	 */
	public static function busy(string $reason, LockedException $previous): self {
		return new self($reason, Http::STATUS_SERVICE_UNAVAILABLE, LogLevel::WARNING, $previous, retryAfter: 5);
	}

	/** Anything the gate didn't expect; logged, never echoed. */
	public static function failed(\Throwable $previous): self {
		return new self('Unexpected failure in the WOPI gate', Http::STATUS_INTERNAL_SERVER_ERROR, LogLevel::ERROR, $previous);
	}
}
