<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * The gate in front of every WOPI endpoint, over HTTP: one status table for all of them, one way
 * of reading the token, and rights worked out from today's permissions on every request.
 */

namespace OCA\Office\Tests\Integration;

use OCA\Office\Db\WopiLockMapper;
use OCA\Office\Db\WopiMapper;
use OCA\Office\Http\AccessTokenReader;
use OCP\IAppConfig;
use OCP\IUserManager;
use OCP\Server;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Http\Message\ResponseInterface;

final class WopiGateTest extends ScenarioTestCase {
	private const SHARE_READ = 1;
	private const SHARE_READ_UPDATE = 3;

	/**
	 * Each endpoint, called as an editor calls it. PutFile goes to an empty file, which saves
	 * without a lock, so a request the gate lets through succeeds.
	 *
	 * @return array<string, array{string}>
	 */
	public static function endpoints(): array {
		return [
			'CheckFileInfo' => ['CheckFileInfo'],
			'GetFile' => ['GetFile'],
			'PutFile' => ['PutFile'],
			'LOCK' => ['LOCK'],
		];
	}

	/**
	 * @param array<string, string> $query
	 * @param array<string, string> $headers
	 */
	private function call(string $endpoint, int|string $file, array $query, array $headers = [], ?string $body = null): ResponseInterface {
		// A number is a file, at its own address; a string goes into the route as it is.
		$path = '/index.php/apps/office/wopi/files/' . (is_int($file) ? $this->wopiFileId($file) : $file);
		$url = static fn (string $suffix): string => $path . $suffix . ($query === [] ? '' : '?' . http_build_query($query));
		$sent = $body === null ? [] : ['body' => $body];
		return match ($endpoint) {
			'CheckFileInfo' => static::$http->get($url(''), ['headers' => $headers] + $sent),
			'GetFile' => static::$http->get($url('/contents'), ['headers' => $headers] + $sent),
			'PutFile' => static::$http->post($url('/contents'), ['headers' => $headers + ['X-WOPI-Override' => 'PUT'], 'body' => $body ?? 'saved through the gate']),
			'LOCK' => static::$http->post($url(''), ['headers' => $headers + ['X-WOPI-Override' => 'LOCK', 'X-WOPI-Lock' => 'gate-lock']] + $sent),
		};
	}

	/**
	 * An empty file of u1's, opened by u1.
	 *
	 * @return array{int, string} the file id and the session's token
	 */
	private function openEmptyFile(string $name): array {
		$file = $this->userFolder($this->u1)->newFile($name, '');
		$session = $this->open($this->u1, $file, EditorProfile::euroOffice());
		return [$file->getId(), $session->token()];
	}

	// --- the status table ---

	#[DataProvider('endpoints')]
	public function testNoTokenIs401(string $endpoint): void {
		[$fileId] = $this->openEmptyFile('gate-no-token.docx');

		$this->assertStatus(401, $this->call($endpoint, $fileId, []), $endpoint);
	}

	#[DataProvider('endpoints')]
	public function testUnknownTokenIs401(string $endpoint): void {
		[$fileId] = $this->openEmptyFile('gate-unknown.docx');

		$this->assertStatus(401, $this->call($endpoint, $fileId, ['access_token' => 'not-a-real-token']), $endpoint);
	}

	#[DataProvider('endpoints')]
	public function testExpiredTokenIs401(string $endpoint): void {
		[$fileId, $token] = $this->openEmptyFile('gate-expired.docx');
		$mapper = Server::get(WopiMapper::class);
		$row = $mapper->getWopiForToken($token);
		$row->setExpiry(time() - 60);
		$mapper->update($row);

		$this->assertStatus(401, $this->call($endpoint, $fileId, ['access_token' => $token]), $endpoint);
	}

	#[DataProvider('endpoints')]
	public function testTokenForAnotherFileIs404(string $endpoint): void {
		[$fileId] = $this->openEmptyFile('gate-target.docx');
		[, $otherToken] = $this->openEmptyFile('gate-other.docx');

		$this->assertStatus(404, $this->call($endpoint, $fileId, ['access_token' => $otherToken]), $endpoint);
	}

	#[DataProvider('endpoints')]
	public function testAnyOtherAddressOfTheFileIs404(string $endpoint): void {
		[$fileId, $token] = $this->openEmptyFile('gate-address.docx');
		$own = $this->wopiFileId($fileId);
		$others = [
			'the bare file id' => (string)$fileId,
			'another server' => $fileId . '_ocsomeoneelse',
			'more after the instance id' => $own . 'x',
			'a third part' => $own . '_1',
		];

		foreach ($others as $what => $other) {
			$this->assertStatus(404, $this->call($endpoint, $other, ['access_token' => $token]), $endpoint . ', ' . $what);
		}
		$this->assertSame('', $this->userFolder($this->u1)->get('gate-address.docx')->getContent(), 'nothing was saved');
		$this->assertNull(Server::get(WopiLockMapper::class)->findByFileId($fileId), 'nothing was locked');
	}

	/** The address of a request names its file, whatever else the request carries. */
	#[DataProvider('endpoints')]
	public function testTheRouteItselfHasToBeTheFilesAddress(string $endpoint): void {
		[$fileId, $token] = $this->openEmptyFile('gate-route.docx');
		$theirs = $this->userFolder($this->u2)->newFile('gate-theirs.docx', '');
		$own = $this->wopiFileId($fileId);
		$json = ['Content-Type' => 'application/json'];

		foreach (['the bare file id' => (string)$fileId, 'another server' => $fileId . '_ocsomeoneelse', 'another user\'s file' => $this->wopiFileId($theirs->getId())] as $what => $route) {
			$response = $this->call($endpoint, $route, ['access_token' => $token], $json, (string)json_encode(['fileId' => $own]));
			$this->assertStatus(404, $response, $endpoint . ', ' . $what);
		}
		$named = (string)json_encode(['fileId' => $this->wopiFileId($theirs->getId())]);
		$this->assertStatus(404, $this->call($endpoint, $own, ['access_token' => $token], $json, $named), $endpoint . ', the parameter names another file');

		foreach ([[$this->u1, 'gate-route.docx', $fileId], [$this->u2, 'gate-theirs.docx', $theirs->getId()]] as [$uid, $name, $id]) {
			$this->assertSame('', $this->userFolder($uid)->get($name)->getContent(), 'nothing was saved to ' . $name);
			$this->assertNull(Server::get(WopiLockMapper::class)->findByFileId($id), 'nothing was locked on ' . $name);
		}
	}

	// --- one way of reading the token, for every endpoint ---

	#[DataProvider('endpoints')]
	public function testTheTokenInTheHeaderIsAccepted(string $endpoint): void {
		[$fileId, $token] = $this->openEmptyFile('gate-header.docx');

		$this->assertStatus(200, $this->call($endpoint, $fileId, [], [AccessTokenReader::HEADER => $token]), $endpoint);
	}

	#[DataProvider('endpoints')]
	public function testAnEmptyTokenParameterFallsBackToTheHeader(string $endpoint): void {
		[$fileId, $token] = $this->openEmptyFile('gate-empty-param.docx');

		$this->assertStatus(200, $this->call($endpoint, $fileId, ['access_token' => ''], [AccessTokenReader::HEADER => $token]), $endpoint);
	}

	// --- rights worked out on every request ---

	public function testAReadOnlySessionCanReadButNotReleaseTheLock(): void {
		$file = $this->upload($this->u1, 'template.odt', '/gate-readonly-lock.odt');
		$this->share($this->u1, ['path' => '/gate-readonly-lock.odt', 'shareType' => 0, 'shareWith' => $this->u2, 'permissions' => self::SHARE_READ]);
		$owner = $this->open($this->u1, $file, EditorProfile::euroOffice());
		$this->assertStatus(200, $owner->lock(), 'owner LOCK');
		$lockId = (string)$owner->lockId();

		$reader = $this->open($this->u2, $file, EditorProfile::euroOffice());
		$getLock = $reader->getLock();
		$this->assertStatus(200, $getLock, 'read-only GET_LOCK');
		$this->assertSame($lockId, $getLock->getHeaderLine('X-WOPI-Lock'));
		$this->assertTheWriterKeepsTheLock($owner, $reader, $lockId);
	}

	public function testAReadOnlyLinkSessionCannotReleaseAWritersLock(): void {
		$file = $this->upload($this->u1, 'template.odt', '/gate-link-lock.odt');
		$link = $this->share($this->u1, ['path' => '/gate-link-lock.odt', 'shareType' => 3, 'permissions' => self::SHARE_READ]);
		$owner = $this->open($this->u1, $file, EditorProfile::euroOffice());
		$this->assertStatus(200, $owner->lock(), 'owner LOCK');

		$visitor = $this->openShare((string)$link['token'], EditorProfile::euroOffice());
		$this->assertCheckFileInfo($visitor, ['UserCanWrite' => '']);
		$this->assertTheWriterKeepsTheLock($owner, $visitor, (string)$owner->lockId());
	}

	/** A link's label and expiry can change under an open session; setting a password ends it. */
	public function testALinkSessionEndsWhenTheLinkGetsAPasswordAndOnlyThen(): void {
		$this->upload($this->u1, 'template.odt', '/gate-link-password.odt');
		$link = $this->share($this->u1, ['path' => '/gate-link-password.odt', 'shareType' => 3, 'permissions' => self::SHARE_READ]);
		$visitor = $this->openShare((string)$link['token'], EditorProfile::euroOffice());
		$this->assertStatus(200, $visitor->checkFileInfo(), 'CheckFileInfo once opened');

		$expiry = date('Y-m-d', strtotime('+7 days'));
		$this->assertSame('Renamed link', $this->updateShare($this->u1, $link['id'], ['label' => 'Renamed link'])['label']);
		$this->assertStatus(200, $visitor->checkFileInfo(), 'CheckFileInfo after the label changed');
		$this->assertStringStartsWith($expiry, (string)$this->updateShare($this->u1, $link['id'], ['expireDate' => $expiry])['expiration']);
		$this->assertStatus(200, $visitor->checkFileInfo(), 'CheckFileInfo after the expiry changed');

		$this->updateShare($this->u1, $link['id'], ['password' => 'Gate-link-pass-2026!']);
		$this->assertStatus(404, $visitor->checkFileInfo(), 'CheckFileInfo after the link got a password');
		$this->assertStatus(404, $visitor->getFile(), 'GetFile after the link got a password');
	}

	public function testAReadOnlySessionCannotReplaceAWritersLock(): void {
		$file = $this->upload($this->u1, 'template.odt', '/gate-readonly-relock.odt');
		$this->share($this->u1, ['path' => '/gate-readonly-relock.odt', 'shareType' => 0, 'shareWith' => $this->u2, 'permissions' => self::SHARE_READ]);
		$owner = $this->open($this->u1, $file, EditorProfile::euroOffice());
		$this->assertStatus(200, $owner->lock(), 'owner LOCK');
		$lockId = (string)$owner->lockId();

		$reader = $this->open($this->u2, $file, EditorProfile::euroOffice());
		$relock = $reader->relock('taken-by-reader', $lockId);
		$this->assertStatus(403, $relock, 'read-only LOCK with X-WOPI-OldLock set to the current lock id');
		$this->assertSame('', $relock->getHeaderLine('X-WOPI-Lock'), 'a refused LOCK names no lock');
		$this->assertSame($lockId, $owner->getLock()->getHeaderLine('X-WOPI-Lock'), 'the writer still holds its lock');
	}

	public function testAHolderWhoLosesWriteCannotReleaseItsLockUntilItExpires(): void {
		$file = $this->upload($this->u1, 'template.odt', '/gate-lose-write-unlock.odt');
		$share = $this->share($this->u1, ['path' => '/gate-lose-write-unlock.odt', 'shareType' => 0, 'shareWith' => $this->u2, 'permissions' => self::SHARE_READ_UPDATE]);
		$holder = $this->open($this->u2, $file, EditorProfile::euroOffice());
		$this->assertStatus(200, $holder->lock(), 'LOCK while writable');
		$lockId = (string)$holder->lockId();
		$owner = $this->open($this->u1, $file, EditorProfile::euroOffice());

		$this->updateShare($this->u1, $share['id'], ['permissions' => self::SHARE_READ]);

		$this->assertStatus(403, $holder->unlock(), 'UNLOCK after losing write');
		$this->assertSame($lockId, $owner->getLock()->getHeaderLine('X-WOPI-Lock'), 'the lock stays');
		$this->assertStatus(409, $owner->lock(), 'another writer can\'t lock while it lasts');

		$locks = Server::get(WopiLockMapper::class);
		$lock = $locks->findByFileId($file->getId());
		$this->assertNotNull($lock);
		$lock->setExpiry(time() - 60);
		$locks->update($lock);

		$this->assertSame('', $owner->getLock()->getHeaderLine('X-WOPI-Lock'), 'the lock has expired');
		$this->assertStatus(200, $owner->lock(), 'another writer locks once it expired');
	}

	/** $other's UNLOCK, with the right lock id or a wrong one, is refused without naming the lock, and $writer can still save. */
	private function assertTheWriterKeepsTheLock(WopiSession $writer, WopiSession $other, string $lockId): void {
		foreach (['the current lock id' => $lockId, 'a wrong lock id' => 'not-' . $lockId] as $label => $id) {
			$unlock = $other->unlockWith($id);
			$this->assertStatus(403, $unlock, 'UNLOCK without write, with ' . $label);
			$this->assertSame('', $unlock->getHeaderLine('X-WOPI-Lock'), 'a refused UNLOCK names no lock');
		}
		$this->assertSame($lockId, $writer->getLock()->getHeaderLine('X-WOPI-Lock'), 'the writer still holds the lock');
		$this->assertStatus(200, $writer->putFile(self::fixture('template.ods'), lockFirst: false), 'the writer saves under its lock');
	}

	public function testAUserWhoLosesWriteIsReadOnlyOnTheNextRequest(): void {
		$file = $this->upload($this->u1, 'template.odt', '/gate-lose-write.odt');
		$share = $this->share($this->u1, ['path' => '/gate-lose-write.odt', 'shareType' => 0, 'shareWith' => $this->u2, 'permissions' => self::SHARE_READ_UPDATE]);
		$editor = $this->open($this->u2, $file, EditorProfile::euroOffice());
		$this->assertCheckFileInfo($editor, ['UserCanWrite' => '1']);

		$this->updateShare($this->u1, $share['id'], ['permissions' => self::SHARE_READ]);

		$editor->checkFileInfo = null;
		$this->assertCheckFileInfo($editor, ['UserCanWrite' => '']);
		$this->assertStatus(403, $editor->lock(), 'LOCK after losing write');
		$this->assertStatus(200, $editor->getFile(), 'GetFile after losing write');
	}

	/**
	 * A session whose user lost write is refused PutFile, even while it holds the lock.
	 */
	public function testAUserWhoLosesWriteCannotSaveEvenHoldingTheLock(): void {
		$file = $this->upload($this->u1, 'template.odt', '/gate-lose-write-save.odt');
		$share = $this->share($this->u1, ['path' => '/gate-lose-write-save.odt', 'shareType' => 0, 'shareWith' => $this->u2, 'permissions' => self::SHARE_READ_UPDATE]);
		$editor = $this->open($this->u2, $file, EditorProfile::euroOffice());
		$this->assertCheckFileInfo($editor, ['UserCanWrite' => '1']);
		$this->assertStatus(200, $editor->lock(), 'LOCK while writable');

		$this->updateShare($this->u1, $share['id'], ['permissions' => self::SHARE_READ]);

		$this->assertStatus(403, $editor->putFile(self::fixture('template.ods')), 'PutFile after losing write');
		$this->assertSame(self::fixture('template.odt'), $this->userFolder($this->u1)->get('/gate-lose-write-save.odt')->getContent());
	}

	public function testAnUnsharedRecipientLosesAccessOnTheNextRequest(): void {
		$file = $this->upload($this->u1, 'template.odt', '/gate-unshare.odt');
		$share = $this->share($this->u1, ['path' => '/gate-unshare.odt', 'shareType' => 0, 'shareWith' => $this->u2, 'permissions' => self::SHARE_READ_UPDATE]);
		$editor = $this->open($this->u2, $file, EditorProfile::euroOffice());
		$this->assertStatus(200, $editor->checkFileInfo(), 'CheckFileInfo while shared');

		$this->unshare($this->u1, $share['id']);

		$this->assertStatus(404, $editor->checkFileInfo(), 'CheckFileInfo once unshared');
		$this->assertStatus(404, $editor->getFile(), 'GetFile once unshared');
		$this->assertStatus(404, $editor->putFile(self::fixture('template.ods')), 'PutFile once unshared');
		$this->assertSame(self::fixture('template.odt'), $this->userFolder($this->u1)->get('/gate-unshare.odt')->getContent());
	}

	public function testADisabledEditorLosesAccess(): void {
		$file = $this->upload($this->u2, 'template.odt', '/gate-disabled.odt');
		$editor = $this->open($this->u2, $file, EditorProfile::euroOffice());
		$this->assertStatus(200, $editor->checkFileInfo(), 'CheckFileInfo while enabled');

		Server::get(IUserManager::class)->get($this->u2)?->setEnabled(false);

		$this->assertStatus(404, $editor->checkFileInfo(), 'CheckFileInfo once disabled');
		$this->assertStatus(404, $editor->getFile(), 'GetFile once disabled');
	}

	public function testADisabledLinkVisitorLosesAccess(): void {
		$this->upload($this->u1, 'template.odt', '/gate-disabled-link.odt');
		$share = $this->share($this->u1, ['path' => '/gate-disabled-link.odt', 'shareType' => 3, 'permissions' => self::SHARE_READ]);
		$visitor = $this->openShare((string)$share['token'], EditorProfile::euroOffice(), asUser: $this->u2);
		$this->assertStatus(200, $visitor->checkFileInfo(), 'CheckFileInfo while enabled');

		Server::get(IUserManager::class)->get($this->u2)?->setEnabled(false);

		$this->assertStatus(404, $visitor->checkFileInfo(), 'CheckFileInfo once disabled');
	}

	public function testDownloadForbiddenOnAUserShareAppliesOnTheNextRequest(): void {
		$file = $this->upload($this->u1, 'template.odt', '/gate-hide-download.odt');
		$share = $this->share($this->u1, ['path' => '/gate-hide-download.odt', 'shareType' => 0, 'shareWith' => $this->u2, 'permissions' => self::SHARE_READ]);
		$viewer = $this->open($this->u2, $file, EditorProfile::euroOffice());
		$this->assertCheckFileInfo($viewer, ['DisableExport' => '', 'DisablePrint' => '', 'DisableCopy' => '']);

		$this->updateShare($this->u1, $share['id'], ['attributes' => (string)json_encode([['scope' => 'permissions', 'key' => 'download', 'value' => false]])]);

		$viewer->checkFileInfo = null;
		$this->assertCheckFileInfo($viewer, ['DisableExport' => '1', 'DisablePrint' => '1', 'DisableCopy' => '1', 'CopyPasteRestrictions' => 'BlockAll']);
	}

	public function testGetFileIsRefusedWhereWebDavRefusesTheContent(): void {
		$appConfig = Server::get(IAppConfig::class);
		$appConfig->setValueBool('core', 'shareapi_allow_view_without_download', false);
		self::waitForWebServerConfig();
		try {
			$file = $this->upload($this->u1, 'template.odt', '/gate-view-only.odt');
			$this->share($this->u1, [
				'path' => '/gate-view-only.odt', 'shareType' => 0, 'shareWith' => $this->u2, 'permissions' => self::SHARE_READ,
				'attributes' => (string)json_encode([['scope' => 'permissions', 'key' => 'download', 'value' => false]]),
			]);
			$viewer = $this->open($this->u2, $file, EditorProfile::euroOffice());

			// Precondition: WebDAV refuses the content to this recipient.
			$dav = static::$http->get('/remote.php/dav/files/' . $this->u2 . '/gate-view-only.odt', ['auth' => [$this->u2, self::PASSWORD]]);
			$this->assertStatus(403, $dav, 'WebDAV GET');

			$this->assertStatus(403, $viewer->getFile(), 'GetFile');
		} finally {
			$appConfig->deleteKey('core', 'shareapi_allow_view_without_download');
			self::waitForWebServerConfig();
		}
	}
}
