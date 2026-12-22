<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * Base for scenarios ported from richdocuments' Behat suite (tests/features/*.feature there).
 * Users, files and shares are set up as a user would; tokens come only from office's own /open routes,
 * so a scenario sees what the editor would be given. Every scenario runs once per editor profile.
 */

namespace OCA\Office\Tests\Integration;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\CurlMultiHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\PromiseInterface;
use OC\Lock\DBLockingProvider;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\IDBConnection;
use OCP\IUserManager;
use OCP\Lock\ILockingProvider;
use OCP\Server;
use Psr\Http\Message\ResponseInterface;

abstract class ScenarioTestCase extends IntegrationTestCase {
	protected const PASSWORD = 'rdScenarioTest#2026!';
	protected const FIXTURES = __DIR__ . '/../fixtures/rd/';

	/** This test's users; new ones for every test, so one data set's files and shares can't reach the next. */
	protected string $u1 = '';
	protected string $u2 = '';
	protected string $u3 = '';
	/** @var list<string> */
	private static array $created = [];

	/**
	 * Deleting and recreating a uid in one process breaks file creation for it (see
	 * tests/run-integration.sh), so every test gets unused uids instead.
	 */
	protected function setUp(): void {
		parent::setUp();
		$prefix = 'rd' . bin2hex(random_bytes(3));
		$userManager = Server::get(IUserManager::class);
		foreach ([1, 2, 3] as $n) {
			$uid = $prefix . 'u' . $n;
			$userManager->createUser($uid, self::PASSWORD)->setDisplayName($uid . '-displayname');
			self::$created[] = $uid;
			$this->{'u' . $n} = $uid;
		}
	}

	public static function tearDownAfterClass(): void {
		foreach (self::$created as $uid) {
			Server::get(IUserManager::class)->get($uid)?->delete();
		}
		self::$created = [];
		parent::tearDownAfterClass();
	}

	/** @return array<string, array{EditorProfile}> */
	public static function profiles(): array {
		return [
			'euro-office' => [EditorProfile::euroOffice()],
			'collabora' => [EditorProfile::collabora()],
		];
	}

	protected static function fixture(string $name): string {
		return (string)file_get_contents(self::FIXTURES . $name);
	}

	protected function userFolder(string $uid): Folder {
		return Server::get(IRootFolder::class)->getUserFolder($uid);
	}

	/** A file with the content of a fixture at a fresh path of the user's (the scenario's "uploads file"). */
	protected function upload(string $uid, string $fixture, string $path): File {
		$folder = $this->userFolder($uid);
		if ($folder->nodeExists($path)) {
			$folder->get($path)->delete();
		}
		$parent = dirname($path);
		if ($parent !== '/' && $parent !== '.' && !$folder->nodeExists($parent)) {
			$folder->newFolder($parent);
		}
		return $folder->newFile($path, self::fixture($fixture));
	}

	/**
	 * A user's file id at a path, asked of the server over WebDAV: this process's own view of another
	 * user's share mounts can be stale once shares change over HTTP.
	 */
	protected function davFileId(string $uid, string $path): ?int {
		$response = static::$http->request('PROPFIND', '/remote.php/dav/files/' . $uid . '/' . ltrim($path, '/'), [
			'auth' => [$uid, self::PASSWORD],
			'headers' => ['Depth' => '0'],
			'body' => '<?xml version="1.0"?><d:propfind xmlns:d="DAV:" xmlns:oc="http://owncloud.org/ns"><d:prop><oc:fileid/></d:prop></d:propfind>',
		]);
		if ($response->getStatusCode() !== 207 || preg_match('#<oc:fileid>(\d+)</oc:fileid>#', (string)$response->getBody(), $m) !== 1) {
			return null;
		}
		return (int)$m[1];
	}

	/**
	 * A user's file content, read over WebDAV: with per-user encryption this process holds no user's
	 * private key, so reading the file here directly fails.
	 */
	protected function davContent(string $uid, string $path): string {
		$response = static::$http->get('/remote.php/dav/files/' . $uid . '/' . ltrim($path, '/'), ['auth' => [$uid, self::PASSWORD]]);
		$this->assertSame(200, $response->getStatusCode(), 'GET ' . $path . ' as ' . $uid);
		return (string)$response->getBody();
	}

	/**
	 * The versions a user sees for a file over WebDAV (the version list in Files), oldest first.
	 *
	 * @return list<string> version hrefs
	 */
	protected function davVersions(string $uid, int $fileId): array {
		$response = static::$http->request('PROPFIND', '/remote.php/dav/versions/' . $uid . '/versions/' . $fileId, [
			'auth' => [$uid, self::PASSWORD],
			'headers' => ['Depth' => '1'],
		]);
		preg_match_all('#<d:href>([^<]*/versions/' . $fileId . '/[^<]+)</d:href>#', (string)$response->getBody(), $m);
		sort($m[1]);
		return $m[1];
	}

	protected function deleteIfExists(string $uid, string $path): void {
		$folder = $this->userFolder($uid);
		if ($folder->nodeExists($path)) {
			$folder->get($path)->delete();
		}
	}

	protected function newFolder(string $uid, string $path): Folder {
		$folder = $this->userFolder($uid);
		if ($folder->nodeExists($path)) {
			$folder->get($path)->delete();
		}
		return $folder->newFolder($path);
	}

	/**
	 * Create a share through the OCS API as the user, as the Files app does.
	 *
	 * @param array<string, string|int> $params
	 * @return array<string, mixed> the share's OCS data
	 */
	protected function share(string $uid, array $params): array {
		return $this->ocs('POST', '/ocs/v2.php/apps/files_sharing/api/v1/shares', $uid, $params);
	}

	/**
	 * @param array<string, string|int> $params
	 * @return array<string, mixed>
	 */
	protected function updateShare(string $uid, int|string $id, array $params): array {
		return $this->ocs('PUT', '/ocs/v2.php/apps/files_sharing/api/v1/shares/' . $id, $uid, $params);
	}

	protected function unshare(string $uid, int|string $id): void {
		$this->ocs('DELETE', '/ocs/v2.php/apps/files_sharing/api/v1/shares/' . $id, $uid, []);
	}

	/** The user opens the file through office (GET /open?fileId=) and the fake editor takes over. */
	protected function open(string $uid, File|int $file, EditorProfile $profile): WopiSession {
		$fileId = $file instanceof File ? $file->getId() : $file;
		$response = static::$http->get('/index.php/apps/office/open?fileId=' . $fileId, ['auth' => [$uid, self::PASSWORD]]);
		$this->assertSame(200, $response->getStatusCode(), 'open as ' . $uid);
		return WopiSession::fromEditorUrl(static::$http, $profile, $this->editorUrlFrom($response));
	}

	/**
	 * A share link opened through office: logged out unless $asUser is given; $path picks a file
	 * inside a folder share.
	 */
	protected function openShare(string $shareToken, EditorProfile $profile, ?string $path = null, ?string $guestName = null, ?string $asUser = null): WopiSession {
		$query = array_filter(['path' => $path, 'guestName' => $guestName], static fn ($v) => $v !== null);
		$options = $asUser !== null ? ['auth' => [$asUser, self::PASSWORD]] : [];
		$response = static::$http->get('/index.php/apps/office/open/share/' . $shareToken . ($query === [] ? '' : '?' . http_build_query($query)), $options);
		$this->assertSame(200, $response->getStatusCode(), 'open share link');
		return WopiSession::fromEditorUrl(static::$http, $profile, $this->editorUrlFrom($response));
	}

	/**
	 * richdocuments' "receives the following in the checkFileInfo response": an empty expected value
	 * means false or empty, '1' means true; other values compare as strings.
	 *
	 * @param array<string, string> $expected
	 */
	protected function assertCheckFileInfo(WopiSession $session, array $expected): void {
		if ($session->checkFileInfo === null) {
			$this->assertSame(200, $session->checkFileInfo()->getStatusCode(), 'CheckFileInfo');
		}
		$actual = $session->checkFileInfo;
		$this->assertIsArray($actual);
		foreach ($expected as $key => $value) {
			$this->assertArrayHasKey($key, $actual, 'CheckFileInfo key ' . $key);
			$this->assertSame($value, match (true) {
				$actual[$key] === true => '1',
				$actual[$key] === false, $actual[$key] === null => '',
				default => (string)$actual[$key],
			}, 'CheckFileInfo ' . $key);
		}
	}

	/**
	 * Requests the server keeps waiting, sent at once and still unanswered.
	 *
	 * @param list<\Closure(Client): PromiseInterface> $requests
	 * @param float $seconds how long they get to reach the wait
	 * @return list<PromiseInterface>
	 */
	protected function sendUntilTheyWait(array $requests, float $seconds = 3): array {
		$sending = new CurlMultiHandler();
		$client = new Client(['base_uri' => self::baseUrl(), 'http_errors' => false, 'handler' => $this->signing($sending)]);

		$responses = array_map(static fn (\Closure $request): PromiseInterface => $request($client), $requests);
		for ($until = microtime(true) + $seconds; microtime(true) < $until;) {
			$sending->tick();
		}
		foreach ($responses as $response) {
			$this->assertSame('pending', $response->getState(), 'the request waits');
		}
		return $responses;
	}

	/**
	 * The answers to requests that wait for $folder while another office request holds it, which lets go
	 * after $meanwhile.
	 *
	 * @param list<\Closure(Client): PromiseInterface> $requests
	 * @param \Closure(): void $meanwhile
	 * @return list<ResponseInterface>
	 */
	protected function whileFolderHeld(Folder $folder, array $requests, \Closure $meanwhile): array {
		$key = 'office/put-relative/' . $folder->getId();
		$locks = new DBLockingProvider(Server::get(IDBConnection::class), Server::get(ITimeFactory::class), 3600, cacheSharedLocks: false);

		$locks->acquireLock($key, ILockingProvider::LOCK_EXCLUSIVE);
		try {
			$responses = $this->sendUntilTheyWait($requests);
			$meanwhile();
		} finally {
			$locks->releaseLock($key, ILockingProvider::LOCK_EXCLUSIVE);
		}
		return array_map(static fn (PromiseInterface $response): ResponseInterface => $response->wait(), $responses);
	}

	/** For a client of the test's own: requests signed as the editor server signs them. */
	protected function signing(CurlMultiHandler $handler): HandlerStack {
		$stack = HandlerStack::create($handler);
		$stack->push(static::$editor->signingMiddleware());
		return $stack;
	}

	protected function assertStatus(int $expected, ?ResponseInterface $response, string $what): void {
		$this->assertNotNull($response, $what);
		$this->assertSame($expected, $response->getStatusCode(), $what . ': ' . substr((string)$response->getBody(), 0, 200));
	}

	/**
	 * @param array<string, string|int> $params
	 * @return array<string, mixed>
	 */
	private function ocs(string $method, string $path, string $uid, array $params): array {
		$response = static::$http->request($method, $path, [
			'auth' => [$uid, self::PASSWORD],
			'headers' => ['OCS-APIRequest' => 'true', 'Accept' => 'application/json'],
			'form_params' => $params,
		]);
		$body = json_decode((string)$response->getBody(), true);
		$this->assertSame(200, $response->getStatusCode(), $method . ' ' . $path . ': ' . substr((string)$response->getBody(), 0, 300));
		$this->assertIsArray($body['ocs']['data'] ?? null);
		return $body['ocs']['data'];
	}
}
