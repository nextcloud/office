<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * A share recipient's "Open file location" goes to the folder as they see it, under the name
 * they gave the share, and never names the owner's folder.
 */

namespace OCA\Office\Tests\Integration;

use OCP\Constants;
use OCP\Files\IRootFolder;
use OCP\IUserManager;
use OCP\Server;
use OCP\Share\IManager;
use OCP\Share\IShare;

class WopiFileLocationShareTest extends IntegrationTestCase {
	private const OWNER = 'wopi_it_location_owner';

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

	public function testARecipientGetsTheFolderUnderTheNameTheyGaveTheShare(): void {
		$ownerFolder = Server::get(IRootFolder::class)->getUserFolder(self::OWNER);
		$folder = $ownerFolder->newFolder('Owner Secret');
		$file = $folder->newFile('doc.docx', 'shared');
		$shareManager = Server::get(IManager::class);
		$share = $shareManager->newShare();
		$share->setNode($folder);
		$share->setShareType(IShare::TYPE_USER);
		$share->setSharedWith(static::TEST_USER);
		$share->setSharedBy(self::OWNER);
		$share->setShareOwner(self::OWNER);
		$share->setPermissions(Constants::PERMISSION_ALL & ~Constants::PERMISSION_SHARE);
		$shareManager->createShare($share);

		// The recipient renames their mount of the share.
		Server::get(\OC\Files\SetupManager::class)->tearDown();
		$recipientFolder = Server::get(IRootFolder::class)->getUserFolder(static::TEST_USER);
		if ($recipientFolder->nodeExists('Mine')) {
			$recipientFolder->get('Mine')->delete();
		}
		$recipientFolder->get('Owner Secret')->move($recipientFolder->getPath() . '/Mine');
		Server::get(\OC\Files\SetupManager::class)->tearDown();

		$response = static::$http->get('/index.php/apps/office/open?fileId=' . $file->getId(), [
			'auth' => [static::TEST_USER, static::TEST_PASSWORD],
		]);
		$this->assertSame(200, $response->getStatusCode());
		$checkFileInfo = $this->checkFileInfoFromEditorUrl($this->editorUrlFrom($response));
		$this->assertSame(200, $checkFileInfo->getStatusCode());
		$raw = (string)$checkFileInfo->getBody();
		$body = json_decode($raw, true);

		$this->assertSame('Mine', $body['BreadcrumbFolderName'] ?? null);
		parse_str((string)parse_url((string)($body['BreadcrumbFolderUrl'] ?? ''), PHP_URL_QUERY), $query);
		$this->assertSame('/Mine', $query['dir'] ?? null);
		$this->assertStringNotContainsString('Owner Secret', $raw);
		$this->assertStringNotContainsString('Owner%20Secret', $raw);
	}
}
