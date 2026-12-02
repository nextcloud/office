<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Tests\Unit\Service;

use OCA\Office\Db\Wopi;
use OCA\Office\Service\WopiUserScope;
use OCP\Encryption\IManager as IEncryptionManager;
use OCP\Files\NotFoundException;
use OCP\IAppConfig;
use OCP\IUser;
use OCP\IUserManager;
use OCP\IUserSession;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

final class WopiUserScopeTest extends TestCase {
	private IUserSession&MockObject $userSession;
	private IUserManager&MockObject $userManager;
	private IEncryptionManager&MockObject $encryptionManager;
	private IAppConfig&MockObject $appConfig;
	private IUser&MockObject $bob;

	protected function setUp(): void {
		$this->userSession = $this->createMock(IUserSession::class);
		$this->userManager = $this->createMock(IUserManager::class);
		$this->encryptionManager = $this->createMock(IEncryptionManager::class);
		$this->appConfig = $this->createMock(IAppConfig::class);
		$this->bob = $this->createMock(IUser::class);
		$this->userManager->method('get')->willReturnCallback(fn (string $uid): ?IUser => $uid === 'bob' ? $this->bob : null);
	}

	private function scope(): WopiUserScope {
		return new WopiUserScope($this->userSession, $this->userManager, $this->encryptionManager, $this->appConfig);
	}

	private static function wopi(?string $editorUid, ?string $shareToken = null): Wopi {
		$wopi = new Wopi();
		$wopi->setFileid(82);
		$wopi->setOwnerUid('alice');
		$wopi->setEditorUid($editorUid);
		$wopi->setShareToken($shareToken);
		return $wopi;
	}

	public function testUserSessionActsAsTheEditor(): void {
		$this->userSession->expects($this->once())->method('setVolatileActiveUser')->with($this->bob);

		$this->scope()->actAsEditor(self::wopi('bob'));
	}

	public function testMasterKeyEncryptionStillActsAsTheEditor(): void {
		$this->encryptionManager->method('isEnabled')->willReturn(true);
		$this->appConfig->method('getValueBool')->with('encryption', 'useMasterKey', true)->willReturn(true);
		$this->userSession->expects($this->once())->method('setVolatileActiveUser')->with($this->bob);

		$this->scope()->actAsEditor(self::wopi('bob'));
	}

	public function testPerUserEncryptionKeysLeaveNoActingUser(): void {
		$this->encryptionManager->method('isEnabled')->willReturn(true);
		$this->appConfig->method('getValueBool')->with('encryption', 'useMasterKey', true)->willReturn(false);
		$this->userSession->expects($this->never())->method('setVolatileActiveUser');

		$this->scope()->actAsEditor(self::wopi('bob'));
	}

	public function testLoggedInLinkVisitorIsNotTheActingUser(): void {
		$this->userSession->expects($this->never())->method('setVolatileActiveUser');

		$this->scope()->actAsEditor(self::wopi('bob', 'shareTok'));
	}

	public function testAnonymousLinkGuestIsNotTheActingUser(): void {
		$this->userSession->expects($this->never())->method('setVolatileActiveUser');

		$this->scope()->actAsEditor(self::wopi(null, 'shareTok'));
	}

	public function testDeletedEditorIsRefused(): void {
		$this->userSession->expects($this->never())->method('setVolatileActiveUser');
		$this->expectException(NotFoundException::class);

		$this->scope()->actAsEditor(self::wopi('carol'));
	}
}
