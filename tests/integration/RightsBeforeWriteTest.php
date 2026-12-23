<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Tests\Integration;

use GuzzleHttp\Client;
use GuzzleHttp\Promise\PromiseInterface;
use OCA\Office\Db\WopiMapper;
use OCA\Office\Exception\WopiRequestRefused;
use OCA\Office\Http\AccessTokenReader;
use OCA\Office\Middleware\WopiGateMiddleware;
use OCA\Office\Service\LogThrottle;
use OCA\Office\Service\WopiAddress;
use OCA\Office\Service\WopiSessionAccess;
use OCA\Office\Service\WopiTokenLookup;
use OCA\Office\Tests\Unit\Support\RoutedRequest;
use OCP\AppFramework\Http\Response;
use OCP\Files\Folder;
use OCP\Files\ISetupManager;
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\Server;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\LoggerInterface;

/**
 * What a session may do can change while the body of its save arrives, or while a Save As waits for its
 * folder. For the first, the save runs in this process and the change over HTTP, as another request, at the
 * moment the body is read; for the second, both run over HTTP.
 */
final class RightsBeforeWriteTest extends ScenarioTestCase {
	private const string PATH = '/reports/owner-name.odt';
	private const array SAVE_AS = ['X-WOPI-Override' => 'PUT_RELATIVE', 'X-WOPI-SuggestedTarget' => 'copy.odt'];

	private int $fileId;
	/** @var array<string, mixed> */
	private array $share;

	protected function setUp(): void {
		parent::setUp();
		$this->newFolder($this->u1, '/reports');
		$this->fileId = $this->upload($this->u1, 'template.odt', self::PATH)->getId();
	}

	protected function tearDown(): void {
		Server::get(IUserSession::class)->setVolatileActiveUser(null);
		Server::get(ISetupManager::class)->tearDown();
		parent::tearDown();
	}

	/** @return array<string, array{string, bool, ?array<string, int>, int}> what is shared, through a link or not, what becomes of the share (null: removed), and the answer */
	public static function saves(): array {
		$cases = [];
		foreach (['the folder' => '/reports', 'the file' => self::PATH] as $what => $path) {
			foreach (['a share' => false, 'a link' => true] as $how => $link) {
				$cases["$how of $what, unchanged"] = [$path, $link, ['permissions' => $path === self::PATH ? 3 : 15], 200];
				$cases["$how of $what, made read-only"] = [$path, $link, ['permissions' => 1], 403];
				$cases["$how of $what, removed"] = [$path, $link, null, 404];
			}
		}
		return $cases;
	}

	/** @param ?array<string, int> $change */
	#[DataProvider('saves')]
	public function testASaveIsWrittenOnlyIfTheSessionMayStillWrite(string $path, bool $link, ?array $change, int $status): void {
		$session = $this->sessionOn($path, $link);
		$this->assertStatus(200, $session->lock(), 'LOCK');

		$answer = $this->during($session, ['X-WOPI-Override' => 'PUT', 'X-WOPI-Lock' => (string)$session->lockId()], fn () => $this->change($change));

		$this->assertSame($status, $answer, 'PutFile');
		$this->assertSame($status === 200 ? 'saved' : self::fixture('template.odt'), $this->davContent($this->u1, self::PATH));
	}

	/** The document is empty, so that nobody has it locked and the owner can rename it. */
	public function testASaveGoesToTheNameTheDocumentHasByThen(): void {
		$this->fileId = $this->userFolder($this->u1)->newFile('/reports/empty.odt', '')->getId();
		$session = $this->sessionOn('/reports', link: false);

		$answer = $this->during($session, ['X-WOPI-Override' => 'PUT'], fn () => $this->move('/reports/empty.odt', '/reports/renamed.odt'));

		$this->assertSame(200, $answer, 'PutFile');
		$this->assertSame($this->fileId, $this->davFileId($this->u1, '/reports/renamed.odt'));
		$this->assertSame('saved', $this->davContent($this->u1, '/reports/renamed.odt'));
		$this->assertNull($this->davFileId($this->u1, '/reports/empty.odt'));
	}

	/** The write would stop where the quota ends, and leave the document cut off there. */
	public function testASaveThatNoLongerFitsLeavesTheDocumentAlone(): void {
		$this->limitOwnersRoom();
		$session = $this->sessionOn('/reports', link: false);
		$this->assertStatus(200, $session->lock(), 'LOCK');

		$answer = $this->during($session, ['X-WOPI-Override' => 'PUT', 'X-WOPI-Lock' => (string)$session->lockId()], $this->fillOwnersRoom(...), str_repeat('.', 300_000));

		$this->assertSame(507, $answer, 'PutFile');
		$this->assertSame(self::fixture('template.odt'), $this->davContent($this->u1, self::PATH));
	}

	/** @return array<string, array{string, ?array<string, int|string>, int, ?string}> what is shared, what becomes of the share (null: removed), the answer, and who gets the copy */
	public static function copies(): array {
		$noDownloads = ['attributes' => '[{"scope":"permissions","key":"download","value":false}]'];
		return [
			'a share of the folder, unchanged' => ['/reports', ['permissions' => 15], 200, 'beside'],
			'a share of the folder, made read-only' => ['/reports', ['permissions' => 1], 200, 'own'],
			'a share of the folder, downloads off' => ['/reports', $noDownloads, 501, null],
			'a share of the folder, removed' => ['/reports', null, 404, null],
			'a share of the file, unchanged' => [self::PATH, ['permissions' => 3], 200, 'own'],
			'a share of the file, downloads off' => [self::PATH, $noDownloads, 501, null],
			'a share of the file, removed' => [self::PATH, null, 404, null],
		];
	}

	/** @param ?array<string, int|string> $change */
	#[DataProvider('copies')]
	public function testACopyGoesOnlyWhereTheSessionMayStillPutIt(string $path, ?array $change, int $status, ?string $where): void {
		$session = $this->sessionOn($path, link: false);

		$answer = $this->during($session, self::SAVE_AS, fn () => $this->change($change));

		$this->assertSame($status, $answer, 'PutRelativeFile');
		$this->assertCopy($where);
	}

	/** @param ?array<string, int|string> $change */
	#[DataProvider('copies')]
	public function testACopyThatWaitedGoesOnlyWhereTheSessionMayStillPutIt(string $path, ?array $change, int $status, ?string $where): void {
		$session = $this->sessionOn($path, link: false);

		// A copy of a single shared file goes to the user's own folder.
		$answer = $this->copyWaitingFor($path === self::PATH ? $this->userFolder($this->u2) : $this->reports(), $session, fn () => $this->change($change));

		$this->assertSame($status, $answer, 'PutRelativeFile');
		$this->assertCopy($where);
	}

	public function testADocumentMovedOutOfReachDuringTheWaitIsNotCopied(): void {
		$this->newFolder($this->u1, '/elsewhere');
		$session = $this->sessionOn('/reports', link: false);

		$answer = $this->copyWaitingFor($this->reports(), $session, fn () => $this->move(self::PATH, '/elsewhere/owner-name.odt'));

		$this->assertSame(404, $answer, 'PutRelativeFile');
		$this->assertCopy(null);
	}

	public function testACopyThatNoLongerFitsAfterTheWaitIsNotCreated(): void {
		$this->limitOwnersRoom();
		$session = $this->sessionOn('/reports', link: false);

		$answer = $this->copyWaitingFor($this->reports(), $session, $this->fillOwnersRoom(...), str_repeat('.', 300_000));

		$this->assertSame(507, $answer, 'PutRelativeFile');
		$this->assertCopy(null);
	}

	/** The folder that takes the copy instead can have less room than the one the body was measured against. */
	public function testACopyThatMovesToTheUsersOwnFolderHasToFitThere(): void {
		$session = $this->sessionOn('/reports', link: false);
		$user = Server::get(IUserManager::class)->get($this->u2);
		$this->assertNotNull($user);
		$quota = $user->getQuota();
		$user->setQuota('1 B');
		try {
			$answer = $this->during($session, self::SAVE_AS, fn () => $this->change(['permissions' => 1]));
		} finally {
			$user->setQuota($quota);
		}

		$this->assertSame(507, $answer, 'PutRelativeFile');
		$this->assertCopy(null);
	}

	private function assertCopy(?string $where): void {
		foreach (['beside' => [$this->u1, '/reports/copy.odt'], 'own' => [$this->u2, '/copy.odt']] as $place => [$uid, $path]) {
			$exists = $this->davFileId($uid, $path) !== null;
			$this->assertSame($place === $where, $exists, $place);
			if ($exists) {
				$this->assertSame('saved', $this->davContent($uid, $path));
			}
		}
	}

	private function sessionOn(string $path, bool $link): WopiSession {
		$this->share = $this->share($this->u1, ['path' => $path, 'permissions' => $path === self::PATH ? 3 : 15]
			+ ($link ? ['shareType' => 3] : ['shareType' => 0, 'shareWith' => $this->u2]));
		$editor = EditorProfile::euroOffice();
		if (!$link) {
			return $this->open($this->u2, $this->fileId, $editor);
		}
		return $this->openShare((string)$this->share['token'], $editor, $path === self::PATH ? null : '/owner-name.odt');
	}

	/** @param ?array<string, int|string> $change */
	private function change(?array $change): void {
		$change === null ? $this->unshare($this->u1, $this->share['id']) : $this->updateShare($this->u1, $this->share['id'], $change);
	}

	private function reports(): Folder {
		$folder = $this->userFolder($this->u1)->get('/reports');
		$this->assertInstanceOf(Folder::class, $folder);
		return $folder;
	}

	private function move(string $from, string $to): void {
		$home = '/remote.php/dav/files/' . $this->u1;
		$this->assertStatus(201, static::$http->request('MOVE', $home . $from, ['auth' => [$this->u1, self::PASSWORD], 'headers' => ['Destination' => self::baseUrl() . $home . $to]]), 'the owner moves the document');
	}

	/** To 1 MB, which a save of 300 kB fits until fillOwnersRoom(). */
	private function limitOwnersRoom(): void {
		$owner = Server::get(IUserManager::class)->get($this->u1);
		$this->assertNotNull($owner);
		$owner->setQuota('1 MB');
	}

	private function fillOwnersRoom(): void {
		$this->assertStatus(201, static::$http->put('/remote.php/dav/files/' . $this->u1 . '/upload.bin', ['auth' => [$this->u1, self::PASSWORD], 'body' => random_bytes(850_000)]), 'the owner uploads something else');
	}

	/**
	 * Send a Save As that has to wait for $folder, with $meanwhile run during the wait, and return the
	 * status it is answered with.
	 *
	 * @param \Closure(): void $meanwhile
	 */
	private function copyWaitingFor(Folder $folder, WopiSession $session, \Closure $meanwhile, string $body = 'saved'): int {
		[$copied] = $this->whileFolderHeld($folder, [static fn (Client $client): PromiseInterface => $session->through($client)->putRelativeAsync($body, 'copy.odt')], $meanwhile);
		return $copied->getStatusCode();
	}

	/**
	 * Send a save, with $meanwhile run while its body arrives, and return the status it is answered with.
	 *
	 * @param array<string, string> $headers
	 * @param \Closure(): void $meanwhile
	 */
	private function during(WopiSession $session, array $headers, \Closure $meanwhile, string $body = 'saved'): int {
		// As a new request starts: nothing read yet, and nobody logged in.
		Server::get(IUserSession::class)->setVolatileActiveUser(null);
		Server::get(ISetupManager::class)->tearDown();

		$fileId = (int)$session->fileId();
		$request = $this->createMock(RoutedRequest::class);
		$address = $this->wopiFileId($fileId);
		$request->method('__get')->willReturnCallback(static fn (string $name): ?array => $name === 'urlParams' ? ['fileId' => $address] : null);
		$request->method('getParam')->willReturnCallback(static fn (string $name): ?string => match ($name) {
			'access_token' => $session->token(),
			'fileId' => $address,
			default => null,
		});
		$request->method('getHeader')->willReturnCallback(static fn (string $name): string => $headers[$name] ?? '');
		$changed = false;
		$controller = Server::get(WopiControllerWithBody::class);
		$controller->receive($request, static function () use ($meanwhile, $body, &$changed): string {
			$meanwhile();
			$changed = true;
			return $body;
		});
		$accessToken = new AccessTokenReader($request);
		$gate = new WopiGateMiddleware(
			$request,
			$accessToken,
			new WopiTokenLookup($accessToken, Server::get(WopiMapper::class)),
			Server::get(WopiSessionAccess::class),
			Server::get(WopiAddress::class),
			Server::get(LoggerInterface::class),
			Server::get(LogThrottle::class),
		);
		$action = $headers['X-WOPI-Override'] === 'PUT' ? 'putFile' : 'executeOperation';
		$gate->beforeController($controller, $action);
		try {
			$response = $controller->$action($fileId);
		} catch (WopiRequestRefused $refused) {
			$response = $gate->afterException($controller, $action, $refused);
		}

		$this->assertInstanceOf(Response::class, $response);
		$this->assertTrue($changed, 'the save was refused before its body was read');
		return $response->getStatus();
	}
}
