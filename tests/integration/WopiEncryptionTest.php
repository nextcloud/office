<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * A recipient's WOPI session ends when their account is deleted or disabled, on a server with
 * per-user encryption keys. Needs the encryption app on and its master key off: excluded from the
 * default run, run with --group encryption.
 */

namespace OCA\Office\Tests\Integration;

use OCP\Encryption\IManager as IEncryptionManager;
use OCP\IAppConfig;
use OCP\IUserManager;
use OCP\Server;
use PHPUnit\Framework\Attributes\Group;

#[Group('encryption')]
final class WopiEncryptionTest extends ScenarioTestCase {
	protected function setUp(): void {
		parent::setUp();
		$this->assertTrue(Server::get(IEncryptionManager::class)->isEnabled(), 'server-side encryption is on');
		$this->assertFalse(Server::get(IAppConfig::class)->getValueBool('encryption', 'useMasterKey', true), 'the encryption app uses per-user keys');
	}

	public function testADeletedEditorLosesAccess(): void {
		$editor = $this->openAsRecipient('enc-deleted.odt');

		Server::get(IUserManager::class)->get($this->u2)?->delete();

		// Deleting a user ends their sessions (UserDeletedListener), so the token is unknown.
		$this->assertStatus(401, $editor->checkFileInfo(), 'CheckFileInfo once deleted');
		$this->assertStatus(401, $editor->getFile(), 'GetFile once deleted');
	}

	public function testADisabledEditorLosesAccess(): void {
		$editor = $this->openAsRecipient('enc-disabled.odt');

		Server::get(IUserManager::class)->get($this->u2)?->setEnabled(false);

		$this->assertStatus(404, $editor->checkFileInfo(), 'CheckFileInfo once disabled');
		$this->assertStatus(404, $editor->getFile(), 'GetFile once disabled');
	}

	/**
	 * u1's file, shared with u2 and opened by u2. Both log in first, over WebDAV, so the encryption
	 * app has made their keys; the upload and the share go over HTTP for the same reason.
	 */
	private function openAsRecipient(string $name): WopiSession {
		foreach ([$this->u1, $this->u2] as $uid) {
			$this->assertStatus(207, static::$http->request('PROPFIND', '/remote.php/dav/files/' . $uid . '/', ['auth' => [$uid, self::PASSWORD], 'headers' => ['Depth' => '0']]), 'login of ' . $uid);
		}
		$put = static::$http->put('/remote.php/dav/files/' . $this->u1 . '/' . $name, ['auth' => [$this->u1, self::PASSWORD], 'body' => self::fixture('template.odt')]);
		$this->assertStatus(201, $put, 'upload');
		$fileId = $this->davFileId($this->u1, '/' . $name);
		$this->assertNotNull($fileId);
		$this->share($this->u1, ['path' => '/' . $name, 'shareType' => 0, 'shareWith' => $this->u2, 'permissions' => 19]);

		$editor = $this->open($this->u2, $fileId, EditorProfile::euroOffice());
		$this->assertStatus(200, $editor->checkFileInfo(), 'CheckFileInfo before');
		return $editor;
	}
}
