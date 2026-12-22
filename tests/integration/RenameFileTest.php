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
use OC\Lock\DBLockingProvider;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\Lock\ILockingProvider;
use OCP\Server;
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

	/**
	 * Moving a file writes over one that has the name. So a rename waits while another office request
	 * puts a file into the folder, and picks its name after that.
	 */
	public function testARenameWaitsForAFileBeingPutThereAndLeavesItAlone(): void {
		$file = $this->documents('rename-race');
		$editor = $this->editing($this->u1, $file);
		$key = 'office/put-relative/' . $this->userFolder($this->u1)->get('/rename-race')->getId();
		$locks = new DBLockingProvider(Server::get(IDBConnection::class), Server::get(ITimeFactory::class), 3600, cacheSharedLocks: false);
		$sending = new CurlMultiHandler();

		$locks->acquireLock($key, ILockingProvider::LOCK_EXCLUSIVE);
		try {
			$response = $editor->through(new Client(['base_uri' => self::baseUrl(), 'http_errors' => false, 'handler' => $this->signing($sending)]))->renameAsync('Arriving');
			for ($until = microtime(true) + 3; microtime(true) < $until;) {
				$sending->tick();
			}
			$this->assertSame('pending', $response->getState(), 'the rename waits');
			$this->userFolder($this->u1)->newFile('/rename-race/Arriving.odt', 'put there meanwhile');
		} finally {
			$locks->releaseLock($key, ILockingProvider::LOCK_EXCLUSIVE);
		}
		$renamed = $response->wait();

		$this->assertStatus(200, $renamed, 'RENAME_FILE');
		$this->assertSame('Arriving (2).odt', json_decode((string)$renamed->getBody(), true)['Name']);
		$this->assertSame('put there meanwhile', $this->davContent($this->u1, '/rename-race/Arriving.odt'));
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
}
