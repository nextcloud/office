<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * Deleting what a session is for ends it: afterwards office's tables hold no token or lock for a
 * deleted file. The deletes go through WebDAV, as a user's would. The sessions are rows made
 * with the mappers, which is all the cleanup looks at.
 */

namespace OCA\Office\Tests\Integration;

use OCA\Office\Db\Wopi;
use OCA\Office\Db\WopiLockMapper;
use OCA\Office\Db\WopiMapper;
use OCA\Office\Service\WopiTokenIssuer;
use OCP\Files\Cache\IFileAccess;
use OCP\IDBConnection;
use OCP\Server;

final class DeleteEndsSessionsTest extends ScenarioTestCase {
	public function testDeletingAFileEndsItsSessionsAndMovesItToTheTrash(): void {
		$file = $this->upload($this->u1, 'template.odt', '/deleted.odt');
		$kept = $this->upload($this->u1, 'template.odt', '/kept.odt');
		$this->openAndLock($this->u1, $file->getId());
		$this->openAndLock($this->u1, $kept->getId());

		$this->davDelete($this->u1, '/deleted.odt');

		$this->assertTrue($this->inFileCache($file->getId()), 'the file went to the trash, keeping its ID');
		$this->assertSessions(0, $file->getId());
		$this->assertSessions(1, $kept->getId());
	}

	public function testDeletingAFileOutrightEndsItsSessions(): void {
		$file = $this->upload($this->u1, 'template.odt', '/deleted.odt');
		$kept = $this->upload($this->u1, 'template.odt', '/kept.odt');
		$this->openAndLock($this->u1, $file->getId());
		$this->openAndLock($this->u1, $kept->getId());

		$this->davDelete($this->u1, '/deleted.odt', skipTrash: true);

		$this->assertFalse($this->inFileCache($file->getId()), 'the file is gone, not in the trash');
		$this->assertSessions(0, $file->getId());
		$this->assertSessions(1, $kept->getId());
	}

	public function testDeletingAFolderEndsTheSessionsOnFilesUnderIt(): void {
		[$under, $kept] = $this->folderWithSessions();

		$this->davDelete($this->u1, '/dir');

		$this->assertTrue($this->inFileCache($under[0]), 'the folder went to the trash, keeping its files\' IDs');
		foreach ($under as $fileId) {
			$this->assertSessions(0, $fileId);
		}
		foreach ($kept as $fileId) {
			$this->assertSessions(1, $fileId);
		}
	}

	public function testDeletingAFolderOutrightEndsTheSessionsOnFilesUnderIt(): void {
		[$under, $kept] = $this->folderWithSessions();

		$this->davDelete($this->u1, '/dir', skipTrash: true);

		$this->assertFalse($this->inFileCache($under[0]), 'the folder\'s files are gone, not in the trash');
		foreach ($under as $fileId) {
			$this->assertSessions(0, $fileId);
		}
		foreach ($kept as $fileId) {
			$this->assertSessions(1, $fileId);
		}
	}

	public function testARecipientRemovingAShareLeavesTheOwnersSessionAlone(): void {
		$file = $this->upload($this->u1, 'template.odt', '/shared.odt');
		$share = $this->share($this->u1, ['path' => '/shared.odt', 'shareType' => 0, 'shareWith' => $this->u2, 'permissions' => 19]);
		$this->openAndLock($this->u1, $file->getId());

		$this->davDelete($this->u2, (string)$share['file_target']);

		$this->assertSame(1, $this->rowCount('office_wopi', ['fileid' => $file->getId(), 'editor_uid' => $this->u1]), 'the owner\'s token');
		$this->assertSame(1, $this->rowCount('office_wopi_locks', ['fileid' => $file->getId()]), 'the owner\'s lock');
	}

	public function testDeletingALinkShareEndsTheSessionsOpenedThroughIt(): void {
		$file = $this->upload($this->u1, 'template.odt', '/linked.odt');
		$deleted = $this->share($this->u1, ['path' => '/linked.odt', 'shareType' => 3, 'permissions' => 1]);
		$kept = $this->share($this->u1, ['path' => '/linked.odt', 'shareType' => 3, 'permissions' => 1]);
		$this->guestSession($this->u1, (string)$deleted['token'], $file->getId());
		$this->guestSession($this->u1, (string)$deleted['token'], $file->getId());
		$this->guestSession($this->u1, (string)$kept['token'], $file->getId());
		$this->session($this->u1, $this->u1, $file->getId());

		$this->ocsDelete('/ocs/v2.php/apps/files_sharing/api/v1/shares/' . $deleted['id'], $this->u1, self::PASSWORD);

		$this->assertSame(0, $this->rowCount('office_wopi', ['share_token' => (string)$deleted['token']]), 'tokens opened through the deleted link');
		$this->assertSame(1, $this->rowCount('office_wopi', ['share_token' => (string)$kept['token']]), 'tokens opened through the other link');
		$this->assertSame(1, $this->rowCount('office_wopi', ['fileid' => $file->getId(), 'editor_uid' => $this->u1]), 'the owner\'s own token');
	}

	public function testDeletingAUserEndsTheirSessionsAndDropsTheLocksOnTheirFiles(): void {
		$own = $this->upload($this->u1, 'template.odt', '/own.odt')->getId();
		$theirs = $this->upload($this->u2, 'template.odt', '/theirs.odt')->getId();
		$other = $this->upload($this->u3, 'template.odt', '/other.odt')->getId();
		$this->openAndLock($this->u1, $own);
		$this->session($this->u1, $this->u2, $own);
		$this->guestSession($this->u1, 'deletedUsersLink', $own);
		$this->openAndLock($this->u2, $theirs);
		$this->session($this->u2, $this->u1, $theirs);
		$this->openAndLock($this->u3, $other);

		$this->ocsDelete('/ocs/v2.php/cloud/users/' . $this->u1, 'admin', 'admin');

		$this->assertSame(0, $this->rowCount('office_wopi', ['editor_uid' => $this->u1]), 'tokens with the user as editor');
		$this->assertSame(0, $this->rowCount('office_wopi', ['owner_uid' => $this->u1]), 'tokens on the user\'s files');
		$this->assertSame(0, $this->rowCount('office_wopi_locks', ['fileid' => $own]), 'the lock on the user\'s file');
		$this->assertSame(1, $this->rowCount('office_wopi', ['fileid' => $theirs]), 'the other owner\'s own token');
		$this->assertSame(1, $this->rowCount('office_wopi_locks', ['fileid' => $theirs]), 'the lock on another owner\'s file the user edited');
		$this->assertSessions(1, $other);
	}

	/**
	 * u1's /dir/a.odt with a session and a lock, /dir/sub/b.odt with a session, /dir/sub/c.odt
	 * with only a lock; kept: u1's /dir2/d.odt, and u2's own /dir/x.odt (same path, another
	 * user's home), each with a session and a lock.
	 *
	 * @return array{int[], int[]} the IDs of the files under u1's /dir, and of those kept
	 */
	private function folderWithSessions(): array {
		$this->newFolder($this->u1, '/dir');
		$this->newFolder($this->u1, '/dir/sub');
		$this->newFolder($this->u1, '/dir2');
		$a = $this->upload($this->u1, 'template.odt', '/dir/a.odt')->getId();
		$b = $this->upload($this->u1, 'template.odt', '/dir/sub/b.odt')->getId();
		$c = $this->upload($this->u1, 'template.odt', '/dir/sub/c.odt')->getId();
		$d = $this->upload($this->u1, 'template.odt', '/dir2/d.odt')->getId();
		$this->openAndLock($this->u1, $a);
		$this->session($this->u1, $this->u1, $b);
		$this->assertNull(Server::get(WopiLockMapper::class)->lock($c, 'lock-' . $c));
		$this->openAndLock($this->u1, $d);
		$this->newFolder($this->u2, '/dir');
		$x = $this->upload($this->u2, 'template.odt', '/dir/x.odt')->getId();
		$this->openAndLock($this->u2, $x);
		$this->assertSessions(1, $a);

		return [[$a, $b, $c], [$d, $x]];
	}

	/** $uid opens their own file and the editor locks it. */
	private function openAndLock(string $uid, int $fileId): void {
		$this->session($uid, $uid, $fileId);
		$this->assertNull(Server::get(WopiLockMapper::class)->lock($fileId, 'lock-' . $fileId));
	}

	private function session(string $ownerUid, string $editorUid, int $fileId): void {
		Server::get(WopiMapper::class)->generateFileToken(
			fileId: $fileId,
			ownerUid: $ownerUid,
			editorUid: $editorUid,
			version: '1',
			ceiling: WopiTokenIssuer::ceiling(canWrite: true, hideDownload: false, throughLink: false),
			serverHost: self::baseUrl(),
		);
	}

	private function guestSession(string $ownerUid, string $shareToken, int $fileId): void {
		Server::get(WopiMapper::class)->generateGuestToken(
			fileId: $fileId,
			ownerUid: $ownerUid,
			shareToken: $shareToken,
			editorUid: null,
			guestDisplayname: 'Guest',
			version: '1',
			ceiling: WopiTokenIssuer::ceiling(canWrite: false, hideDownload: false, throughLink: true),
			serverHost: self::baseUrl(),
			linkPasswordFp: Wopi::linkPasswordFingerprint(null),
		);
	}

	private function ocsDelete(string $path, string $uid, string $password): void {
		$response = static::$http->delete($path, [
			'auth' => [$uid, $password],
			'headers' => ['OCS-APIRequest' => 'true', 'Accept' => 'application/json'],
		]);
		$this->assertStatus(200, $response, 'OCS DELETE ' . $path);
	}

	private function davDelete(string $uid, string $path, bool $skipTrash = false): void {
		$response = static::$http->delete('/remote.php/dav/files/' . $uid . '/' . implode('/', array_map('rawurlencode', explode('/', ltrim($path, '/')))), [
			'auth' => [$uid, self::PASSWORD],
			'headers' => $skipTrash ? ['X-NC-Skip-Trashbin' => 'true'] : [],
		]);
		$this->assertStatus(204, $response, 'WebDAV DELETE ' . $path);
	}

	private function inFileCache(int $fileId): bool {
		return Server::get(IFileAccess::class)->getByFileId($fileId) !== null;
	}

	/** Each table holds $expected rows for the file: tokens, and its lock. */
	private function assertSessions(int $expected, int $fileId): void {
		$this->assertSame($expected, $this->rowCount('office_wopi', ['fileid' => $fileId]), 'tokens for file ' . $fileId);
		$this->assertSame($expected, $this->rowCount('office_wopi_locks', ['fileid' => $fileId]), 'lock for file ' . $fileId);
	}

	/** @param array<string, string|int> $where */
	private function rowCount(string $table, array $where): int {
		$qb = Server::get(IDBConnection::class)->getQueryBuilder();
		$qb->select($qb->func()->count('*'))->from($table);
		foreach ($where as $column => $value) {
			$qb->andWhere($qb->expr()->eq($column, $qb->createNamedParameter($value)));
		}
		$result = $qb->executeQuery();
		$count = (int)$result->fetchOne();
		$result->closeCursor();
		return $count;
	}
}
