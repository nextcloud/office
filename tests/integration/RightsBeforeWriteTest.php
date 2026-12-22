<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Tests\Integration;

use OCA\Office\Db\WopiMapper;
use OCA\Office\Exception\WopiRequestRefused;
use OCA\Office\Http\AccessTokenReader;
use OCA\Office\Middleware\WopiGateMiddleware;
use OCA\Office\Service\LogThrottle;
use OCA\Office\Service\WopiSessionAccess;
use OCA\Office\Service\WopiTokenLookup;
use OCP\AppFramework\Http\Response;
use OCP\Files\ISetupManager;
use OCP\IRequest;
use OCP\IUserSession;
use OCP\Server;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\LoggerInterface;

/**
 * What a session may do can change while the body of its save arrives. The save runs in this process
 * and the change over HTTP, as another request, at the moment the body is read.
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

	/** @return array<string, array{string, ?array<string, int|string>, int, ?string}> what is shared, what becomes of the share (null: removed), the answer, and who gets the copy */
	public static function copies(): array {
		$noDownloads = ['attributes' => '[{"scope":"permissions","key":"download","value":false}]'];
		return [
			'a share of the folder, unchanged' => ['/reports', ['permissions' => 15], 200, 'beside'],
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

	private function move(string $from, string $to): void {
		$home = '/remote.php/dav/files/' . $this->u1;
		$this->assertStatus(201, static::$http->request('MOVE', $home . $from, ['auth' => [$this->u1, self::PASSWORD], 'headers' => ['Destination' => self::baseUrl() . $home . $to]]), 'the owner moves the document');
	}

	/**
	 * Send a save, with $meanwhile run while its body arrives, and return the status it is answered with.
	 *
	 * @param array<string, string> $headers
	 * @param \Closure(): void $meanwhile
	 */
	private function during(WopiSession $session, array $headers, \Closure $meanwhile): int {
		// As a new request starts: nothing read yet, and nobody logged in.
		Server::get(IUserSession::class)->setVolatileActiveUser(null);
		Server::get(ISetupManager::class)->tearDown();

		$fileId = (int)$session->fileId();
		$request = $this->createMock(IRequest::class);
		$request->method('getParam')->willReturnCallback(static fn (string $name): ?string => match ($name) {
			'access_token' => $session->token(),
			'fileId' => (string)$fileId,
			default => null,
		});
		$request->method('getHeader')->willReturnCallback(static fn (string $name): string => $headers[$name] ?? '');
		$changed = false;
		$controller = Server::get(WopiControllerWithBody::class);
		$controller->receive($request, static function () use ($meanwhile, &$changed): string {
			$meanwhile();
			$changed = true;
			return 'saved';
		});
		$accessToken = new AccessTokenReader($request);
		$gate = new WopiGateMiddleware(
			$request,
			$accessToken,
			new WopiTokenLookup($accessToken, Server::get(WopiMapper::class)),
			Server::get(WopiSessionAccess::class),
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
