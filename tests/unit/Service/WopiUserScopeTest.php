<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Tests\Unit\Service;

use OCA\Office\Db\Wopi;
use OCA\Office\Service\EncryptionMode;
use OCA\Office\Service\WopiUserScope;
use OCP\Encryption\IManager as IEncryptionManager;
use OCP\IAppConfig;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

final class WopiUserScopeTest extends TestCase {
	private IUserSession&MockObject $userSession;
	private IEncryptionManager&MockObject $encryptionManager;
	private IAppConfig&MockObject $appConfig;
	private IUser&MockObject $bob;

	protected function setUp(): void {
		$this->userSession = $this->createMock(IUserSession::class);
		$this->encryptionManager = $this->createMock(IEncryptionManager::class);
		$this->appConfig = $this->createMock(IAppConfig::class);
		$this->bob = $this->createMock(IUser::class);
	}

	private function scope(): WopiUserScope {
		return new WopiUserScope($this->userSession, new EncryptionMode($this->encryptionManager, $this->appConfig));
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

		$this->scope()->actAsEditor(self::wopi('bob'), $this->bob);
	}

	public function testMasterKeyEncryptionStillActsAsTheEditor(): void {
		$this->encryptionManager->method('isEnabled')->willReturn(true);
		$this->appConfig->method('getValueBool')->with('encryption', 'useMasterKey', true)->willReturn(true);
		$this->userSession->expects($this->once())->method('setVolatileActiveUser')->with($this->bob);

		$this->scope()->actAsEditor(self::wopi('bob'), $this->bob);
	}

	public function testPerUserEncryptionKeysLeaveNoActingUser(): void {
		$this->encryptionManager->method('isEnabled')->willReturn(true);
		$this->appConfig->method('getValueBool')->with('encryption', 'useMasterKey', true)->willReturn(false);
		$this->userSession->expects($this->never())->method('setVolatileActiveUser');

		$this->scope()->actAsEditor(self::wopi('bob'), $this->bob);
	}

	public function testLoggedInLinkVisitorIsNotTheActingUser(): void {
		$this->userSession->expects($this->never())->method('setVolatileActiveUser');

		$this->scope()->actAsEditor(self::wopi('bob', 'shareTok'), $this->bob);
	}

	public function testAnonymousLinkGuestIsNotTheActingUser(): void {
		$this->userSession->expects($this->never())->method('setVolatileActiveUser');

		$this->scope()->actAsEditor(self::wopi(null, 'shareTok'), null);
	}
}
