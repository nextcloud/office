<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * Every user-facing way into editing asks EditingAvailability: the Files action, New-file
 * creators, and the editor and share-link open routes. While editing is off they issue no WOPI
 * session. The file is u1's, in a folder of u1's; u2 edits it through a user share under another
 * path; a link visitor has neither account.
 */

namespace OCA\Office\Tests\Integration;

use OCA\Office\AppInfo\Application;
use OCA\Office\Service\EditingAvailability;
use OCP\Files\File;
use OCP\IAppConfig;
use OCP\IDBConnection;
use OCP\Server;
use Psr\Http\Message\ResponseInterface;

class EditingGateTest extends ScenarioTestCase {
	use LegacyAppStandIns;

	private File $file;
	private string $ownerPath;
	private int $recipientFileId;

	protected function setUp(): void {
		parent::setUp();
		$this->skipIfARealLegacyAppIsEnabled();
		$this->ownerPath = '/gate-' . bin2hex(random_bytes(3)) . '/owner-name.odt';
		$this->file = $this->upload($this->u1, 'template.odt', $this->ownerPath);
		$this->share($this->u1, ['path' => $this->ownerPath, 'shareType' => 0, 'shareWith' => $this->u2, 'permissions' => 19]);
		$recipientFileId = $this->davFileId($this->u2, '/owner-name.odt');
		$this->assertSame($this->file->getId(), $recipientFileId, 'u2 sees the file at their root, not the owner\'s path');
		$this->recipientFileId = $recipientFileId;
	}

	protected function tearDown(): void {
		self::disableStandIns();
		Server::get(IAppConfig::class)->setValueString(Application::APP_ID, EditingAvailability::ACTIVATED, 'yes');
		self::waitForWebServerConfig();
	}

	public static function tearDownAfterClass(): void {
		self::removeStandIns();
		parent::tearDownAfterClass();
	}

	public function testTheFilesActionLoadsOnlyWhileEditingIsOn(): void {
		// The action's initial state, provided with its script. The script tag itself is left
		// out of the page when js/ isn't built, as in this suite.
		$this->assertStringContainsString('"office":{"supported-extensions"', $this->filesPage($this->u2));

		$this->enableStandIn('richdocuments');
		self::waitForWebServerConfig();

		$this->assertStringNotContainsString('"supported-extensions"', $this->filesPage($this->u2));
	}

	public function testNewDocumentsAreOfferedOnlyWhileEditingIsOn(): void {
		$this->assertContains('.docx', $this->newFileExtensions($this->u2));

		$this->enableStandIn('eurooffice');
		self::waitForWebServerConfig();

		$this->assertNotContains('.docx', $this->newFileExtensions($this->u2));
	}

	public function testWhileALegacyAppIsEnabledTheRecipientIsSentToFilesWithoutASession(): void {
		$this->assertSame(200, $this->openAs($this->u2)->getStatusCode(), 'the recipient opens it while editing is on');
		$this->enableStandIn('eurooffice');
		self::waitForWebServerConfig();
		$sessions = $this->sessionCount();

		$response = $this->openAs($this->u2);

		$this->assertSame(303, $response->getStatusCode(), (string)$response->getBody());
		$this->assertStringEndsWith('/f/' . $this->recipientFileId, $response->getHeaderLine('Location'));
		$this->assertSame($sessions, $this->sessionCount());
	}

	public function testBeforeTheSwitchNothingOpensEvenWithoutALegacyApp(): void {
		Server::get(IAppConfig::class)->deleteKey(Application::APP_ID, EditingAvailability::ACTIVATED);
		self::waitForWebServerConfig();
		$sessions = $this->sessionCount();

		$response = $this->openAs($this->u2);

		$this->assertSame(303, $response->getStatusCode());
		$this->assertStringEndsWith('/f/' . $this->recipientFileId, $response->getHeaderLine('Location'));
		$this->assertSame($sessions, $this->sessionCount());
	}

	public function testWhileALegacyAppIsEnabledAnAdminGetsTheReasonOnCoresForbiddenPage(): void {
		$adminFile = $this->upload('admin', 'template.odt', 'gate-admin-' . bin2hex(random_bytes(3)) . '.odt');
		$this->enableStandIn('officeonline');
		self::waitForWebServerConfig();
		$sessions = $this->sessionCount();

		$response = static::$http->get('/index.php/apps/office/open?fileId=' . $adminFile->getId(), [
			'auth' => ['admin', 'admin'],
			'allow_redirects' => false,
		]);

		$this->assertSame(403, $response->getStatusCode());
		$body = (string)$response->getBody();
		$this->assertStringContainsString('Access forbidden', $body);
		// IntegrationTestCase made the switch, so this is the rollback.
		$this->assertStringContainsString('Editing in Nextcloud Office is off while the app Stub officeonline (officeonline) is enabled. Disable it to use Nextcloud Office again.', $body);
		$this->assertStringContainsString('The file in Files: http', $body);
		$this->assertStringContainsString('/f/' . $adminFile->getId(), $body);
		$this->assertSame($sessions, $this->sessionCount());
		$adminFile->delete();
	}

	public function testWhileALegacyAppIsEnabledALinkVisitorIsSentToTheSharePageWithoutASession(): void {
		$token = $this->share($this->u1, ['path' => $this->ownerPath, 'shareType' => 3, 'permissions' => 1])['token'];
		$this->assertIsString($token);
		$this->assertSame(200, $this->openLink($token)->getStatusCode(), 'the link opens while editing is on');
		$this->enableStandIn('richdocuments');
		self::waitForWebServerConfig();
		$sessions = $this->sessionCount();

		$response = $this->openLink($token);

		$this->assertSame(303, $response->getStatusCode());
		$this->assertStringEndsWith('/s/' . $token, $response->getHeaderLine('Location'));
		$this->assertSame($sessions, $this->sessionCount());
	}

	public function testASessionOpenedBeforeARollbackReadsButCanNoLongerWrite(): void {
		$session = $this->open($this->u2, $this->recipientFileId, EditorProfile::euroOffice());
		$this->assertSame(200, $session->checkFileInfo()->getStatusCode());
		$this->assertTrue($session->checkFileInfo['UserCanWrite'] ?? null, 'the recipient can write while editing is on');
		$this->enableStandIn('richdocuments');
		self::waitForWebServerConfig();

		$this->assertSame(200, $session->checkFileInfo()->getStatusCode());
		$this->assertFalse($session->checkFileInfo['UserCanWrite'] ?? null);
		$this->assertTrue($session->checkFileInfo['UserCanNotWriteRelative'] ?? null);
		$this->assertSame(200, $session->getFile()->getStatusCode());
		$this->assertSame(403, $session->lock()->getStatusCode());
		$this->assertSame(403, $session->putFile('written after the rollback', lockFirst: false)->getStatusCode());
		$this->assertSame(501, $session->putRelative('saved as after the rollback', 'copy-after-rollback.odt')->getStatusCode(), 'Save As');
	}

	/** UNLOCK changes no file; a lock its session couldn't let go of would refuse the next session's LOCK. */
	public function testASessionOpenedBeforeARollbackCanStillLetGoOfItsLock(): void {
		$session = $this->open($this->u2, $this->recipientFileId, EditorProfile::euroOffice());
		$this->assertSame(200, $session->lock()->getStatusCode());
		$this->enableStandIn('richdocuments');
		self::waitForWebServerConfig();

		$this->assertSame(200, $session->unlock()->getStatusCode());

		self::disableStandIns();
		self::waitForWebServerConfig();
		$next = $this->open($this->u1, $this->recipientFileId, EditorProfile::euroOffice());
		$this->assertSame(200, $next->lock()->getStatusCode(), 'the lock was let go of');
		$this->assertSame(200, $next->unlock()->getStatusCode());
	}

	public function testDisablingTheLegacyAppAgainBringsEditingBack(): void {
		$this->enableStandIn('richdocuments');
		self::disableStandIns();
		self::waitForWebServerConfig();

		$response = $this->openAs($this->u2);

		$this->assertSame(200, $response->getStatusCode());
		$this->assertSame(200, $this->checkFileInfoFromEditorUrl($this->editorUrlFrom($response))->getStatusCode());
	}

	private function openAs(string $uid): ResponseInterface {
		return static::$http->get('/index.php/apps/office/open?fileId=' . $this->recipientFileId, [
			'auth' => [$uid, self::PASSWORD],
			'allow_redirects' => false,
		]);
	}

	private function openLink(string $token): ResponseInterface {
		return static::$http->get('/index.php/apps/office/open/share/' . $token, ['allow_redirects' => false]);
	}

	private function filesPage(string $uid): string {
		$response = static::$http->get('/index.php/apps/files/', ['auth' => [$uid, self::PASSWORD]]);
		$this->assertSame(200, $response->getStatusCode());
		return (string)$response->getBody();
	}

	/** @return list<string> the extensions of the New-file entries office offers the user */
	private function newFileExtensions(string $uid): array {
		$response = static::$http->get('/ocs/v2.php/apps/files/api/v1/templates', [
			'auth' => [$uid, self::PASSWORD],
			'headers' => ['OCS-APIRequest' => 'true', 'Accept' => 'application/json'],
		]);
		$this->assertSame(200, $response->getStatusCode(), (string)$response->getBody());
		$creators = json_decode((string)$response->getBody(), true)['ocs']['data'] ?? null;
		$this->assertIsArray($creators);
		$office = array_filter($creators, static fn (array $c): bool => ($c['app'] ?? null) === Application::APP_ID);
		return array_values(array_map(static fn (array $c): string => (string)$c['extension'], $office));
	}

	private function sessionCount(): int {
		$qb = Server::get(IDBConnection::class)->getQueryBuilder();
		return (int)$qb->select($qb->func()->count('*'))->from('office_wopi')->executeQuery()->fetchOne();
	}
}
