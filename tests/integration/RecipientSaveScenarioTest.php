<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * A scenario richdocuments' suite doesn't have: its save scenarios check content only. A share
 * recipient saves the owner's file through WOPI; the owner's previous content must survive as a
 * version, and the new version and the activity entry must name the recipient as the author.
 */

namespace OCA\Office\Tests\Integration;

use OCP\IDBConnection;
use OCP\Server;
use PHPUnit\Framework\Attributes\DataProvider;

final class RecipientSaveScenarioTest extends ScenarioTestCase {
	#[DataProvider('profiles')]
	public function testRecipientSaveKeepsOwnerVersionAndNamesRecipient(EditorProfile $profile): void {
		$file = $this->upload($this->u1, 'template.odt', '/recipient-save.odt');
		$this->share($this->u1, ['path' => '/recipient-save.odt', 'shareType' => 0, 'shareWith' => $this->u2, 'permissions' => 19]);
		sleep(1); // a different mtime, so the save makes a new version

		$editor = $this->open($this->u2, $file->getId(), $profile);
		$this->assertCheckFileInfo($editor, ['UserCanWrite' => '1', 'OwnerId' => $this->u1, 'UserId' => $this->u2]);
		$this->assertStatus(200, $editor->putFile(self::fixture('template.ods')), 'recipient PutFile');
		$this->assertSame(self::fixture('template.ods'), $this->userFolder($this->u1)->get('/recipient-save.odt')->getContent());

		$this->assertOwnerVersionHas($file->getId(), self::fixture('template.odt'));

		$rows = $this->versionRows($file->getId());
		$this->assertNotEmpty($rows, 'version metadata rows');
		$this->assertSame($this->u2, $rows[0]['author'], 'the new version names the recipient: ' . json_encode($rows));

		$activity = $this->latestFileChangedActivity($file->getId());
		$this->assertNotNull($activity, 'a file_changed activity for the save');
		$this->assertSame($this->u2, $activity['user'], 'the activity names the recipient: ' . json_encode($activity));
	}

	/** Control for the version and activity checks: the owner saves the same way, and the rows are found. */
	#[DataProvider('profiles')]
	public function testOwnerSaveVersionAndActivityControl(EditorProfile $profile): void {
		$file = $this->upload($this->u1, 'template.odt', '/owner-save.odt');
		sleep(1);
		$editor = $this->open($this->u1, $file->getId(), $profile);
		$this->assertCheckFileInfo($editor, ['UserCanWrite' => '1']);
		$this->assertStatus(200, $editor->putFile(self::fixture('template.ods')), 'owner PutFile');
		// Harness check only: the version list and the metadata rows are where the tests look.
		$this->assertOwnerVersionHas($file->getId(), self::fixture('template.odt'));
		$this->assertNotEmpty($this->versionRows($file->getId()), 'version metadata rows');
		$this->assertNotNull($this->latestFileChangedActivity($file->getId()), 'a file_changed activity');
	}

	/**
	 * Control for the recipient scenario: the same recipient overwrites the file over WebDAV instead
	 * of through WOPI. If the owner loses the earlier version here too, the gap isn't office's.
	 */
	public function testRecipientWebDavWriteControl(): void {
		$file = $this->upload($this->u1, 'template.odt', '/recipient-dav.odt');
		$share = $this->share($this->u1, ['path' => '/recipient-dav.odt', 'shareType' => 0, 'shareWith' => $this->u2, 'permissions' => 19]);
		sleep(1);
		$put = static::$http->put('/remote.php/dav/files/' . $this->u2 . '/' . ltrim((string)$share['file_target'], '/'), [
			'auth' => [$this->u2, self::PASSWORD],
			'body' => self::fixture('template.ods'),
		]);
		$this->assertContains($put->getStatusCode(), [201, 204], 'recipient WebDAV PUT');
		$this->assertSame(self::fixture('template.ods'), $file->getContent());
		$this->assertOwnerVersionHas($file->getId(), self::fixture('template.odt'));
	}

	/**
	 * Diagnostics, no verdict: after a recipient's WOPI save, what each user's version list holds, how
	 * the listed ids compare with the file's mtime, and which author each operation's versions carry.
	 */
	#[DataProvider('profiles')]
	public function testVersionDiagnostics(EditorProfile $profile): void {
		$report = ['profile' => $profile->name];

		$file = $this->upload($this->u1, 'template.odt', '/diag-recipient.odt');
		$this->share($this->u1, ['path' => '/diag-recipient.odt', 'shareType' => 0, 'shareWith' => $this->u2, 'permissions' => 19]);
		sleep(1);
		$editor = $this->open($this->u2, $file->getId(), $profile);
		$editor->checkFileInfo();
		$report['recipient_putfile'] = $editor->putFile(self::fixture('template.ods'))->getStatusCode();
		$report['file_mtime_after'] = $this->userFolder($this->u1)->get('/diag-recipient.odt')->getMTime();
		$report['owner_versions'] = $this->describeVersions($this->u1, $file->getId());
		$report['recipient_versions'] = $this->describeVersions($this->u2, $file->getId());
		$report['version_rows'] = $this->versionRows($file->getId());

		$own = $this->upload($this->u1, 'template.odt', '/diag-owner.odt');
		sleep(1);
		$ownEditor = $this->open($this->u1, $own->getId(), $profile);
		$ownEditor->checkFileInfo();
		$report['owner_putfile'] = $ownEditor->putFile(self::fixture('template.ods'))->getStatusCode();
		$report['owner_putfile_rows'] = $this->versionRows($own->getId());
		$report['owner_putrelative'] = $ownEditor->putRelative(self::fixture('template.ods'), 'diag-saveas.odt')->getStatusCode();
		$copy = $this->userFolder($this->u1)->nodeExists('/diag-saveas.odt') ? $this->userFolder($this->u1)->get('/diag-saveas.odt') : null;
		$report['owner_putrelative_rows'] = $copy !== null ? $this->versionRows($copy->getId()) : 'no file';

		$dav = $this->upload($this->u1, 'template.odt', '/diag-dav.odt');
		sleep(1);
		static::$http->put('/remote.php/dav/files/' . $this->u1 . '/diag-dav.odt', ['auth' => [$this->u1, self::PASSWORD], 'body' => self::fixture('template.ods')]);
		$report['owner_webdav_put_rows'] = $this->versionRows($dav->getId());

		fwrite(STDOUT, "\nVERSION-DIAG " . json_encode($report) . "\n");
		$this->addToAssertionCount(1);
	}

	/** @return list<string> "<version id>=<status>:<bytes>[:matches-original]" */
	private function describeVersions(string $uid, int $fileId): array {
		return array_map(function (string $href) use ($uid): string {
			$response = static::$http->get($href, ['auth' => [$uid, self::PASSWORD]]);
			$body = (string)$response->getBody();
			return basename($href) . '=' . $response->getStatusCode() . ':' . strlen($body) . ($body === self::fixture('template.odt') ? ':matches-original' : '');
		}, $this->davVersions($uid, $fileId));
	}

	/** One of the versions the owner sees over WebDAV holds $content. */
	private function assertOwnerVersionHas(int $fileId, string $content): void {
		$versions = $this->davVersions($this->u1, $fileId);
		$found = [];
		foreach ($versions as $href) {
			$response = static::$http->get($href, ['auth' => [$this->u1, self::PASSWORD]]);
			$found[] = $response->getStatusCode() . ':' . strlen((string)$response->getBody());
			if ($response->getStatusCode() === 200 && (string)$response->getBody() === $content) {
				return;
			}
		}
		$this->fail('no owner version holds the earlier content (versions: ' . json_encode($versions) . ', status:size ' . json_encode($found) . ', expected size ' . strlen($content) . ')');
	}

	/** @return list<array{timestamp: int, author: ?string}> newest first */
	private function versionRows(int $fileId): array {
		$qb = Server::get(IDBConnection::class)->getQueryBuilder();
		$result = $qb->select('timestamp', 'metadata')->from('files_versions')
			->where($qb->expr()->eq('file_id', $qb->createNamedParameter($fileId)))
			->orderBy('timestamp', 'DESC')->executeQuery();
		$rows = [];
		while ($row = $result->fetch()) {
			$metadata = json_decode((string)$row['metadata'], true);
			$rows[] = ['timestamp' => (int)$row['timestamp'], 'author' => is_array($metadata) ? ($metadata['author'] ?? null) : null];
		}
		$result->closeCursor();
		return $rows;
	}

	/** @return array{user: string, affecteduser: string, subject: string}|null */
	private function latestFileChangedActivity(int $fileId): ?array {
		$qb = Server::get(IDBConnection::class)->getQueryBuilder();
		$result = $qb->select('user', 'affecteduser', 'subject')->from('activity')
			->where($qb->expr()->eq('object_id', $qb->createNamedParameter($fileId)))
			->andWhere($qb->expr()->eq('object_type', $qb->createNamedParameter('files')))
			->andWhere($qb->expr()->eq('type', $qb->createNamedParameter('file_changed')))
			->orderBy('activity_id', 'DESC')->setMaxResults(1)->executeQuery();
		$row = $result->fetch();
		$result->closeCursor();
		return $row === false ? null : ['user' => (string)$row['user'], 'affecteduser' => (string)$row['affecteduser'], 'subject' => (string)$row['subject']];
	}
}
