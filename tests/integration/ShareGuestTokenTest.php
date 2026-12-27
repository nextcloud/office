<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * Share/guest token flow (ShareController::openShare + WopiTokenIssuer::forShareLink).
 *
 * FIXED (validator-authorized follow-up, see wopi-test-suite-FEEDBACK.md Task A):
 * ShareController::openShare() used to guard the password challenge with
 * `$share->getPassword() !== ''`. OCP\Share\IShare::getPassword() is
 * documented (and verified live here) to return `string|null`, and a share
 * with NO password set returns null, not ''. `null !== ''` is true, so the
 * guard fired for password-LESS shares too: any unauthenticated guest hitting
 * a share link that was never password-protected got redirected to the
 * generic Nextcloud share page instead of ever reaching the WOPI editor - and
 * it masked every branch after it for unauthenticated requests, including the
 * READ-permission check. Fixed in ShareController.php:79 to treat null and ''
 * both as "no password". See wopi-spec-matrix.php row
 * SHARE-guest-blocked-by-password-check-bug (now `tested`, renamed) and
 * wopi-test-suite-RESULTS.md.
 */

namespace OCA\Office\Tests\Integration;

use GuzzleHttp\Cookie\CookieJar;
use OCA\Office\Db\WopiMapper;
use OCA\Office\Exception\UnknownTokenException;
use OCA\Office\Service\WopiTokenIssuer;
use OCP\Constants;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\Server;
use OCP\Share\IManager;
use OCP\Share\IShare;
use PHPUnit\Framework\Attributes\DataProvider;

class ShareGuestTokenTest extends IntegrationTestCase {
	private function createLinkShare(\OCP\Files\File $file, int $permissions, ?string $password = null, bool $hideDownload = false): IShare {
		$shareManager = Server::get(IManager::class);
		$share = $shareManager->newShare();
		$share->setNode($file);
		$share->setShareType(IShare::TYPE_LINK);
		$share->setPermissions($permissions);
		if ($password !== null) {
			$share->setPassword($password);
		}
		$share->setHideDownload($hideDownload);
		$share->setSharedBy(static::TEST_USER);
		$share->setShareOwner(static::TEST_USER);

		return $shareManager->createShare($share);
	}

	public function testOpenShareAsksAGuestBeforeEditingATypeSavingCanDamage(): void {
		$file = $this->createTestFile('share-macros.dotm', 'as it was');
		$share = $this->createLinkShare($file, Constants::PERMISSION_READ | Constants::PERMISSION_UPDATE);
		$url = '/index.php/apps/office/open/share/' . $share->getToken();

		$this->assertAsksBeforeEditing('share-macros.dotm', static::$http->get($url));
		$this->assertSame(0, $this->sessionsOn($file->getId()));

		$readOnly = static::$http->get($url . '?mode=view');
		$this->assertSame(200, $readOnly->getStatusCode());
		$this->assertCannotWrite($file->getId(), $this->editorUrlFrom($readOnly));
		$this->assertSame('as it was', static::$userFolder->get('share-macros.dotm')->getContent());
	}

	public function testOpenShareReturns404ForUnknownToken(): void {
		$response = static::$http->get('/index.php/apps/office/open/share/this-token-does-not-exist', [
			'allow_redirects' => false,
		]);

		$this->assertSame(404, $response->getStatusCode());
	}

	public function testOpenShareLetsUnauthenticatedGuestProceedWithoutPassword(): void {
		$file = $this->createTestFile('share-no-password.docx');
		$share = $this->createLinkShare($file, Constants::PERMISSION_READ | Constants::PERMISSION_UPDATE);
		$this->assertNull($share->getPassword(), 'precondition: share must have no password to exercise the fixed guard');

		$response = static::$http->get('/index.php/apps/office/open/share/' . $share->getToken() . '?guestName=Probe', [
			'allow_redirects' => false,
		]);

		// An unauthenticated guest on a passwordless share is not redirected (it was 303
		// before the fix): it gets the editor, under the name it gave.
		$this->assertSame(200, $response->getStatusCode());
		$this->assertEditorUrlAddresses($file->getId(), $this->editorUrlFrom($response));
		$checkFileInfo = $this->checkFileInfoFromEditorUrl($this->editorUrlFrom($response));
		$this->assertSame(200, $checkFileInfo->getStatusCode());
		$body = json_decode((string)$checkFileInfo->getBody(), true);
		$this->assertTrue($body['IsAnonymousUser']);
		$this->assertSame('Probe', $body['UserFriendlyName']);
		$this->assertTrue($body['UserCanWrite']);
	}

	/** @return array<string, array{int, string}> */
	public static function linkPermissionsAndActions(): array {
		return [
			'view only' => [Constants::PERMISSION_READ, 'view'],
			'can edit' => [Constants::PERMISSION_READ | Constants::PERMISSION_UPDATE, 'edit'],
		];
	}

	/** A link session that can't write opens the editor's view action. */
	#[DataProvider('linkPermissionsAndActions')]
	public function testOpenShareOpensTheEditorsActionForWhatTheLinkLets(int $permissions, string $action): void {
		$file = $this->createTestFile('share-action-' . $action . '.docx');
		$share = $this->createLinkShare($file, $permissions);

		$response = static::$http->get('/index.php/apps/office/open/share/' . $share->getToken() . '?guestName=Probe', [
			'allow_redirects' => false,
		]);

		$this->assertSame(200, $response->getStatusCode());
		$this->assertStringStartsWith(static::$editor->url . '/hosting/wopi/word/' . $action . '?', $this->editorUrlFrom($response));
	}

	public function testOpenShareStartsTheEditorInTheGuestsBrowserLanguage(): void {
		$file = $this->createTestFile('share-language.docx');
		$share = $this->createLinkShare($file, Constants::PERMISSION_READ);

		$response = static::$http->get('/index.php/apps/office/open/share/' . $share->getToken() . '?guestName=Probe', [
			'allow_redirects' => false,
			'headers' => ['Accept-Language' => 'fr'],
		]);

		$this->assertSame(200, $response->getStatusCode());
		parse_str((string)parse_url($this->editorUrlFrom($response), PHP_URL_QUERY), $query);
		$this->assertSame('fr', $query['ui'] ?? null);
		$this->assertSame('fr', $query['rs'] ?? null, 'the locale of the language in use, not en_US');
		$this->assertArrayNotHasKey('thm', $query, 'a guest has no theme of their own');
	}

	public function testOpenShareLetsLoggedInUserWithoutOwnAccessThroughTheLink(): void {
		$file = $this->createTestFile('share-authenticated-visit.docx');
		$share = $this->createLinkShare($file, Constants::PERMISSION_READ | Constants::PERMISSION_UPDATE);

		// admin can't reach the test user's file through their own folder, so the link
		// is their only access: they get the share-scoped token instead of a 403, saved
		// under their own name.
		$response = static::$http->get('/index.php/apps/office/open/share/' . $share->getToken(), [
			'auth' => ['admin', 'admin'],
			'allow_redirects' => false,
		]);

		$this->assertSame(200, $response->getStatusCode());
		$checkFileInfo = $this->checkFileInfoFromEditorUrl($this->editorUrlFrom($response));
		$this->assertSame(200, $checkFileInfo->getStatusCode());
		$body = json_decode((string)$checkFileInfo->getBody(), true);
		$this->assertFalse($body['IsAnonymousUser']);
		$this->assertSame('admin', $body['UserId']);
	}

	public function testOpenShareSendsLoggedInUserWithoutOwnAccessToThePasswordPage(): void {
		$file = $this->createTestFile('share-authenticated-password.docx');
		$share = $this->createLinkShare($file, Constants::PERMISSION_READ, 'Link-password#2026');

		// Being logged in doesn't stand in for the link password when the link is
		// the visitor's only access to the file.
		$response = static::$http->get('/index.php/apps/office/open/share/' . $share->getToken(), [
			'auth' => ['admin', 'admin'],
			'allow_redirects' => false,
		]);

		$this->assertSame(303, $response->getStatusCode());
	}

	/**
	 * A visitor who entered the link's password at /s/{token} can open the document until the password changes;
	 * after that the old password no longer opens a new session.
	 */
	public function testAVisitorWhoEnteredTheLinkPasswordIsAskedAgainOnceItChanges(): void {
		$file = $this->createTestFile('share-password-changes.docx');
		$share = $this->createLinkShare($file, Constants::PERMISSION_READ, 'Link-password#2026');
		$browser = ['cookies' => new CookieJar(), 'allow_redirects' => false];
		$openShare = '/index.php/apps/office/open/share/' . $share->getToken();
		$askedForThePassword = function (string $when) use ($openShare, $browser, $share): void {
			$response = static::$http->get($openShare, $browser);
			$this->assertSame(303, $response->getStatusCode(), $when);
			$this->assertStringEndsWith('/s/' . $share->getToken(), $response->getHeaderLine('Location'), $when);
		};

		$askedForThePassword('opening before the password was entered');

		$prompt = static::$http->get('/index.php/s/' . $share->getToken() . '/authenticate/showShare', $browser);
		$this->assertSame(200, $prompt->getStatusCode());
		$this->assertSame(1, preg_match('/data-requesttoken="([^"]+)"/', (string)$prompt->getBody(), $requestToken));
		$entered = static::$http->post('/index.php/s/' . $share->getToken() . '/authenticate/showShare', $browser + [
			'form_params' => ['password' => 'Link-password#2026', 'requesttoken' => html_entity_decode($requestToken[1])],
		]);
		$this->assertSame(303, $entered->getStatusCode(), 'Nextcloud accepts the link password');

		$this->assertSame(200, static::$http->get($openShare, $browser)->getStatusCode(), 'opening with the password entered');

		$shareManager = Server::get(IManager::class);
		$changed = $shareManager->getShareById('ocinternal:' . $share->getId());
		$changed->setPassword('Other-password#2026');
		$shareManager->updateShare($changed);

		$askedForThePassword('opening after the password changed');
	}

	public function testOpenShareReturns403ForUnreadableShareAsUnauthenticatedGuest(): void {
		$file = $this->createTestFile('share-no-read.docx');
		// A share with neither READ nor UPDATE is nonsensical but the controller
		// guards it explicitly - exercise that guard.
		$share = $this->createLinkShare($file, Constants::PERMISSION_UPDATE);
		// Some share backends silently add READ back; only assert the guard's
		// effect if this environment actually produced a read-less share.
		if (($share->getPermissions() & Constants::PERMISSION_READ) !== 0) {
			$this->markTestSkipped('This Nextcloud version always includes PERMISSION_READ on link shares.');
		}

		// Before the password-guard fix, this branch was unreachable for an
		// unauthenticated guest on a passwordless share (the buggy guard fired
		// first and returned 303). Now that it's fixed, an unauthenticated
		// guest reaches the READ-permission check directly - no auth needed.
		$response = static::$http->get('/index.php/apps/office/open/share/' . $share->getToken(), [
			'allow_redirects' => false,
		]);

		$this->assertSame(403, $response->getStatusCode());
	}

	/**
	 * Exercises the guest-token WOPI mechanics directly (WopiTokenIssuer::forShareLink(),
	 * matching how WOPI_TEST_RESULTS.md's own Phase 1/2 methodology issued tokens
	 * directly via the mapper) so the underlying token/CheckFileInfo behavior for
	 * guests is verified over real HTTP, independent of the ShareController entry point.
	 */
	public function testGuestTokenGrantsAnonymousWopiAccess(): void {
		$file = $this->createTestFile('guest-token.docx', 'guest-accessible content');
		$share = $this->createLinkShare($file, Constants::PERMISSION_READ);

		$issued = Server::get(WopiTokenIssuer::class)->forShareLink(
			fileId: $file->getId(),
			ownerUid: static::TEST_USER,
			shareToken: $share->getToken(),
			editorUid: null,
			guestName: 'Integration Guest',
			canWrite: false,
			hideDownload: true,
			sharePassword: $share->getPassword(),
		);

		$response = static::$http->get($this->wopiFilesUrl($file->getId(), $issued->token()));

		$this->assertSame(200, $response->getStatusCode());
		$body = json_decode((string)$response->getBody(), true);
		$this->assertTrue($body['IsAnonymousUser']);
		$this->assertSame('Integration Guest', $body['UserFriendlyName']);
		$this->assertFalse($body['UserCanWrite']);
		$this->assertTrue($body['HideExportOption']);
		$this->assertTrue($body['DisablePrint']);
	}

	/** @return array<string, array{bool}> */
	public static function hideDownloadSettings(): array {
		return [
			'downloads hidden' => [true],
			'downloads allowed' => [false],
		];
	}

	/**
	 * The editor is told to keep the document's content in it when the link hides downloads:
	 * no copying out and no print option. The link's own setting decides, not the token's.
	 */
	#[DataProvider('hideDownloadSettings')]
	public function testCheckFileInfoRestrictsCopyAndPrintWhenTheLinkHidesDownloads(bool $hideDownload): void {
		$file = $this->createTestFile('hide-download-copy.docx', 'content that stays in the editor');
		$share = $this->createLinkShare($file, Constants::PERMISSION_READ, hideDownload: $hideDownload);
		$issued = Server::get(WopiTokenIssuer::class)->forShareLink(
			fileId: $file->getId(),
			ownerUid: static::TEST_USER,
			shareToken: $share->getToken(),
			editorUid: null,
			guestName: 'Integration Guest',
			canWrite: false,
			hideDownload: false,
			sharePassword: $share->getPassword(),
		);

		$response = static::$http->get($this->wopiFilesUrl($file->getId(), $issued->token()));

		$this->assertSame(200, $response->getStatusCode());
		$body = json_decode((string)$response->getBody(), true);
		foreach (['HideExportOption', 'DisablePrint', 'DisableExport', 'DisableCopy', 'HidePrintOption'] as $flag) {
			$this->assertSame($hideDownload, $body[$flag] ?? null, $flag);
		}
		if ($hideDownload) {
			$this->assertSame('BlockAll', $body['CopyPasteRestrictions'] ?? null, 'CopyPasteRestrictions');
		} else {
			$this->assertArrayNotHasKey('CopyPasteRestrictions', $body);
		}
	}

	public function testDeletingTheShareEndsTheGuestsWopiAccess(): void {
		$file = $this->createTestFile('guest-revoked.docx', 'revocable content');
		$share = $this->createLinkShare($file, Constants::PERMISSION_READ | Constants::PERMISSION_UPDATE);
		$issued = Server::get(WopiTokenIssuer::class)->forShareLink(
			fileId: $file->getId(),
			ownerUid: static::TEST_USER,
			shareToken: $share->getToken(),
			editorUid: null,
			guestName: 'Integration Guest',
			canWrite: true,
			hideDownload: false,
			sharePassword: $share->getPassword(),
		);
		$this->assertSame(200, static::$http->get($this->wopiFilesUrl($file->getId(), $issued->token()))->getStatusCode());

		Server::get(IManager::class)->deleteShare($share);

		// The token goes with the share, though it was still within its TTL: the gate no longer
		// knows it (401). A token that outlived its share would get 404 instead.
		$this->assertSame(401, static::$http->get($this->wopiFilesUrl($file->getId(), $issued->token()))->getStatusCode());
		$this->expectException(UnknownTokenException::class);
		Server::get(WopiMapper::class)->getWopiForToken($issued->token());
	}

	/**
	 * A share can go without a ShareDeletedEvent (its row removed with its owner's account, or by
	 * hand), leaving its tokens behind. The share is looked up again on every WOPI request, so the
	 * token still ends there.
	 */
	public function testAShareGoneWithoutADeleteEventStillEndsTheGuestsWopiAccess(): void {
		$file = $this->createTestFile('guest-share-row-gone.docx', 'revocable content');
		$share = $this->createLinkShare($file, Constants::PERMISSION_READ | Constants::PERMISSION_UPDATE);
		$issued = Server::get(WopiTokenIssuer::class)->forShareLink(
			fileId: $file->getId(),
			ownerUid: static::TEST_USER,
			shareToken: $share->getToken(),
			editorUid: null,
			guestName: 'Integration Guest',
			canWrite: true,
			hideDownload: false,
			sharePassword: $share->getPassword(),
		);
		$this->assertSame(200, static::$http->get($this->wopiFilesUrl($file->getId(), $issued->token()))->getStatusCode());

		$qb = Server::get(IDBConnection::class)->getQueryBuilder();
		$qb->delete('share')->where($qb->expr()->eq('id', $qb->createNamedParameter((int)$share->getId(), IQueryBuilder::PARAM_INT)));
		$this->assertSame(1, $qb->executeStatement());

		$this->assertSame(WopiMapper::hash($issued->token()), Server::get(WopiMapper::class)->getWopiForToken($issued->token())->getTokenHash(), 'the token is still there');
		$this->assertSame(404, static::$http->get($this->wopiFilesUrl($file->getId(), $issued->token()))->getStatusCode());
	}

	public function testCheckFileInfoGivesALinkVisitorNoFileLocation(): void {
		$file = $this->createTestFile('share-no-location.docx');
		$share = $this->createLinkShare($file, Constants::PERMISSION_READ);

		$response = static::$http->get('/index.php/apps/office/open/share/' . $share->getToken() . '?guestName=Probe', ['allow_redirects' => false]);
		$body = json_decode((string)$this->checkFileInfoFromEditorUrl($this->editorUrlFrom($response))->getBody(), true);

		$this->assertArrayNotHasKey('BreadcrumbFolderUrl', $body);
		$this->assertArrayNotHasKey('BreadcrumbFolderName', $body);
		$this->assertSame(245, $body['FileNameMaxLength'] ?? null);
	}
}
