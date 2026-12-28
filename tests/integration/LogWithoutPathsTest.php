<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Tests\Integration;

use OC\Lock\DBLockingProvider;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Files\File;
use OCP\Files\Lock\ILock;
use OCP\Files\Lock\ILockManager;
use OCP\Files\Lock\LockContext;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\Lock\ILockingProvider;
use OCP\Server;

/**
 * A refused save or rename is logged with the file's ID and the reason, but not with the names of u1's files:
 * the whole line counts, as core adds an exception's message and the arguments in its trace.
 */
final class LogWithoutPathsTest extends ScenarioTestCase {
	private const string FOLDER = 'secret-folder';

	private File $file;
	private WopiSession $session;

	protected function setUp(): void {
		parent::setUp();
		$this->newFolder($this->u1, '/' . self::FOLDER);
		$this->file = $this->upload($this->u1, 'template.odt', '/' . self::FOLDER . '/secret-name.odt');
		$this->share($this->u1, ['path' => '/' . self::FOLDER, 'shareType' => 0, 'shareWith' => $this->u2, 'permissions' => 15]);
		$this->session = $this->open($this->u2, $this->file->getId(), EditorProfile::collabora());
		$this->session->checkFileInfo();
	}

	public function testASaveOfAFileInUse(): void {
		$this->assertStatus(200, $this->session->lock(), 'LOCK');

		$line = $this->warningDuring(fn () => $this->whileRead(fn () => $this->assertStatus(503, $this->session->putFile('new'), 'PutFile')));

		$this->assertStringContainsString('with 503: The file is in use', $line);
		$this->assertStringContainsString('LockedException', $line);
	}

	/** Needs files_lock, as the next one does. */
	public function testASaveOfAFileLockedInFiles(): void {
		$this->assertStatus(200, $this->session->lock(), 'LOCK');
		$this->lockInFiles();

		$line = $this->warningDuring(fn () => $this->assertStatus(409, $this->session->putFile('new'), 'PutFile'));

		$this->assertStringContainsString('locked in Files by another user or app', $line);
		$this->assertStringContainsString('LockedException', $line);
	}

	public function testARenameOfAFileInUse(): void {
		$line = $this->warningDuring(fn () => $this->whileRead(fn () => $this->assertStatus(409, $this->session->rename('secret-new-name'), 'RENAME_FILE')));

		$this->assertStringContainsString('LockedException', $line);
	}

	/** In the place of the lock that office holds there while the document is open. */
	private function lockInFiles(): void {
		$locks = Server::get(ILockManager::class);
		$locks->unlock(new LockContext($this->file, ILock::TYPE_APP, 'office'));
		$locks->lock(new LockContext($this->file, ILock::TYPE_USER, $this->u1));
	}

	private function whileRead(\Closure $do): void {
		$locks = new DBLockingProvider(Server::get(IDBConnection::class), Server::get(ITimeFactory::class), 3600, cacheSharedLocks: false);
		$this->file->getStorage()->acquireLock($this->file->getInternalPath(), ILockingProvider::LOCK_SHARED, $locks);
		try {
			$do();
		} finally {
			$this->file->getStorage()->releaseLock($this->file->getInternalPath(), ILockingProvider::LOCK_SHARED, $locks);
		}
	}

	/** The one warning office logs meanwhile, as it is in the log file. */
	private function warningDuring(\Closure $do): string {
		$config = Server::get(IConfig::class);
		$log = $config->getSystemValueString('logfile', $config->getSystemValueString('datadirectory') . '/nextcloud.log');
		$before = is_file($log) ? (int)filesize($log) : 0;

		$do();

		$lines = array_filter(explode("\n", (string)file_get_contents($log, offset: $before)), static function (string $line): bool {
			$entry = json_decode($line, true);
			return is_array($entry) && $entry['app'] === 'office' && $entry['level'] >= 2;
		});
		$this->assertCount(1, $lines);
		$line = (string)reset($lines);
		$this->assertStringContainsString('file ' . $this->file->getId(), $line);
		$this->assertStringNotContainsString('secret-', $line);
		return $line;
	}
}
