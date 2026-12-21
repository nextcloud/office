<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * A refused save is recorded for the admin overview, whichever layer refuses it, and the record
 * says nothing about the file or who saved it. The owner and the user who saves are different
 * users, and the saver sees the file under another path than the owner.
 */

namespace OCA\Office\Tests\Integration;

use GuzzleHttp\Client;
use OCA\Office\AppInfo\Application;
use OCP\Files\File;
use OCP\IAppConfig;
use OCP\IDBConnection;
use OCP\Server;

final class SaveFailureRecordTest extends ScenarioTestCase {
	private const string RECORD = 'last_save_failure';

	protected function setUp(): void {
		parent::setUp();
		Server::get(IAppConfig::class)->deleteKey(Application::APP_ID, self::RECORD);
		self::waitForWebServerConfig();
	}

	/** u1's file in a folder, shared with u2 with $permissions; u2 sees it at its own root. */
	private function sharedFile(string $name, int $permissions): File {
		$file = $this->upload($this->u1, 'template.odt', '/owner-folder/' . $name);
		$share = $this->share($this->u1, ['path' => '/owner-folder/' . $name, 'shareType' => 0, 'shareWith' => $this->u2, 'permissions' => $permissions]);
		$this->assertSame('/' . $name, $share['file_target'], 'the recipient sees the file under another path than the owner');
		return $file;
	}

	/** @return array<string, mixed> */
	private function record(): array {
		$appConfig = Server::get(IAppConfig::class);
		$appConfig->clearCache(true);
		return $appConfig->getValueArray(Application::APP_ID, self::RECORD);
	}

	private function assertRecorded(int $status, int $sentAfter): void {
		$record = $this->record();
		$this->assertSame(['operation', 'status', 'at'], array_keys($record), 'only the operation, the status and the time: ' . json_encode($record));
		$this->assertSame('PutFile', $record['operation']);
		$this->assertSame($status, $record['status']);
		$this->assertGreaterThanOrEqual($sentAfter, $record['at']);
		$this->assertLessThanOrEqual(time(), $record['at']);
	}

	public function testASaveWithoutTheWriteRightIsRecorded(): void {
		$file = $this->sharedFile('read-only.odt', 1);
		$editor = $this->open($this->u2, $file->getId(), EditorProfile::euroOffice());
		$this->assertCheckFileInfo($editor, ['UserCanWrite' => '', 'OwnerId' => $this->u1, 'UserId' => $this->u2]);
		$sent = time();

		$this->assertStatus(403, $editor->putFile(self::fixture('template.ods'), lockFirst: false), 'read-only PutFile');

		$this->assertRecorded(403, $sent);
		$this->assertSame(self::fixture('template.odt'), $file->getContent(), 'the owner\'s file is unchanged');
	}

	public function testASaveRefusedForAnotherSessionsLockIsRecorded(): void {
		$file = $this->sharedFile('locked.odt', 19);
		$owner = $this->open($this->u1, $file->getId(), EditorProfile::euroOffice());
		$this->assertStatus(200, $owner->lock(), 'the owner\'s session locks');
		$recipient = $this->open($this->u2, $file->getId(), EditorProfile::euroOffice());
		$this->assertCheckFileInfo($recipient, ['UserCanWrite' => '1']);
		$sent = time();

		$this->assertStatus(409, $recipient->putFile(self::fixture('template.ods'), lockFirst: false), 'PutFile against the owner\'s lock');

		$this->assertRecorded(409, $sent);
	}

	public function testASaveWithAnExpiredTokenIsRecorded(): void {
		$file = $this->sharedFile('expired.odt', 19);
		$recipient = $this->open($this->u2, $file->getId(), EditorProfile::euroOffice());
		$this->assertStatus(200, $recipient->lock(), 'lock while the token is live');
		$this->expireTokensFor($file->getId());
		$sent = time();

		$this->assertStatus(401, $recipient->putFile(self::fixture('template.ods')), 'PutFile with an expired token');

		$this->assertRecorded(401, $sent);
	}

	/**
	 * The editor signs its requests here. Someone who holds an expired token, but isn't the
	 * editor (a share recipient who copied it out of the browser), can't write the record.
	 */
	public function testAnUnsignedSaveWithAnExpiredTokenIsNotRecorded(): void {
		$file = $this->sharedFile('unsigned-expired.odt', 19);
		$recipient = $this->open($this->u2, $file->getId(), EditorProfile::euroOffice());
		$this->assertStatus(200, $recipient->lock(), 'lock while the token is live');
		$this->expireTokensFor($file->getId());

		$this->assertStatus(401, $recipient->through(self::unsignedClient())->putFile(self::fixture('template.ods')), 'unsigned PutFile with an expired token');

		$this->assertSame([], $this->record());
	}

	/** A live token sent without the editor's signature is refused for that, which is recorded. */
	public function testAnUnsignedSaveWithALiveTokenIsRecordedAsRefusedForItsSignature(): void {
		$file = $this->sharedFile('unsigned-live.odt', 19);
		$recipient = $this->open($this->u2, $file->getId(), EditorProfile::euroOffice());
		$this->assertStatus(200, $recipient->lock(), 'lock while the token is live');
		$sent = time();

		$this->assertStatus(403, $recipient->through(self::unsignedClient())->putFile(self::fixture('template.ods')), 'unsigned PutFile with a live token');

		$this->assertRecorded(403, $sent);
		$this->assertSame(self::fixture('template.odt'), $file->getContent(), 'the owner\'s file is unchanged');
	}

	private static function unsignedClient(): Client {
		return new Client(['base_uri' => self::baseUrl(), 'http_errors' => false]);
	}

	public function testASaveWithAnUnknownTokenIsNotRecorded(): void {
		$file = $this->sharedFile('unknown-token.odt', 19);

		$response = static::$http->post('/index.php/apps/office/wopi/files/' . $file->getId() . '/contents?access_token=' . bin2hex(random_bytes(16)), [
			'headers' => ['X-WOPI-Override' => 'PUT'],
			'body' => 'x',
		]);

		$this->assertStatus(401, $response, 'PutFile with a token this server never issued');
		$this->assertSame([], $this->record());
	}

	public function testASuccessfulSaveIsNotRecorded(): void {
		$file = $this->sharedFile('saved.odt', 19);
		$recipient = $this->open($this->u2, $file->getId(), EditorProfile::euroOffice());
		$this->assertCheckFileInfo($recipient, ['UserCanWrite' => '1']);

		$this->assertStatus(200, $recipient->putFile(self::fixture('template.ods')), 'recipient PutFile');

		$this->assertSame([], $this->record());
		$this->assertSame(self::fixture('template.ods'), $file->getContent());
	}

	private function expireTokensFor(int $fileId): void {
		$qb = Server::get(IDBConnection::class)->getQueryBuilder();
		$qb->update('office_wopi')
			->set('expiry', $qb->createNamedParameter(time() - 60))
			->where($qb->expr()->eq('fileid', $qb->createNamedParameter($fileId)))
			->executeStatement();
	}
}
