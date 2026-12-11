<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * A user who reaches the same file along several paths gets a token that may write when any
 * of them may, whichever path the server lists first.
 */

namespace OCA\Office\Tests\Integration;

use OCP\Constants;
use OCP\Files\File;
use OCP\Files\IRootFolder;
use OCP\IUserManager;
use OCP\Server;
use OCP\Share\IManager;
use OCP\Share\IShare;

class TokenWriteRightTest extends IntegrationTestCase {
	private const OWNER = 'wopi_it_owner';

	public static function setUpBeforeClass(): void {
		parent::setUpBeforeClass();
		$userManager = Server::get(IUserManager::class);
		if (!$userManager->userExists(self::OWNER)) {
			$userManager->createUser(self::OWNER, static::TEST_PASSWORD);
		}
	}

	public static function tearDownAfterClass(): void {
		Server::get(IUserManager::class)->get(self::OWNER)?->delete();
		parent::tearDownAfterClass();
	}

	private function share(\OCP\Files\Node $node, int $permissions): void {
		$shareManager = Server::get(IManager::class);
		$share = $shareManager->newShare();
		$share->setNode($node);
		$share->setShareType(IShare::TYPE_USER);
		$share->setSharedWith(static::TEST_USER);
		$share->setSharedBy(self::OWNER);
		$share->setShareOwner(self::OWNER);
		$share->setPermissions($permissions);
		$shareManager->createShare($share);
	}

	public function testOpenGivesAWritableTokenWhenTheReadOnlyPathSortsFirst(): void {
		$ownerFolder = Server::get(IRootFolder::class)->getUserFolder(self::OWNER);
		$folder = $ownerFolder->newFolder('a-folder');
		$file = $folder->newFile('zz-doc.docx', 'shared twice');

		// The user gets the folder writable at /a-folder and the file read-only at /zz-doc.docx.
		$this->share($folder, Constants::PERMISSION_ALL & ~Constants::PERMISSION_SHARE);
		$this->share($file, Constants::PERMISSION_READ);

		// Precondition: the read-only path is the one the server lists first.
		Server::get(\OC\Files\SetupManager::class)->tearDown();
		$userFolder = Server::get(IRootFolder::class)->getUserFolder(static::TEST_USER);
		$first = $userFolder->getFirstNodeById($file->getId());
		$this->assertInstanceOf(File::class, $first);
		$this->assertSame('/' . static::TEST_USER . '/files/zz-doc.docx', $first->getPath());
		$this->assertFalse($first->isUpdateable());
		$this->assertCount(2, $userFolder->getById($file->getId()));

		$response = static::$http->get('/index.php/apps/office/open?fileId=' . $file->getId(), [
			'auth' => [static::TEST_USER, static::TEST_PASSWORD],
		]);
		$this->assertSame(200, $response->getStatusCode());
		$editorUrl = $this->editorUrlFrom($response);

		$checkFileInfo = $this->checkFileInfoFromEditorUrl($editorUrl);
		$this->assertSame(200, $checkFileInfo->getStatusCode());
		$this->assertTrue(json_decode((string)$checkFileInfo->getBody(), true)['UserCanWrite']);

		parse_str((string)parse_url($editorUrl, PHP_URL_QUERY), $query);
		$token = $query['access_token'];
		$lock = static::$http->post($this->wopiFilesUrl($file->getId(), $token), [
			'headers' => ['X-WOPI-Override' => 'LOCK', 'X-WOPI-Lock' => 'write-right'],
		]);
		$this->assertSame(200, $lock->getStatusCode());
		$put = static::$http->post($this->wopiContentsUrl($file->getId(), $token), [
			'headers' => ['X-WOPI-Lock' => 'write-right'],
			'body' => 'saved through the writable path',
		]);
		$this->assertSame(200, $put->getStatusCode());
		$this->assertSame('saved through the writable path', $ownerFolder->get('a-folder/zz-doc.docx')->getContent());
	}
}
