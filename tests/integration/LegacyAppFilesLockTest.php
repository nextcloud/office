<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * A legacy app's files_lock lock, with files_lock enabled: what the switch does with it, and what
 * the editor is told about a file another app holds. Skipped where files_lock isn't enabled. The
 * file is u1's, in a folder of u1's; u2 edits it through a user share at their root.
 */

namespace OCA\Office\Tests\Integration;

use OCA\Office\Command\SwitchCommand;
use OCA\Office\Db\LegacyAppHolds;
use OCA\Office\Service\EditingAvailability;
use OCP\App\IAppManager;
use OCP\Files\File;
use OCP\Files\Lock\ILock;
use OCP\Files\Lock\ILockManager;
use OCP\Files\Lock\LockContext;
use OCP\IAppConfig;
use OCP\IDBConnection;
use OCP\Server;
use Symfony\Component\Console\Tester\CommandTester;

class LegacyAppFilesLockTest extends ScenarioTestCase {
	use LegacyAppStandIns;

	private File $file;

	public static function setUpBeforeClass(): void {
		parent::setUpBeforeClass();
		if (Server::get(IAppManager::class)->isEnabledForAnyone('files_lock')) {
			// This process loaded office only; files_lock registers its lock provider at boot.
			\OC_App::loadApp('files_lock');
		}
	}

	protected function setUp(): void {
		if (!Server::get(ILockManager::class)->isLockProviderAvailable()) {
			$this->markTestSkipped('files_lock is not enabled on this server');
		}
		parent::setUp();
		$this->skipIfARealLegacyAppIsEnabled();
		$path = '/locks-' . bin2hex(random_bytes(3)) . '/owner-name.odt';
		$this->file = $this->upload($this->u1, 'template.odt', $path);
		$this->share($this->u1, ['path' => $path, 'shareType' => 0, 'shareWith' => $this->u2, 'permissions' => 19]);
	}

	protected function tearDown(): void {
		try {
			Server::get(ILockManager::class)->unlock(new LockContext($this->file, ILock::TYPE_APP, 'richdocuments'));
		} catch (\Throwable) {
		}
		self::disableStandIns();
		Server::get(IAppConfig::class)->deleteKey('office', 'switch_pending');
		Server::get(IAppConfig::class)->setValueString('office', EditingAvailability::ACTIVATED, 'yes');
		self::waitForWebServerConfig();
	}

	public static function tearDownAfterClass(): void {
		self::removeStandIns();
		parent::tearDownAfterClass();
	}

	public function testTheEditorIsToldTheRecipientCanNotWriteAFileAnotherAppHolds(): void {
		$recipientFileId = $this->davFileId($this->u2, '/owner-name.odt');
		$this->assertNotNull($recipientFileId);
		$session = $this->open($this->u2, $recipientFileId, EditorProfile::euroOffice());
		$this->assertSame(200, $session->checkFileInfo()->getStatusCode());
		$this->assertTrue($session->checkFileInfo['UserCanWrite'] ?? null, 'writable before the lock');

		$this->lockAsApp('richdocuments');

		$this->assertSame(200, $session->checkFileInfo()->getStatusCode());
		$this->assertFalse($session->checkFileInfo['UserCanWrite'] ?? null);
	}

	public function testTheSwitchListsAndReleasesTheLocksADisabledAppHolds(): void {
		$this->enableStandIn('richdocuments');
		$this->lockAsApp('richdocuments');
		$this->assertSame([$this->file->getId()], Server::get(LegacyAppHolds::class)->appLockedFileIds('richdocuments'));
		$occ = new CommandTester(Server::get(SwitchCommand::class));
		Server::get(IAppConfig::class)->deleteKey('office', EditingAvailability::ACTIVATED);

		$this->assertSame(0, $occ->execute([], ['capture_stderr_separately' => true]));
		$this->assertStringContainsString('Stub richdocuments (richdocuments) holds a Files lock on 1 files', $occ->getDisplay());

		$this->assertSame(0, $occ->execute(['--confirm' => true], ['capture_stderr_separately' => true]), $occ->getErrorOutput());
		$this->assertStringContainsString("Disabled Stub richdocuments (richdocuments).\nReleased the Files locks of Stub richdocuments (richdocuments) on 1 files.", $occ->getDisplay());
		$this->assertSame([], Server::get(ILockManager::class)->getLocks($this->file->getId()));
	}

	public function testARerunReleasesTheLocksARunKilledAfterItsLastDisableLeft(): void {
		$this->enableStandIn('richdocuments');
		$this->lockAsApp('richdocuments');
		// The killed run got as far as disabling the app: its record, the flag and the lock are left.
		Server::get(IAppManager::class)->disableApp('richdocuments');
		Server::get(IAppConfig::class)->setValueString('office', 'switch_pending', '{"activated":false,"apps":{"richdocuments":"yes"}}', lazy: true);
		$this->assertCount(1, Server::get(ILockManager::class)->getLocks($this->file->getId()));

		$occ = new CommandTester(Server::get(SwitchCommand::class));
		$this->assertSame(0, $occ->execute(['--confirm' => true], ['capture_stderr_separately' => true]), $occ->getErrorOutput());
		$this->assertSame([], Server::get(LegacyAppHolds::class)->appLockedFileIds('richdocuments'));
	}

	public function testAMadeSwitchStillReleasesTheLocksItLeftWithoutTheEditor(): void {
		$this->enableStandIn('richdocuments');
		$this->lockAsApp('richdocuments');
		Server::get(IAppManager::class)->disableApp('richdocuments');
		$appConfig = Server::get(IAppConfig::class);
		$appConfig->setValueString('office', 'switch_pending', '{"release":["richdocuments"]}', lazy: true);
		$editor = $appConfig->getValueString('office', 'wopi_url');
		$appConfig->setValueString('office', 'wopi_url', 'http://127.0.0.1:9');
		try {
			$occ = new CommandTester(Server::get(SwitchCommand::class));
			$this->assertSame(0, $occ->execute(['--confirm' => true], ['capture_stderr_separately' => true]), $occ->getErrorOutput());
		} finally {
			$appConfig->setValueString('office', 'wopi_url', $editor);
		}
		$this->assertStringContainsString('Released the Files locks of Stub richdocuments (richdocuments) on 1 files.', $occ->getDisplay());
		$this->assertSame([], Server::get(LegacyAppHolds::class)->appLockedFileIds('richdocuments'));
	}

	public function testTheLockOfAFileThatIsGoneIsNotReported(): void {
		$this->enableStandIn('richdocuments');
		$this->lockAsApp('richdocuments');
		// files_lock keeps the lock of a deleted file.
		$fileId = $this->file->getId();
		$this->file->getStorage()->getCache()->remove($this->file->getInternalPath());
		Server::get(IAppConfig::class)->deleteKey('office', EditingAvailability::ACTIVATED);

		try {
			$occ = new CommandTester(Server::get(SwitchCommand::class));
			$this->assertSame(0, $occ->execute(['--confirm' => true], ['capture_stderr_separately' => true]));
			$this->assertSame('', $occ->getErrorOutput());
		} finally {
			$qb = Server::get(IDBConnection::class)->getQueryBuilder();
			$left = $qb->delete('files_lock')->where($qb->expr()->eq('file_id', $qb->createNamedParameter($fileId)))->executeStatement();
		}
		$this->assertSame(1, $left, 'files_lock still had the lock');
	}

	public function testTheSwitchLeavesAUsersLockAlone(): void {
		$this->enableStandIn('richdocuments');
		Server::get(ILockManager::class)->lock(new LockContext($this->file, ILock::TYPE_USER, $this->u1));
		Server::get(IAppConfig::class)->deleteKey('office', EditingAvailability::ACTIVATED);

		$this->assertSame(0, (new CommandTester(Server::get(SwitchCommand::class)))->execute(['--confirm' => true]));
		$locks = Server::get(ILockManager::class)->getLocks($this->file->getId());
		$this->assertCount(1, $locks);
		$this->assertSame($this->u1, $locks[0]->getOwner());
		Server::get(ILockManager::class)->unlock(new LockContext($this->file, ILock::TYPE_USER, $this->u1));
	}

	private function lockAsApp(string $appId): void {
		Server::get(ILockManager::class)->lock(new LockContext($this->file, ILock::TYPE_APP, $appId));
	}
}
