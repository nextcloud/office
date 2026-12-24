<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Tests\Integration;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\CurlMultiHandler;
use GuzzleHttp\Promise\PromiseInterface;
use OC\Lock\DBLockingProvider;
use OCA\Office\Db\PostponedSaves;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Constants;
use OCP\Files\File;
use OCP\Files\Lock\ILock;
use OCP\Files\Lock\ILockManager;
use OCP\Files\Lock\LockContext;
use OCP\Files\Lock\NoLockProviderException;
use OCP\Files\Node;
use OCP\IDBConnection;
use OCP\ITempManager;
use OCP\IUserManager;
use OCP\Lock\ILockingProvider;
use OCP\PreConditionNotMetException;
use OCP\Server;
use OCP\Share\IManager;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Http\Message\ResponseInterface;

/**
 * A save that arrives while the file is in use: u1 owns it, and in most tests
 * someone else edits it through a share.
 */
final class SaveWhileReadingTest extends ScenarioTestCase {
	/** Larger than the socket buffers, so that the server is still sending while the reader pauses. */
	private const int SIZE = 30 * 1024 * 1024;

	/** What the last save sent. */
	private string $body = '';

	/** Some of these saves never come again; the setup check would go on showing them. */
	protected function tearDown(): void {
		Server::get(PostponedSaves::class)->forgetExpired(time() + 2 * PostponedSaves::KEPT);
		parent::tearDown();
	}

	public function testASaveDuringAShortDownloadIsWrittenOnceItEnds(): void {
		$this->userFolder($this->u1)->newFolder('/reports');
		$file = $this->userFolder($this->u1)->newFile('/reports/owner-name.odt', random_bytes(self::SIZE));
		$this->share($this->u1, ['path' => '/reports/owner-name.odt', 'shareType' => 0, 'shareWith' => $this->u2, 'permissions' => 19]);
		$recipientFileId = $this->davFileId($this->u2, '/owner-name.odt');
		$this->assertNotNull($recipientFileId);
		$session = $this->open($this->u2, $recipientFileId, EditorProfile::euroOffice());
		$info = json_decode((string)$session->checkFileInfo()->getBody(), true);
		$this->assertSame(200, $session->lock()->getStatusCode());

		$versions = $this->davVersions($this->u1, $file->getId());

		$save = [$this->wopiContentsUrl((int)$session->fileId(), $session->token()), [
			'X-WOPI-Override' => 'PUT',
			'X-WOPI-Lock' => (string)$session->lockId(),
			'X-LOOL-WOPI-Timestamp' => $info['LastModifiedTime'],
		]];
		[$received, $response] = $this->whileDownloading($this->u1, '/reports/owner-name.odt', $save);

		$this->assertStatus(200, $response, 'PutFile');
		$this->assertSame(self::SIZE, $received, 'the download was not cut short');
		$this->assertSame($this->body, $this->davContent($this->u1, '/reports/owner-name.odt'));
		// With per-user keys, a recipient's save adds no version: one of the limits in docs/how-it-works.md.
		if (!$this->hasPerUserKeys()) {
			$this->assertCount(count($versions) + 1, $this->davVersions($this->u1, $file->getId()), 'one version more, whatever the number of tries');
		}
	}

	/** @return array<string, array{string}> how the person saving reaches u1's /reports/owner-name.odt */
	public static function setups(): array {
		return [
			'the owner' => ['owner'],
			'a share of the folder' => ['folder share'],
			'a share of the file' => ['file share'],
			'a link to the folder' => ['folder link'],
			'a link to the file' => ['file link'],
		];
	}

	#[DataProvider('setups')]
	public function testAChangeDuringTheWaitIsNotOverwritten(string $setup): void {
		[$file, , $save] = $this->openInCollabora($setup);

		$response = $this->whileLocked($file, ILockingProvider::LOCK_SHARED, $save, fn () => $this->change($file));

		$this->assertStatus(409, $response, 'PutFile');
		$this->assertSame(['COOLStatusCode' => 1010], json_decode((string)$response->getBody(), true));
		$this->assertSame('changed meanwhile', $this->davContent($this->u1, '/reports/owner-name.odt'));
	}

	/** The change can be a newer save of the same session. */
	#[DataProvider('setups')]
	public function testAWaitingSaveFromEuroOfficeDoesNotReplaceANewerOne(string $setup): void {
		[$file, , $save] = $this->openIn(EditorProfile::euroOffice(), $setup);

		$response = $this->whileLocked($file, ILockingProvider::LOCK_SHARED, $save, fn () => $this->change($file));

		$this->assertStatus(409, $response, 'PutFile');
		$this->assertSame('changed meanwhile', $this->davContent($this->u1, '/reports/owner-name.odt'));
	}

	/** A restored version is older than the file was when the save arrived. */
	public function testAWaitingSaveFromEuroOfficeDoesNotReplaceARestoredVersion(): void {
		[$file, , $save] = $this->openIn(EditorProfile::euroOffice(), 'owner');

		$response = $this->whileLocked($file, ILockingProvider::LOCK_SHARED, $save, fn () => $this->change($file, -3600));

		$this->assertStatus(409, $response, 'PutFile');
		$this->assertSame('changed meanwhile', $this->davContent($this->u1, '/reports/owner-name.odt'));
	}

	/** The room can be gone by the end of the wait: the document must not be cut off where the quota ends. */
	#[DataProvider('setups')]
	public function testASaveThatNoLongerFitsAfterTheWaitLeavesTheDocumentAlone(string $setup): void {
		$owner = Server::get(IUserManager::class)->get($this->u1);
		$this->assertNotNull($owner);
		$owner->setQuota('1 MB');
		[$file, , $save] = $this->openIn(EditorProfile::euroOffice(), $setup);

		$response = $this->whileLocked($file, ILockingProvider::LOCK_SHARED, $save, function (): void {
			$put = static::$http->put('/remote.php/dav/files/' . $this->u1 . '/upload.bin', ['auth' => [$this->u1, self::PASSWORD], 'body' => random_bytes(850_000)]);
			$this->assertSame(201, $put->getStatusCode(), 'the owner uploads something else');
		}, size: 300_000);

		$this->assertStatus(507, $response, 'PutFile');
		$this->assertSame(self::fixture('template.odt'), $this->davContent($this->u1, '/reports/owner-name.odt'));
	}

	/** It contains everything its session saved before, and Euro-Office doesn't send it again. */
	#[DataProvider('setups')]
	public function testASaveSentOnClosingIsWrittenAfterANewerOneToo(string $setup): void {
		[$file, , $save] = $this->openIn(EditorProfile::euroOffice(), $setup);
		$save[1]['X-LOOL-WOPI-IsExitSave'] = 'true';

		$response = $this->whileLocked($file, ILockingProvider::LOCK_SHARED, $save, fn () => $this->change($file));

		$this->assertStatus(200, $response, 'PutFile');
		$this->assertSame($this->body, $this->davContent($this->u1, '/reports/owner-name.odt'));
	}

	/** @return array<string, array{float}> how many seconds into the earlier save's wait the closing one arrives */
	public static function arrivals(): array {
		return ['at its start' => [0.0], 'in the middle' => [2.0], 'near its end' => [3.5]];
	}

	/** Euro-Office doesn't wait for the answer to an earlier save, and either can get to the file first. */
	#[DataProvider('arrivals')]
	public function testOfTwoWaitingSavesTheClosingOneIsWhatStays(float $after): void {
		[$file, , $save] = $this->openIn(EditorProfile::euroOffice(), 'file share');
		$closing = $save;
		$closing[1]['X-LOOL-WOPI-IsExitSave'] = 'true';
		$closed = null;

		$earlier = $this->whileLocked($file, ILockingProvider::LOCK_SHARED, $save, function () use (&$closed, $closing, $after): void {
			usleep((int)($after * 1_000_000));
			$closed = $this->sendUntilItWaits($closing);
		});

		$this->assertStatus(200, $closed?->wait(), 'the closing PutFile');
		$this->assertContains($earlier->getStatusCode(), [200, 409, 503], 'written before the closing one, or not at all');
		$this->assertSame($this->body, $this->davContent($this->u1, '/reports/owner-name.odt'));
	}

	/** A large file on slow storage. Euro-Office 9.3.10 doesn't send the closing save again (read), and nobody would be told. */
	public function testTheClosingSaveWaitsLongerThanUsualForAnotherSaveBeingWritten(): void {
		[$file, , $save] = $this->openIn(EditorProfile::euroOffice(), 'file share');
		$save[1]['X-LOOL-WOPI-IsExitSave'] = 'true';

		$response = $this->whileAnotherSaveIsWritten($file, $save, seconds: 7);

		$this->assertStatus(200, $response, 'the closing PutFile');
		$this->assertSame($this->body, $this->davContent($this->u1, '/reports/owner-name.odt'));
	}

	public function testAnyOtherSaveDoesNotWaitLongerForOneBeingWritten(): void {
		[$file, , $save] = $this->openIn(EditorProfile::euroOffice(), 'file share');

		$this->assertStatus(503, $this->whileAnotherSaveIsWritten($file, $save, seconds: 7), 'PutFile');
	}

	/** Refused because the file changed, on a timed save say: the closing save has the same text and an even older time. */
	public function testTheClosingSaveStoresWhatARefusedOneCouldNot(): void {
		[$file, , $save] = $this->openIn(EditorProfile::euroOffice(), 'file share');
		$this->assertStatus(409, $this->whileLocked($file, ILockingProvider::LOCK_SHARED, $save, fn () => $this->change($file)), 'the earlier PutFile');

		$closing = static::$http->post($save[0], ['headers' => ['X-LOOL-WOPI-IsExitSave' => 'true'] + $save[1], 'body' => 'all of the text']);

		$this->assertStatus(200, $closing, 'the closing PutFile');
		$this->assertSame('all of the text', $this->davContent($this->u1, '/reports/owner-name.odt'));
	}

	public function testASecondSaveIsToldToComeAgainWhileOneWaits(): void {
		[$file, , $save] = $this->openIn(EditorProfile::euroOffice(), 'file share');
		$first = '';

		$response = $this->whileLocked($file, ILockingProvider::LOCK_SHARED, $save, function () use ($save, &$first): void {
			$first = $this->body;
			$started = microtime(true);
			$second = static::$http->post($save[0], ['headers' => $save[1], 'body' => 'second']);
			$this->assertStatus(503, $second, 'the second PutFile');
			$this->assertSame('5', $second->getHeaderLine('Retry-After'));
			$this->assertFalse($second->hasHeader('X-WOPI-Lock'), 'it is no lock conflict');
			$this->assertLessThan(3, microtime(true) - $started, 'it did not wait');
		});

		$this->assertStatus(200, $response, 'the first PutFile');
		$this->assertSame($first, $this->davContent($this->u1, '/reports/owner-name.odt'));
	}

	public function testASaveIsToldToComeAgainWhenTheDownloadTakesTooLong(): void {
		[$file, , $save] = $this->openIn(EditorProfile::euroOffice(), 'file share');

		$response = $this->whileLocked($file, ILockingProvider::LOCK_SHARED, $save, static fn () => sleep(6));

		$this->assertStatus(503, $response, 'PutFile');
		$this->assertSame('5', $response->getHeaderLine('Retry-After'));
		$this->assertSame(self::fixture('template.odt'), $this->davContent($this->u1, '/reports/owner-name.odt'));
		$again = static::$http->post($save[0], ['headers' => $save[1], 'body' => 'sent again']);
		$this->assertStatus(200, $again, 'the same PutFile, sent again');
	}

	/** Past the lock this test holds and office's own in Files, as a writer does between two of the save's tries. */
	private function change(File $file, int $seconds = 60): void {
		$storage = $file->getStorage();
		$path = $file->getInternalPath();
		$write = static function () use ($storage, $path, $seconds): void {
			$storage->file_put_contents($path, 'changed meanwhile');
			$storage->touch($path, time() + $seconds);
			$storage->getUpdater()->update($path, time() + $seconds);
		};
		// Read back here and not over HTTP: a slow server can take longer for that than the save waits.
		$stored = $this->withKeysOf($this->u1, self::PASSWORD, static function () use ($file, $write, $storage, $path): string|false {
			try {
				Server::get(ILockManager::class)->runInScope(new LockContext($file, ILock::TYPE_APP, 'office'), $write);
			} catch (NoLockProviderException|PreConditionNotMetException) {
				$write();
			}
			return $storage->file_get_contents($path);
		});
		$this->assertSame('changed meanwhile', $stored, 'the change is stored while the save waits');
	}

	/** @return array<string, array{string}> */
	public static function shares(): array {
		return array_diff_key(self::setups(), ['the owner' => true]);
	}

	#[DataProvider('shares')]
	public function testAShareMadeReadOnlyDuringTheWaitRefusesTheSave(string $setup): void {
		[$file, $share, $save] = $this->openInCollabora($setup);

		// Not over HTTP: a slow server can take longer for that than the save waits.
		$shares = Server::get(IManager::class);
		$readOnly = $shares->getShareById('ocinternal:' . $share['id'])->setPermissions(Constants::PERMISSION_READ);

		$response = $this->whileLocked($file, ILockingProvider::LOCK_SHARED, $save, static fn () => $shares->updateShare($readOnly));

		$this->assertStatus(403, $response, 'PutFile');
		$this->assertSame(self::fixture('template.odt'), $this->davContent($this->u1, '/reports/owner-name.odt'));
	}

	/** Its folder is being moved, say. */
	public function testASaveToASharedFileWaitsForItsOwnersFolder(): void {
		[, , $save] = $this->openInCollabora('file share');

		$response = $this->whileLocked($this->userFolder($this->u1)->get('/reports'), ILockingProvider::LOCK_EXCLUSIVE, $save);

		$this->assertStatus(200, $response, 'PutFile');
		$this->assertSame($this->body, $this->davContent($this->u1, '/reports/owner-name.odt'));
	}

	/** @return array{File, ?array<string, mixed>, array{string, array<string, string>}} u1's file, the share if any, and the save: its URL and headers */
	private function openInCollabora(string $setup): array {
		return $this->openIn(EditorProfile::collabora(), $setup);
	}

	/** @return array{File, ?array<string, mixed>, array{string, array<string, string>}} as openInCollabora() */
	private function openIn(EditorProfile $editor, string $setup): array {
		$this->userFolder($this->u1)->newFolder('/reports');
		$file = $this->upload($this->u1, 'template.odt', '/reports/owner-name.odt');
		[$shared, $permissions] = str_starts_with($setup, 'folder') ? ['/reports', 15] : ['/reports/owner-name.odt', 3];
		$share = match (true) {
			$setup === 'owner' => null,
			str_ends_with($setup, 'link') => $this->share($this->u1, ['path' => $shared, 'shareType' => 3, 'permissions' => $permissions]),
			default => $this->share($this->u1, ['path' => $shared, 'shareType' => 0, 'shareWith' => $this->u2, 'permissions' => $permissions]),
		};
		$session = match ($setup) {
			'owner' => $this->open($this->u1, $file, $editor),
			'folder share', 'file share' => $this->open($this->u2, $file->getId(), $editor),
			'folder link' => $this->openShare($share['token'], $editor, '/owner-name.odt'),
			'file link' => $this->openShare($share['token'], $editor),
		};
		$info = json_decode((string)$session->checkFileInfo()->getBody(), true);
		$this->assertSame(200, $session->lock()->getStatusCode());
		return [$file, $share, [$this->wopiContentsUrl((int)$session->fileId(), $session->token()), [
			'X-WOPI-Override' => 'PUT',
			'X-WOPI-Lock' => (string)$session->lockId(),
			$editor->timestampHeader => $info['LastModifiedTime'],
		]]];
	}

	/**
	 * Sends a save while this process holds a lock, runs $meanwhile once the save is waiting, then lets go.
	 *
	 * @param array{string, array<string, string>} $save
	 * @param \Closure(): void $meanwhile
	 */
	private function whileLocked(Node $node, int $lock, array $save, ?\Closure $meanwhile = null, int $size = 0): ResponseInterface {
		// As the web server keeps its locks: the server's test bootstrap has this process keep them in memory.
		$locks = new DBLockingProvider(Server::get(IDBConnection::class), Server::get(ITimeFactory::class), 3600, cacheSharedLocks: false);
		$node->getStorage()->acquireLock($node->getInternalPath(), $lock, $locks);
		try {
			$response = $this->sendUntilItWaits($save, $size);
			$meanwhile?->__invoke();
		} finally {
			$node->getStorage()->releaseLock($node->getInternalPath(), $lock, $locks);
		}
		return $response->wait();
	}

	/**
	 * Sends a save while this process holds what a save holds during its write.
	 *
	 * @param array{string, array<string, string>} $save
	 */
	private function whileAnotherSaveIsWritten(File $file, array $save, int $seconds): ResponseInterface {
		$locks = new DBLockingProvider(Server::get(IDBConnection::class), Server::get(ITimeFactory::class), 3600, cacheSharedLocks: false);
		$key = 'office/saving/' . $file->getId();
		$locks->acquireLock($key, ILockingProvider::LOCK_EXCLUSIVE);
		try {
			return $this->whileLocked($file, ILockingProvider::LOCK_EXCLUSIVE, $save, static function () use ($locks, $key, $seconds): void {
				sleep($seconds);
				$locks->releaseLock($key, ILockingProvider::LOCK_EXCLUSIVE);
			});
		} finally {
			$locks->releaseLock($key, ILockingProvider::LOCK_EXCLUSIVE);
		}
	}

	/**
	 * Sends a save and returns once it waits for the file. The server copies the body to a temporary
	 * file just before it tries the lock, so that copy shows how far it is, however slow it is.
	 *
	 * @param array{string, array<string, string>} $save
	 */
	private function sendUntilItWaits(array $save, int $size = 0): PromiseInterface {
		$sending = new CurlMultiHandler();
		$http = new Client(['base_uri' => self::baseUrl(), 'http_errors' => false, 'handler' => $this->signing($sending)]);
		$this->body = str_pad('saved ' . bin2hex(random_bytes(8)), $size, '.');
		$copies = Server::get(ITempManager::class)->getTempBaseDir() . '/oc_tmp_*';

		$response = $http->postAsync($save[0], ['headers' => $save[1], 'body' => $this->body]);
		$copied = false;
		for ($until = microtime(true) + 30; !$copied && microtime(true) < $until && $response->getState() === 'pending';) {
			$sending->tick();
			$copied = in_array($this->body, array_map(static fn (string $copy): string|false => @file_get_contents($copy), glob($copies) ?: []), true);
		}
		// From the copy to the first try of the lock.
		for ($until = microtime(true) + 0.5; microtime(true) < $until;) {
			$sending->tick();
		}
		$this->assertSame('pending', $response->getState(), 'the save waits');
		$this->assertTrue($copied, 'the save got as far as its body');
		return $response;
	}

	/**
	 * Sends a save while another process downloads a file, pausing after its first bytes until the
	 * save waits. Returns how many bytes that process received, and the answer to the save.
	 *
	 * @param array{string, array<string, string>} $save
	 * @return array{int, ResponseInterface}
	 */
	private function whileDownloading(string $uid, string $path, array $save): array {
		$reader = <<<'PHP'
			[, $url, $auth] = $argv;
			$in = fopen($url, 'rb', false, stream_context_create(['http' => ['header' => 'Authorization: Basic ' . $auth]]));
			$received = strlen(fread($in, 8192));
			echo "reading\n";
			fgets(STDIN);
			while (!feof($in)) {
				$received += strlen(fread($in, 65536));
			}
			echo $received, "\n";
			PHP;
		$process = proc_open(
			[PHP_BINARY, '-r', $reader, '--', self::baseUrl() . '/remote.php/dav/files/' . $uid . $path, base64_encode($uid . ':' . self::PASSWORD)],
			[0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => STDERR],
			$pipes,
		);
		$this->assertIsResource($process);
		try {
			$this->assertSame("reading\n", fgets($pipes[1]));
			$response = $this->sendUntilItWaits($save);
			fwrite($pipes[0], "go on\n");
			return [(int)fgets($pipes[1]), $response->wait()];
		} finally {
			fclose($pipes[0]);
			fclose($pipes[1]);
			proc_terminate($process);
			proc_close($process);
		}
	}
}
