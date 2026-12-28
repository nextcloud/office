<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Tests\Integration;

use GuzzleHttp\Client;
use GuzzleHttp\Promise\PromiseInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * One editor session on one file, as the fake editor sees it: the WOPI source and access token an
 * /open page handed the browser, and the WOPI calls the editor makes with them, in the profile's dialect.
 */
final class WopiSession {
	/** @var array<string, mixed>|null */
	public ?array $checkFileInfo = null;
	public ?ResponseInterface $last = null;
	private ?string $lockId = null;

	private function __construct(
		private Client $http,
		public readonly EditorProfile $profile,
		private string $wopiPath,
		private string $token,
	) {
	}

	public static function fromEditorUrl(Client $http, EditorProfile $profile, string $editorUrl): self {
		parse_str((string)parse_url($editorUrl, PHP_URL_QUERY), $query);
		$wopiSrc = $query['wopisrc'] ?? null;
		$token = $query['access_token'] ?? null;
		if (!is_string($wopiSrc) || !is_string($token)) {
			throw new \RuntimeException('The editor URL carries no wopisrc or access_token');
		}
		// The server's own path, without the host it names: the suite talks to the server on its base URL.
		return new self($http, $profile, (string)parse_url($wopiSrc, PHP_URL_PATH), $token);
	}

	/** The session a WOPI URL names: what PutRelativeFile answers with in Url. */
	public static function fromWopiUrl(Client $http, EditorProfile $profile, string $url): self {
		parse_str((string)parse_url($url, PHP_URL_QUERY), $query);
		$token = $query['access_token'] ?? null;
		if (!is_string($token)) {
			throw new \RuntimeException('The WOPI URL carries no access_token');
		}
		return new self($http, $profile, (string)parse_url($url, PHP_URL_PATH), $token);
	}

	/**
	 * The same session sent through $http: e.g. a client that doesn't sign, as someone holding the
	 * token outside the editor would send it.
	 */
	public function through(Client $http): self {
		$copy = clone $this;
		$copy->http = $http;
		return $copy;
	}

	public function fileId(): string {
		return basename($this->wopiPath);
	}

	public function checkFileInfo(): ResponseInterface {
		$this->last = $this->http->get($this->url(''));
		$this->checkFileInfo = $this->last->getStatusCode() === 200 ? json_decode((string)$this->last->getBody(), true) : null;
		return $this->last;
	}

	public function getFile(): ResponseInterface {
		return $this->last = $this->http->get($this->url('/contents'));
	}

	public function lock(): ResponseInterface {
		return $this->last = $this->lockAsync()->wait();
	}

	/** For a LOCK sent while the server has something else going on. */
	public function lockAsync(): PromiseInterface {
		$this->lockId ??= 'rd-scenario-' . bin2hex(random_bytes(6));
		return $this->http->postAsync($this->url(''), ['headers' => ['X-WOPI-Override' => 'LOCK', 'X-WOPI-Lock' => $this->lockId]]);
	}

	public function unlock(): ResponseInterface {
		return $this->last = $this->http->post($this->url(''), ['headers' => ['X-WOPI-Override' => 'UNLOCK', 'X-WOPI-Lock' => (string)$this->lockId]]);
	}

	/** LOCK with X-WOPI-OldLock: replace the lock $oldLockId with $newLockId in one step. */
	public function relock(string $newLockId, string $oldLockId): ResponseInterface {
		return $this->last = $this->http->post($this->url(''), ['headers' => ['X-WOPI-Override' => 'LOCK', 'X-WOPI-Lock' => $newLockId, 'X-WOPI-OldLock' => $oldLockId]]);
	}

	/** UNLOCK with a lock id this session may not have taken itself. */
	public function unlockWith(string $lockId): ResponseInterface {
		return $this->last = $this->http->post($this->url(''), ['headers' => ['X-WOPI-Override' => 'UNLOCK', 'X-WOPI-Lock' => $lockId]]);
	}

	public function getLock(): ResponseInterface {
		return $this->last = $this->http->post($this->url(''), ['headers' => ['X-WOPI-Override' => 'GET_LOCK']]);
	}

	/** The lock id this session sent with LOCK, or null before it locked. */
	public function lockId(): ?string {
		return $this->lockId;
	}

	public function token(): string {
		return $this->token;
	}

	/** Go on in $other's session: Euro-Office has one lock ID and one timestamp for everyone in a document. */
	public function join(self $other): void {
		$this->lockId = $other->lockId;
		$this->checkFileInfo['LastModifiedTime'] = $other->checkFileInfo['LastModifiedTime'] ?? null;
	}

	/**
	 * Save as the editor does: lock (unless told not to), then PutFile with the lock and the headers of the
	 * profile. The timestamp is the LastModifiedTime of the last CheckFileInfo or save since.
	 */
	public function putFile(string $content, bool $lockFirst = true, SaveKind $kind = SaveKind::Timed): ResponseInterface {
		if ($lockFirst && $this->lockId === null) {
			$this->lock();
		}
		$headers = ['X-WOPI-Override' => 'PUT'] + $this->profile->saveHeaders($kind);
		if ($this->lockId !== null) {
			$headers['X-WOPI-Lock'] = $this->lockId;
		}
		$this->last = $this->http->post($this->url('/contents'), ['headers' => $this->withTimestamp($headers), 'body' => $content]);
		if ($this->checkFileInfo !== null && $this->last->getStatusCode() === 200) {
			$this->checkFileInfo['LastModifiedTime'] = json_decode((string)$this->last->getBody(), true)['LastModifiedTime'];
		}
		return $this->last;
	}

	/** Save As: PutRelativeFile with a suggested target, as richdocuments' scenarios send it. */
	public function putRelative(string $content, string $suggestedTarget): ResponseInterface {
		return $this->last = $this->putRelativeAsync($content, $suggestedTarget)->wait();
	}

	public function putRelativeAsync(string $content, string $suggestedTarget): PromiseInterface {
		return $this->http->postAsync($this->url(''), [
			'headers' => $this->withTimestamp(['X-WOPI-Override' => 'PUT_RELATIVE', 'X-WOPI-SuggestedTarget' => $suggestedTarget]),
			'body' => $content,
		]);
	}

	public function rename(string $requestedName): ResponseInterface {
		return $this->last = $this->renameAsync($requestedName)->wait();
	}

	/** The rename as it is sent, for a test that does something before it is answered. */
	public function renameAsync(string $requestedName): PromiseInterface {
		$headers = ['X-WOPI-Override' => 'RENAME_FILE', 'X-WOPI-RequestedName' => $requestedName];
		if ($this->lockId !== null) {
			$headers['X-WOPI-Lock'] = $this->lockId;
		}
		return $this->http->postAsync($this->url(''), ['headers' => $this->withTimestamp($headers)]);
	}

	/**
	 * @param array<string, string> $headers
	 * @return array<string, string>
	 */
	private function withTimestamp(array $headers): array {
		$timestamp = $this->checkFileInfo['LastModifiedTime'] ?? null;
		if (is_string($timestamp)) {
			$headers = $this->profile->timestamp($timestamp) + $headers;
		}
		return $headers;
	}

	private function url(string $suffix): string {
		return $this->wopiPath . $suffix . '?access_token=' . urlencode($this->token);
	}
}
