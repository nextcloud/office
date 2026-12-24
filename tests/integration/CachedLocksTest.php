<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Tests\Integration;

use OC\Files\Node\LazyRoot;
use OC\Files\Node\Node;
use OC\Files\SetupManager;
use OC\Lock\DBLockingProvider;
use OCA\Office\Exception\WopiRequestRefused;
use OCA\Office\Service\ReaderWait;
use OCA\Office\Service\Sleeper;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Files\File;
use OCP\Files\IRootFolder;
use OCP\IDBConnection;
use OCP\Lock\ILockingProvider;
use OCP\Lock\LockedException;
use OCP\Server;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\LoggerInterface;

/**
 * Saves with the file locks a web request has where they are kept in the database: core then holds on
 * to a shared lock until the request ends. On the command line, and so in every other test that locks
 * files in this process, it doesn't.
 */
final class CachedLocksTest extends ScenarioTestCase {
	private ?ILockingProvider $before = null;
	private DBLockingProvider $ours;

	protected function tearDown(): void {
		if ($this->before !== null) {
			$this->useLocks($this->before);
			$this->ours->releaseAll();
		}
		parent::tearDown();
	}

	/** @return array<string, array{?string}> what u1 shares with the person saving; null if that is u1 */
	public static function setups(): array {
		return ['the owner' => [null], 'a share of the folder' => ['/reports'], 'a share of the file' => ['/reports/owner-name.odt']];
	}

	#[DataProvider('setups')]
	public function testASaveLockedOutByADownloadIsWrittenOnceThatEnds(?string $shared): void {
		$this->saveWhileADownloadStarts($this->fileOfThePersonSaving($shared));

		$this->assertSame('saved', $this->davContent($this->u1, '/reports/owner-name.odt'));
	}

	/** Whether or not the save was stored: the next download must stay safe from being overwritten when the save's request ends. */
	#[DataProvider('setups')]
	public function testTheEndOfASaveLeavesTheLockOfALaterDownloadAlone(?string $shared): void {
		$file = $this->fileOfThePersonSaving($shared);
		try {
			$this->saveWhileADownloadStarts($file);
		} catch (WopiRequestRefused) {
		}

		$file->getStorage()->acquireLock($file->getInternalPath(), ILockingProvider::LOCK_SHARED, $this->locks(cached: true));
		$this->ours->releaseAll();

		$this->expectException(LockedException::class);
		$file->getStorage()->acquireLock($file->getInternalPath(), ILockingProvider::LOCK_EXCLUSIVE, $this->locks(cached: false));
	}

	private function fileOfThePersonSaving(?string $shared): File {
		$this->upload($this->u1, 'template.odt', '/reports/owner-name.odt');
		if ($shared !== null) {
			$this->share($this->u1, ['path' => $shared, 'shareType' => 0, 'shareWith' => $this->u2, 'permissions' => $shared === '/reports' ? 31 : 19]);
			// Per-user encryption stores a key for each new user, so this process has already looked for u2's shares.
			Server::get(SetupManager::class)->tearDown();
		}
		$this->ours = $this->locks(cached: true);
		$this->useLocks($this->ours);
		$file = $shared === null
			? $this->userFolder($this->u1)->get('/reports/owner-name.odt')
			: $this->userFolder($this->u2)->get($shared === '/reports' ? '/reports/owner-name.odt' : '/owner-name.odt');
		$this->assertInstanceOf(File::class, $file);
		return $file;
	}

	/** The gap between the check and the write can't be hit from outside, so the download starts in the first write. It ends during the wait. */
	private function saveWhileADownloadStarts(File $file): void {
		$download = $this->locks(cached: true);
		$sleeper = $this->createStub(Sleeper::class);
		$sleeper->method('sleep')->willReturnCallback(static fn () => $download->releaseAll());
		$writes = 0;
		(new ReaderWait($this->ours, $sleeper, Server::get(ITimeFactory::class), Server::get(LoggerInterface::class)))->whenWritable($file, false, static fn (): File => $file, static function () use ($file, $download, &$writes): void {
			if (++$writes === 1) {
				$file->getStorage()->acquireLock($file->getInternalPath(), ILockingProvider::LOCK_SHARED, $download);
			}
			$file->putContent('saved');
		});
		$this->assertSame(2, $writes, 'the download locked the first one out');
	}

	private function locks(bool $cached): DBLockingProvider {
		return new DBLockingProvider(Server::get(IDBConnection::class), Server::get(ITimeFactory::class), 3600, $cached);
	}

	/** Has this process lock files through $locks: what is built from now on, and the root folder it already has. */
	private function useLocks(ILockingProvider $locks): void {
		$this->before ??= Server::get(ILockingProvider::class);
		\OC::$server->registerService(ILockingProvider::class, static fn (): ILockingProvider => $locks);
		$root = (new \ReflectionMethod(LazyRoot::class, 'getRealFolder'))->invoke(Server::get(IRootFolder::class));
		$view = (new \ReflectionProperty(Node::class, 'view'))->getValue($root);
		(new \ReflectionProperty($view, 'lockingProvider'))->setValue($view, $locks);
	}
}
