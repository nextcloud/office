<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * A WOPI lock shows in Files as files_lock's app lock owned by office: other writers get 423 while
 * a session holds it. Needs files_lock enabled.
 */

namespace OCA\Office\Tests\Integration;

use OCA\Office\BackgroundJob\ReleaseExpiredLocksJob;
use OCP\App\Events\AppDisableEvent;
use OCP\App\IAppManager;
use OCP\BackgroundJob\IJobList;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IDBConnection;
use OCP\Server;

final class FilesLockMirrorTest extends ScenarioTestCase {
	protected function setUp(): void {
		parent::setUp();
		$this->assertTrue(Server::get(IAppManager::class)->isEnabledForAnyone('files_lock'), 'files_lock is enabled');
	}

	public function testAWopiLockKeepsOtherWritersOutUntilUnlock(): void {
		$editor = $this->openAsRecipient('mirror-unlock.odt');

		$this->assertStatus(200, $editor->lock(), 'LOCK');
		$this->assertStatus(423, $this->ownerWrites('mirror-unlock.odt'), 'owner writes over WebDAV while the session holds the lock');
		$this->assertStatus(200, $editor->putFile('saved by the editor', lockFirst: false), 'PutFile under the lock');
		$this->assertStatus(200, $editor->unlock(), 'UNLOCK');
		$this->assertStatus(204, $this->ownerWrites('mirror-unlock.odt'), 'owner writes over WebDAV after UNLOCK');
	}

	public function testALockInFilesByAnotherUserRefusesTheWopiLock(): void {
		$editor = $this->openAsRecipient('mirror-taken.odt');
		$fileId = $this->davFileId($this->u1, '/mirror-taken.odt');
		$this->ocsLock($this->u1, (int)$fileId);

		$locked = $editor->lock();

		$this->assertStatus(409, $locked, 'LOCK while the owner holds a Files lock');
		$this->assertSame('', $locked->getHeaderLine('X-WOPI-Lock'));
		$this->assertSame('', $editor->getLock()->getHeaderLine('X-WOPI-Lock'), 'no WOPI lock is left behind');
	}

	/** Office's lock in Files can go while the session lives: an administrator can remove it. */
	public function testASaveDoesNotWaitForALockThatSomeoneSetInFiles(): void {
		// Under the same name for both: files_lock misses the lock when the recipient has renamed the share.
		$file = $this->upload($this->u1, 'template.odt', '/mirror-save.odt');
		$fileId = $file->getId();
		$this->share($this->u1, ['path' => '/mirror-save.odt', 'shareType' => 0, 'shareWith' => $this->u2, 'permissions' => 19]);
		$editor = $this->open($this->u2, $file, EditorProfile::euroOffice());
		$this->assertStatus(200, $editor->lock(), 'LOCK');
		$qb = Server::get(IDBConnection::class)->getQueryBuilder();
		$qb->delete('files_lock')->where($qb->expr()->eq('file_id', $qb->createNamedParameter($fileId)))->executeStatement();
		$this->ocsLock($this->u1, $fileId);

		$started = microtime(true);
		$refused = $editor->putFile('saved by the editor', lockFirst: false);

		$this->assertStatus(409, $refused, 'PutFile while the owner holds a Files lock');
		$this->assertSame([''], $refused->getHeader('X-WOPI-Lock'), 'there, and empty');
		$this->assertSame('', $refused->getHeaderLine('Retry-After'));
		$this->assertLessThan(3, microtime(true) - $started, 'answered without the 5 s wait');
		$this->assertStringNotContainsString('saved by the editor', (string)static::$http->get('/remote.php/dav/files/' . $this->u1 . '/mirror-save.odt', ['auth' => [$this->u1, self::PASSWORD]])->getBody());
	}

	public function testTheEditorsOwnLockInFilesKeepsThemEditing(): void {
		$editor = $this->openAsRecipient('mirror-own.odt');
		$this->ocsLock($this->u2, (int)$editor->fileId());

		$this->assertCheckFileInfo($editor, ['UserCanWrite' => '1']);
		$this->assertStatus(200, $editor->lock(), 'LOCK while the editor holds a Files lock of their own');
		$this->assertStatus(200, $editor->putFile('saved under my own lock', lockFirst: false), 'PutFile');
		$this->assertStatus(200, $editor->unlock(), 'UNLOCK');
		$this->assertStatus(423, $this->ownerWrites('mirror-own.odt'), 'the editor\'s own Files lock is still there');
	}

	public function testAFileLockedInFilesByAnotherUserIsNotRenamed(): void {
		$this->newFolder($this->u1, '/mirror-shared');
		$file = $this->upload($this->u1, 'template.odt', '/mirror-shared/doc.odt');
		$this->share($this->u1, ['path' => '/mirror-shared', 'shareType' => 0, 'shareWith' => $this->u2, 'permissions' => 31]);
		$editor = $this->open($this->u2, $file, EditorProfile::euroOffice());
		$this->ocsLock($this->u1, $file->getId());

		$refused = $editor->rename('renamed');

		$this->assertStatus(409, $refused, 'RENAME_FILE while the owner holds a Files lock');
		$this->assertSame('', $refused->getHeaderLine('X-WOPI-Lock'));
		$this->assertSame($file->getId(), $this->davFileId($this->u1, '/mirror-shared/doc.odt'), 'the file keeps its name');
	}

	public function testThisAppsOwnLockInFilesLetsTheSessionRenameTheFile(): void {
		$this->newFolder($this->u1, '/mirror-shared');
		$file = $this->upload($this->u1, 'template.odt', '/mirror-shared/doc.odt');
		$this->share($this->u1, ['path' => '/mirror-shared', 'shareType' => 0, 'shareWith' => $this->u2, 'permissions' => 31]);
		$editor = $this->open($this->u2, $file, EditorProfile::euroOffice());
		$this->assertStatus(200, $editor->lock(), 'LOCK');

		$this->assertStatus(200, $editor->rename('renamed'), 'RENAME_FILE');
		$this->assertSame($file->getId(), $this->davFileId($this->u1, '/mirror-shared/renamed.odt'));
	}

	public function testAnExpiredWopiLockIsReleasedInFiles(): void {
		$editor = $this->openAsRecipient('mirror-expired.odt');
		$this->assertStatus(200, $editor->lock(), 'LOCK');
		$this->assertStatus(423, $this->ownerWrites('mirror-expired.odt'), 'owner writes while the lock is live');
		$this->expireWopiLock((int)$editor->fileId());

		$job = Server::get(ReleaseExpiredLocksJob::class);
		$job->start(Server::get(IJobList::class));

		$this->assertStatus(204, $this->ownerWrites('mirror-expired.odt'), 'owner writes once the job has run');
	}

	public function testDisablingOfficeReleasesItsLocksInFiles(): void {
		$editor = $this->openAsRecipient('mirror-disable.odt');
		$this->assertStatus(200, $editor->lock(), 'LOCK');
		$this->assertStatus(423, $this->ownerWrites('mirror-disable.odt'), 'owner writes while office is enabled');

		// The event core dispatches when an app is disabled; disabling office itself would stop the suite.
		Server::get(IEventDispatcher::class)->dispatchTyped(new AppDisableEvent('office'));

		$this->assertStatus(204, $this->ownerWrites('mirror-disable.odt'), 'owner writes once office is disabled');
		$this->assertNotSame('', $editor->getLock()->getHeaderLine('X-WOPI-Lock'), 'office keeps its own lock row');
	}

	public function testTheOpenDocumentItselfCanNotBeDeleted(): void {
		$editor = $this->openAsRecipient('mirror-delete.odt');
		$this->assertStatus(200, $editor->lock(), 'LOCK');

		$deleted = static::$http->delete('/remote.php/dav/files/' . $this->u1 . '/mirror-delete.odt', ['auth' => [$this->u1, self::PASSWORD]]);

		$this->assertStatus(423, $deleted, 'owner deletes the document while it is open');
	}

	public function testDeletingTheFolderOfAnOpenDocumentLeavesNoLockInFiles(): void {
		$this->newFolder($this->u1, '/mirror-folder');
		$file = $this->upload($this->u1, 'template.odt', '/mirror-folder/doc.odt');
		$editor = $this->open($this->u1, $file, EditorProfile::euroOffice());
		$this->assertStatus(200, $editor->lock(), 'LOCK');
		$this->assertSame(1, $this->filesLocks($file->getId()), 'locked in Files while open');

		$deleted = static::$http->delete('/remote.php/dav/files/' . $this->u1 . '/mirror-folder', ['auth' => [$this->u1, self::PASSWORD]]);

		$this->assertStatus(204, $deleted, 'owner deletes the folder');
		$this->assertSame(0, $this->filesLocks($file->getId()), 'no lock in Files on the deleted document');
	}

	/** Its storage is marked unavailable for ten minutes after a failed check: files_external then mounts nothing in its place. */
	public function testALockOnAnUnavailableExternalStorageIsReleasedOnceTheStorageIsBack(): void {
		$directory = sys_get_temp_dir() . '/office-external-' . bin2hex(random_bytes(4));
		mkdir($directory);
		$this->occ('app:enable', 'files_external');
		$mountId = trim($this->occ('files_external:create', '/external', 'local', 'null::null', '-c', 'datadir=' . $directory, '--output=json'));
		try {
			$this->assertStatus(201, $this->writes($this->u1, 'external/doc.odt'), 'upload to the external storage');
			$fileId = (int)$this->davFileId($this->u1, '/external/doc.odt');
			$this->insertExpiredLockHeldInFiles($fileId, 'external/doc.odt');

			$this->markAvailable($directory, false);
			$this->runReleaseJob();
			$this->markAvailable($directory, true);
			$this->assertStatus(423, $this->writes($this->u1, 'external/doc.odt'), 'the lock could not be released while the storage was unavailable');
			$this->runReleaseJob();

			$this->assertStatus(204, $this->writes($this->u1, 'external/doc.odt'), 'owner writes once the storage is back and the job has run');
		} finally {
			$this->occ('files_external:delete', '--yes', $mountId);
			$this->occ('app:disable', 'files_external');
			array_map(unlink(...), glob($directory . '/*') ?: []);
			rmdir($directory);
		}
	}

	/** As a crashed session leaves it. */
	private function insertExpiredLockHeldInFiles(int $fileId, string $path): void {
		$editor = $this->open($this->u1, $fileId, EditorProfile::euroOffice());
		$this->assertStatus(200, $editor->lock(), 'LOCK');
		$this->assertStatus(423, $this->writes($this->u1, $path), 'owner writes while the lock is live');
		$this->expireWopiLock($fileId);
	}

	/** In a process of its own, as cron runs it: this one keeps the mounts it has seen. */
	private function runReleaseJob(): void {
		foreach (Server::get(IJobList::class)->getJobsIterator(ReleaseExpiredLocksJob::class, 1, 0) as $job) {
			$this->occ('background-job:execute', '--force-execute', (string)$job->getId());
		}
	}

	private function markAvailable(string $directory, bool $available): void {
		$qb = Server::get(IDBConnection::class)->getQueryBuilder();
		$marked = $qb->update('storages')
			->set('available', $qb->createNamedParameter((int)$available))
			->set('last_checked', $qb->createNamedParameter(time()))
			->where($qb->expr()->eq('id', $qb->createNamedParameter('local::' . $directory . '/')))
			->executeStatement();
		$this->assertSame(1, $marked, 'the external storage is known');
	}

	private function occ(string ...$arguments): string {
		$command = implode(' ', array_map(escapeshellarg(...), [PHP_BINARY, \OC::$SERVERROOT . '/occ', ...$arguments]));
		exec($command . ' 2>&1', $output, $status);
		$this->assertSame(0, $status, 'occ ' . $arguments[0] . ': ' . implode("\n", $output));
		return implode("\n", $output);
	}

	private function filesLocks(int $fileId): int {
		$qb = Server::get(IDBConnection::class)->getQueryBuilder();
		$qb->select($qb->func()->count('*'))
			->from('files_lock')
			->where($qb->expr()->eq('file_id', $qb->createNamedParameter($fileId)));
		return (int)$qb->executeQuery()->fetchOne();
	}

	/** u1's file, shared with u2 under another name, and opened by u2 for editing. */
	private function openAsRecipient(string $name): WopiSession {
		$file = $this->upload($this->u1, 'template.odt', '/' . $name);
		$this->share($this->u1, ['path' => '/' . $name, 'shareType' => 0, 'shareWith' => $this->u2, 'permissions' => 19]);
		$moved = static::$http->request('MOVE', '/remote.php/dav/files/' . $this->u2 . '/' . $name, [
			'auth' => [$this->u2, self::PASSWORD],
			'headers' => ['Destination' => self::baseUrl() . '/remote.php/dav/files/' . $this->u2 . '/from-u1-' . $name],
		]);
		$this->assertStatus(201, $moved, 'recipient renames the share');
		return $this->open($this->u2, $file, EditorProfile::euroOffice());
	}

	private function ownerWrites(string $name): \Psr\Http\Message\ResponseInterface {
		return $this->writes($this->u1, $name);
	}

	private function writes(string $uid, string $path): \Psr\Http\Message\ResponseInterface {
		return static::$http->put('/remote.php/dav/files/' . $uid . '/' . $path, ['auth' => [$uid, self::PASSWORD], 'body' => 'written by ' . $uid]);
	}

	private function ocsLock(string $uid, int $fileId): void {
		$response = static::$http->request('PUT', '/ocs/v2.php/apps/files_lock/lock/' . $fileId, [
			'auth' => [$uid, self::PASSWORD],
			'headers' => ['OCS-APIRequest' => 'true', 'Accept' => 'application/json'],
		]);
		$this->assertStatus(200, $response, 'Files lock by ' . $uid);
	}

	private function expireWopiLock(int $fileId): void {
		$qb = Server::get(IDBConnection::class)->getQueryBuilder();
		$qb->update('office_wopi_locks')
			->set('expiry', $qb->createNamedParameter(time() - 60))
			->where($qb->expr()->eq('fileid', $qb->createNamedParameter($fileId)))
			->executeStatement();
	}
}
