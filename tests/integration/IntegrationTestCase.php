<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * Shared fixture handling for the WOPI integration suite. Runs against a live
 * Nextcloud server (see tests/run-integration.sh) - this is NOT a mocked unit
 * test, every HTTP call hits the real WopiController. A StubEditor plays the
 * editor server: the app reads its discovery, and static::$http signs WOPI
 * requests with its proof key.
 */

namespace OCA\Office\Tests\Integration;

use GuzzleHttp\Client;
use GuzzleHttp\HandlerStack;
use OCA\Encryption\KeyManager;
use OCA\Office\AppInfo\Application;
use OCA\Office\Db\WopiMapper;
use OCA\Office\Service\DiscoveryService;
use OCA\Office\Service\EditingAvailability;
use OCA\Office\Service\IssuedToken;
use OCA\Office\Service\WopiTokenIssuer;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\Encryption\IManager as IEncryptionManager;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\IAppConfig;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\Server;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;

abstract class IntegrationTestCase extends TestCase {
	protected const TEST_USER = 'wopi_it_user';
	protected const TEST_PASSWORD = 'wopiIntegrationTest#2026!';
	// Settings that would point the app away from the stub editor, block the test client, or keep
	// editing off.
	private const EDITOR_SETTINGS = ['wopi_url', 'public_wopi_url', 'callback_url', 'wopi_allowlist', EditingAvailability::ACTIVATED];

	protected static Client $http;
	protected static StubEditor $editor;
	protected static Folder $userFolder;
	private static ?StubEditor $runningEditor = null;

	public static function setUpBeforeClass(): void {
		static::$editor = self::stubEditor();
		$handler = HandlerStack::create();
		$handler->push(static::$editor->signingMiddleware());
		static::$http = new Client([
			'base_uri' => self::baseUrl(),
			'http_errors' => false,
			'handler' => $handler,
		]);

		$userManager = Server::get(IUserManager::class);
		if (!$userManager->userExists(static::TEST_USER)) {
			$userManager->createUser(static::TEST_USER, static::TEST_PASSWORD);
		}

		static::$userFolder = Server::get(IRootFolder::class)->getUserFolder(static::TEST_USER);
	}

	public static function tearDownAfterClass(): void {
		// Deleting the user removes its home storage (and every file created
		// against static::$userFolder) - no separate per-file cleanup needed.
		Server::get(IUserManager::class)->get(static::TEST_USER)?->delete();
	}

	/**
	 * One stub editor per process, set as the app's editor server; the settings it replaces
	 * are put back when the process ends.
	 */
	private static function stubEditor(): StubEditor {
		if (self::$runningEditor !== null) {
			return self::$runningEditor;
		}

		$editor = StubEditor::start();
		$appConfig = Server::get(IAppConfig::class);
		$saved = [];
		foreach (self::EDITOR_SETTINGS as $key) {
			$saved[$key] = $appConfig->hasKey(Application::APP_ID, $key) ? $appConfig->getValueString(Application::APP_ID, $key) : null;
			$appConfig->deleteKey(Application::APP_ID, $key);
		}
		$appConfig->setValueString(Application::APP_ID, 'wopi_url', $editor->url);
		// What `occ office:switch --confirm` records once nothing is left to disable.
		$appConfig->setValueString(Application::APP_ID, EditingAvailability::ACTIVATED, 'yes');
		// What saving the admin settings does: forget the previous editor, fetch this one's discovery.
		$discovery = Server::get(DiscoveryService::class);
		$discovery->resetCache();
		self::assertTrue($discovery->refresh(force: true), 'discovery from the stub editor');
		self::waitForWebServerConfig();

		register_shutdown_function(static function () use ($editor, $saved): void {
			$appConfig = Server::get(IAppConfig::class);
			foreach ($saved as $key => $value) {
				if ($value === null) {
					$appConfig->deleteKey(Application::APP_ID, $key);
				} else {
					$appConfig->setValueString(Application::APP_ID, $key, $value);
				}
			}
			$discovery = Server::get(DiscoveryService::class);
			$discovery->resetCache();
			// Back to the restored editor right away, not after the next background job.
			$discovery->refresh(force: true);
			$editor->stop();
		});

		return self::$runningEditor = $editor;
	}

	/**
	 * With memcache.local the web server caches app config for up to 3 seconds
	 * (OC\AppConfig::LOCAL_CACHE_TTL), and this process can't clear that cache.
	 */
	protected static function waitForWebServerConfig(): void {
		if (Server::get(IConfig::class)->getSystemValueString('memcache.local') !== '') {
			sleep(4);
		}
	}

	protected function hasPerUserKeys(): bool {
		return Server::get(IEncryptionManager::class)->isEnabled() && !Server::get(IAppConfig::class)->getValueBool('encryption', 'useMasterKey', true);
	}

	/** For tests that read versions after a save by the owner or by someone the file is shared with, in a file without a share link. */
	protected function skipIfVersionsBecomeUnreadable(): void {
		if ($this->hasPerUserKeys()) {
			$this->markTestSkipped('With per-user encryption keys, no earlier version can be read after such a save: see the limits in docs/how-it-works.md.');
		}
	}

	/** What $do returns, run as $uid with that person's key: with per-user encryption, their files can't be read without it. */
	protected function withKeysOf(string $uid, string $password, \Closure $do): mixed {
		$session = Server::get(IUserSession::class);
		$before = $session->getUser();
		$session->setUser(Server::get(IUserManager::class)->get($uid));
		try {
			if (Server::get(IEncryptionManager::class)->isEnabled()) {
				$this->assertTrue(Server::get(KeyManager::class)->init($uid, $password), 'the key of ' . $uid);
			}
			return $do();
		} finally {
			$session->setUser($before);
		}
	}

	protected static function baseUrl(): string {
		$env = getenv('OFFICE_TEST_BASE_URL');

		return $env !== false && $env !== '' ? $env : 'http://localhost';
	}

	protected function createTestFile(string $name, string $content = "WOPI integration test content.\n"): File {
		if (static::$userFolder->nodeExists($name)) {
			static::$userFolder->get($name)->delete();
		}

		return static::$userFolder->newFile($name, $content);
	}

	protected function generateToken(File $file, bool $canWrite = true): IssuedToken {
		return Server::get(WopiMapper::class)->generateFileToken(
			fileId: $file->getId(),
			ownerUid: static::TEST_USER,
			editorUid: static::TEST_USER,
			version: (string)$file->getMTime(),
			ceiling: WopiTokenIssuer::ceiling($canWrite, hideDownload: false, throughLink: false),
			serverHost: self::baseUrl(),
		);
	}

	/**
	 * The editor URL an /open response hands the browser.
	 */
	protected function editorUrlFrom(ResponseInterface $response): string {
		$this->assertSame(1, preg_match('#<script type="application/json" id="initial-state">(.*?)</script>#s', (string)$response->getBody(), $match));
		$data = json_decode($match[1], true)['office']['editor'] ?? null;
		$this->assertIsArray($data);
		$this->assertIsString($data['editorUrl']);

		return $data['editorUrl'];
	}

	/** That $response asks how to open $fileName, and hands out nothing to open it with. */
	protected function assertAsksBeforeEditing(string $fileName, ResponseInterface $response): void {
		$this->assertSame(200, $response->getStatusCode());
		$body = (string)$response->getBody();
		$this->assertSame(1, preg_match('#<script type="application/json" id="initial-state">(.*?)</script>#s', $body, $match));
		$this->assertSame(['edit-warning' => ['fileName' => $fileName]], json_decode($match[1], true)['office'] ?? null);
		$this->assertStringNotContainsString('access_token', $body);
	}

	/** The sessions ever issued on $fileId. */
	protected function sessionsOn(int $fileId): int {
		$qb = Server::get(IDBConnection::class)->getQueryBuilder();
		$qb->select($qb->func()->count('*'))->from('office_wopi')
			->where($qb->expr()->eq('fileid', $qb->createNamedParameter($fileId, IQueryBuilder::PARAM_INT)));
		$result = $qb->executeQuery();
		$count = (int)$result->fetchOne();
		$result->closeCursor();

		return $count;
	}

	/** That the server refuses every write by the session in $editorUrl, whatever the editor does. */
	protected function assertCannotWrite(int $fileId, string $editorUrl): void {
		$checkFileInfo = $this->checkFileInfoFromEditorUrl($editorUrl);
		$this->assertSame(200, $checkFileInfo->getStatusCode());
		$this->assertFalse(json_decode((string)$checkFileInfo->getBody(), true)['UserCanWrite']);

		parse_str((string)parse_url($editorUrl, PHP_URL_QUERY), $query);
		$this->assertIsString($query['access_token'] ?? null);
		$lock = static::$http->post($this->wopiFilesUrl($fileId, $query['access_token']), [
			'headers' => ['X-WOPI-Override' => 'LOCK', 'X-WOPI-Lock' => 'read-only'],
		]);
		$this->assertSame(403, $lock->getStatusCode());
		$put = static::$http->post($this->wopiContentsUrl($fileId, $query['access_token']), ['body' => 'changed']);
		$this->assertSame(403, $put->getStatusCode());
	}

	/**
	 * What the editor does with that URL first: CheckFileInfo on its wopisrc, with its token.
	 */
	protected function checkFileInfoFromEditorUrl(string $editorUrl): ResponseInterface {
		parse_str((string)parse_url($editorUrl, PHP_URL_QUERY), $query);
		$this->assertIsString($query['wopisrc'] ?? null);
		$this->assertIsString($query['access_token'] ?? null);

		return static::$http->get($query['wopisrc'] . '?access_token=' . urlencode($query['access_token']));
	}

	/** The end of $fileId's WOPI address, worked out apart from the code that builds it. */
	protected function wopiFileId(int $fileId): string {
		return $fileId . '_' . Server::get(IConfig::class)->getSystemValueString('instanceid');
	}

	/** That the editor was told $fileId's address. */
	protected function assertEditorUrlAddresses(int $fileId, string $editorUrl): void {
		parse_str((string)parse_url($editorUrl, PHP_URL_QUERY), $query);
		$this->assertStringEndsWith('/apps/office/wopi/files/' . $this->wopiFileId($fileId), (string)($query['wopisrc'] ?? ''));
	}

	protected function wopiFilesUrl(int $fileId, string $token): string {
		return '/index.php/apps/office/wopi/files/' . $this->wopiFileId($fileId) . '?access_token=' . urlencode($token);
	}

	protected function wopiContentsUrl(int $fileId, string $token): string {
		return '/index.php/apps/office/wopi/files/' . $this->wopiFileId($fileId) . '/contents?access_token=' . urlencode($token);
	}
}
