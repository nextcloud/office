<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Tests\Integration;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\CurlMultiHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\PromiseInterface;
use OC\Lock\DBLockingProvider;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\Lock\ILockingProvider;
use OCP\Server;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Http\Message\ResponseInterface;

/**
 * RENAME_FILE to a name that is taken, on a real server: the file gets a free name and the other file stays.
 */
final class RenameFileTest extends ScenarioTestCase {
	private const USER = 0;
	private const ALL = 31;

	private function editing(string $uid, int $fileId): WopiSession {
		$editor = $this->open($uid, $fileId, EditorProfile::euroOffice());
		$this->assertStatus(200, $editor->lock(), 'LOCK');
		return $editor;
	}

	/** Empty folders for a test's files, with /<name>/doc.odt and /<name>/Taken.odt. */
	private function documents(string $name): int {
		$this->newFolder($this->u1, '/' . $name);
		$this->userFolder($this->u1)->newFile("/$name/Taken.odt", 'the other file');
		return $this->userFolder($this->u1)->newFile("/$name/doc.odt", 'the document')->getId();
	}

	public function testANameThatIsTakenGivesTheNextFreeOne(): void {
		$file = $this->documents('rename-taken');
		$editor = $this->editing($this->u1, $file);

		$response = $editor->rename('Taken');

		$this->assertStatus(200, $response, 'RENAME_FILE');
		$this->assertSame('Taken (2).odt', json_decode((string)$response->getBody(), true)['Name']);
		$this->assertSame($file, $this->davFileId($this->u1, '/rename-taken/Taken%20(2).odt'), 'the same file');
		$this->assertSame('the other file', $this->davContent($this->u1, '/rename-taken/Taken.odt'));
		$this->assertStatus(200, $editor->putFile('saved after the rename'), 'the session goes on');
	}

	/** The name it has is taken by the file itself, and stays. */
	public function testTheNameItHasStays(): void {
		$file = $this->documents('rename-same');

		$response = $this->editing($this->u1, $file)->rename('doc');

		$this->assertStatus(200, $response, 'RENAME_FILE');
		$this->assertSame('doc.odt', json_decode((string)$response->getBody(), true)['Name']);
		$this->assertSame($file, $this->davFileId($this->u1, '/rename-same/doc.odt'));
	}

	public function testAFreeNameOverTheLengthLimitIsShortened(): void {
		$file = $this->documents('rename-long');
		$long = str_repeat('a', 246);
		$this->userFolder($this->u1)->newFile("/rename-long/$long.odt", 'the other file');

		$response = $this->editing($this->u1, $file)->rename($long);

		$this->assertStatus(200, $response, 'RENAME_FILE');
		$this->assertSame(str_repeat('a', 242) . '.odt', json_decode((string)$response->getBody(), true)['Name']);
		$this->assertSame('the other file', $this->davContent($this->u1, "/rename-long/$long.odt"));
	}

	/** Through a share of the folder, the free name is found among the owner's files. */
	public function testARecipientOfTheFolderGetsTheNextFreeName(): void {
		$file = $this->documents('rename-shared');
		$this->share($this->u1, ['path' => '/rename-shared', 'shareType' => self::USER, 'shareWith' => $this->u2, 'permissions' => self::ALL]);

		$response = $this->editing($this->u2, $file)->rename('Taken');

		$this->assertStatus(200, $response, 'RENAME_FILE');
		$this->assertSame('Taken (2).odt', json_decode((string)$response->getBody(), true)['Name']);
		$this->assertSame($file, $this->davFileId($this->u1, '/rename-shared/Taken%20(2).odt'));
		$this->assertSame('the other file', $this->davContent($this->u1, '/rename-shared/Taken.odt'));
	}

	/**
	 * Moving a file writes over one that has the name. So a rename waits while another office request
	 * puts a file into the folder, and picks its name after that.
	 */
	public function testARenameWaitsForAFileBeingPutThereAndLeavesItAlone(): void {
		$file = $this->documents('rename-race');

		[$renamed] = $this->renamesWaitingWhile('rename-race', [[$this->editing($this->u1, $file), 'Arriving']], function (): void {
			$this->userFolder($this->u1)->newFile('/rename-race/Arriving.odt', 'put there meanwhile');
		});

		$this->assertStatus(200, $renamed, 'RENAME_FILE');
		$this->assertSame('Arriving (2).odt', json_decode((string)$renamed->getBody(), true)['Name']);
		$this->assertSame('put there meanwhile', $this->davContent($this->u1, '/rename-race/Arriving.odt'));
	}

	/** The session hasn't locked the document: files_lock would refuse the move otherwise. */
	public function testAFileThatTookTheDocumentsPlaceDuringTheWaitIsLeftAlone(): void {
		$file = $this->documents('rename-replaced');
		$this->newFolder($this->u1, '/rename-elsewhere');
		$editor = $this->open($this->u1, $file, EditorProfile::euroOffice());

		[$renamed] = $this->renamesWaitingWhile('rename-replaced', [[$editor, 'Wanted']], function (): void {
			$this->dav('MOVE', '/rename-replaced/doc.odt', ['headers' => ['Destination' => self::baseUrl() . '/remote.php/dav/files/' . $this->u1 . '/rename-elsewhere/doc.odt']]);
			$this->dav('PUT', '/rename-replaced/doc.odt', ['body' => 'another document']);
		});

		$this->assertStatus(409, $renamed, 'RENAME_FILE');
		$this->assertSame($file, $this->davFileId($this->u1, '/rename-elsewhere/doc.odt'), 'the document stays where it was put');
		$this->assertSame('another document', $this->davContent($this->u1, '/rename-replaced/doc.odt'));
		$this->assertNull($this->davFileId($this->u1, '/rename-replaced/Wanted.odt'));
	}

	/** @return array<string, array{array<string, int>, int}> */
	public static function lostRights(): array {
		return ['share removed' => [[], 404], 'share made read-only' => [['permissions' => 1], 403]];
	}

	/** @param array<string, int> $update what the share becomes; removed when empty */
	#[DataProvider('lostRights')]
	public function testARightLostDuringTheWaitRefusesTheRename(array $update, int $status): void {
		$file = $this->documents('rename-revoked');
		$share = $this->share($this->u1, ['path' => '/rename-revoked', 'shareType' => self::USER, 'shareWith' => $this->u2, 'permissions' => self::ALL]);

		[$renamed] = $this->renamesWaitingWhile('rename-revoked', [[$this->editing($this->u2, $file), 'Wanted']], function () use ($share, $update): void {
			$update === [] ? $this->unshare($this->u1, $share['id']) : $this->updateShare($this->u1, $share['id'], $update);
		});

		$this->assertStatus($status, $renamed, 'RENAME_FILE');
		$this->assertSame($file, $this->davFileId($this->u1, '/rename-revoked/doc.odt'));
	}

	/** Needs files_lock, which tests/run-integration.sh enables. */
	public function testAFileLockedInFilesDuringTheWaitIsNotRenamed(): void {
		$file = $this->documents('rename-files-lock');
		$this->share($this->u1, ['path' => '/rename-files-lock', 'shareType' => self::USER, 'shareWith' => $this->u2, 'permissions' => self::ALL]);
		$editor = $this->open($this->u2, $file, EditorProfile::euroOffice());

		[$renamed] = $this->renamesWaitingWhile('rename-files-lock', [[$editor, 'Wanted']], function () use ($file): void {
			$locked = static::$http->put('/ocs/v2.php/apps/files_lock/lock/' . $file, ['auth' => [$this->u1, self::PASSWORD], 'headers' => ['OCS-APIRequest' => 'true']]);
			$this->assertStatus(200, $locked, 'the owner locks the file in Files');
		});

		$this->assertStatus(409, $renamed, 'RENAME_FILE');
		$this->assertSame('', $renamed->getHeaderLine('X-WOPI-Lock'));
		$this->assertSame($file, $this->davFileId($this->u1, '/rename-files-lock/doc.odt'), 'the file keeps its name');
		$this->assertNull($this->davFileId($this->u1, '/rename-files-lock/Wanted.odt'));
	}

	public function testALockTakenOverDuringTheWaitRefusesTheRename(): void {
		$file = $this->documents('rename-relocked');
		$editor = $this->editing($this->u1, $file);
		$before = (string)$editor->lockId();

		[$renamed] = $this->renamesWaitingWhile('rename-relocked', [[$editor, 'Wanted']], function () use ($editor, $before): void {
			$this->assertStatus(200, $editor->relock('another-lock', $before), 'UnlockAndRelock');
		});

		$this->assertStatus(409, $renamed, 'RENAME_FILE');
		$this->assertSame('another-lock', $renamed->getHeaderLine('X-WOPI-Lock'));
		$this->assertSame($file, $this->davFileId($this->u1, '/rename-relocked/doc.odt'));
	}

	public function testTwoRenamesOfOneFileAtOnceBothSucceed(): void {
		$file = $this->documents('rename-twice');
		$editor = $this->editing($this->u1, $file);

		$renamed = $this->renamesWaitingWhile('rename-twice', [[$editor, 'One'], [$editor, 'Two']], static fn () => null);

		$names = [];
		foreach ($renamed as $response) {
			$this->assertStatus(200, $response, 'RENAME_FILE');
			$names[] = json_decode((string)$response->getBody(), true)['Name'];
		}
		$this->assertSame(['One.odt', 'Two.odt'], $names);
		$this->assertContains($file, [$this->davFileId($this->u1, '/rename-twice/One.odt'), $this->davFileId($this->u1, '/rename-twice/Two.odt')]);
	}

	public function testTheNextFreeNameFollowsTheAdminsRulesToo(): void {
		$file = $this->documents('rename-brackets');
		$editor = $this->editing($this->u1, $file);

		$response = $this->withForbiddenCharacters(['('], static fn (): ResponseInterface => $editor->rename('Taken'));

		$this->assertStatus(400, $response, 'RENAME_FILE');
		$this->assertNotSame('', $response->getHeaderLine('X-WOPI-InvalidFileNameError'));
		$this->assertSame($file, $this->davFileId($this->u1, '/rename-brackets/doc.odt'));
	}

	/** Core counts such a number up as a float, which never gets anywhere. */
	public function testANumberTooLongToCountUpGetsOneOfItsOwn(): void {
		$file = $this->documents('rename-number');
		foreach (['x (99999999999999999999)', 'x (1.0E+20)'] as $name) {
			$this->userFolder($this->u1)->newFile("/rename-number/$name.odt", 'the other file');
		}
		$editor = $this->editing($this->u1, $file)->through(new Client(['base_uri' => self::baseUrl(), 'http_errors' => false, 'timeout' => 20, 'handler' => $this->signing(new CurlMultiHandler())]));

		$response = $editor->rename('x (99999999999999999999)');

		$this->assertStatus(200, $response, 'RENAME_FILE');
		$this->assertSame('x (99999999999999999999) (2).odt', json_decode((string)$response->getBody(), true)['Name']);
	}

	/** Nextcloud stores a name in one Unicode spelling, so the other one leads to the same file. */
	public function testItsOwnNameInTheOtherUnicodeSpellingMovesNothing(): void {
		$this->newFolder($this->u1, '/rename-unicode');
		$file = $this->userFolder($this->u1)->newFile("/rename-unicode/Caf\u{e9}.odt", 'the document')->getId();

		$response = $this->editing($this->u1, $file)->rename((string)mb_convert_encoding("Cafe\u{301}", 'UTF-7', 'UTF-8'));

		$this->assertStatus(200, $response, 'RENAME_FILE');
		$this->assertSame("Caf\u{e9}.odt", json_decode((string)$response->getBody(), true)['Name']);
	}

	/**
	 * The answers to renames sent while another office request holds the folder, which lets go after $meanwhile.
	 *
	 * @param list<array{WopiSession, string}> $renames sessions and the names they ask for
	 * @return list<ResponseInterface>
	 */
	private function renamesWaitingWhile(string $folder, array $renames, \Closure $meanwhile): array {
		$key = 'office/put-relative/' . $this->userFolder($this->u1)->get('/' . $folder)->getId();
		$locks = new DBLockingProvider(Server::get(IDBConnection::class), Server::get(ITimeFactory::class), 3600, cacheSharedLocks: false);
		$sending = new CurlMultiHandler();
		$client = new Client(['base_uri' => self::baseUrl(), 'http_errors' => false, 'handler' => $this->signing($sending)]);

		$locks->acquireLock($key, ILockingProvider::LOCK_EXCLUSIVE);
		try {
			$responses = array_map(static fn (array $rename): PromiseInterface => $rename[0]->through($client)->renameAsync($rename[1]), $renames);
			for ($until = microtime(true) + 3; microtime(true) < $until;) {
				$sending->tick();
			}
			foreach ($responses as $response) {
				$this->assertSame('pending', $response->getState(), 'the rename waits');
			}
			$meanwhile();
		} finally {
			$locks->releaseLock($key, ILockingProvider::LOCK_EXCLUSIVE);
		}
		return array_map(static fn (PromiseInterface $response): ResponseInterface => $response->wait(), $responses);
	}

	private function signing(CurlMultiHandler $handler): HandlerStack {
		$stack = HandlerStack::create($handler);
		$stack->push(static::$editor->signingMiddleware());
		return $stack;
	}

	/**
	 * @param list<string> $characters
	 * @param \Closure(): ResponseInterface $request
	 */
	private function withForbiddenCharacters(array $characters, \Closure $request): ResponseInterface {
		$config = Server::get(IConfig::class);
		$before = $config->getSystemValue('forbidden_filename_characters', null);
		$config->setSystemValue('forbidden_filename_characters', $characters);
		try {
			self::waitForWebServerConfig();
			return $request();
		} finally {
			$before === null ? $config->deleteSystemValue('forbidden_filename_characters') : $config->setSystemValue('forbidden_filename_characters', $before);
			self::waitForWebServerConfig();
		}
	}

	/** @param array<string, mixed> $options */
	private function dav(string $method, string $path, array $options): void {
		$response = static::$http->request($method, '/remote.php/dav/files/' . $this->u1 . $path, ['auth' => [$this->u1, self::PASSWORD], ...$options]);
		$this->assertStatus(201, $response, $method . ' ' . $path);
	}
}
