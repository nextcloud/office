<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * Ports WOPI_TEST_RESULTS.md rows 1-18 (CheckFileInfo, GetFile, PutFile, the
 * lock protocol) plus RenameFile, which had no coverage anywhere before this
 * suite. Every request goes over real HTTP to a running Nextcloud + this app.
 */

namespace OCA\Office\Tests\Integration;

use OCA\Office\Db\WopiMapper;
use OCA\Office\Service\WopiTokenIssuer;
use OCP\Server;

class WopiProtocolTest extends IntegrationTestCase {
	public function testCheckFileInfoReturnsMetadataForValidToken(): void {
		$file = $this->createTestFile('checkfileinfo.docx');
		$issued = $this->generateToken($file);

		$response = static::$http->get($this->wopiFilesUrl($file->getId(), $issued->token()));

		$this->assertSame(200, $response->getStatusCode());
		$body = json_decode((string)$response->getBody(), true);
		$this->assertSame('checkfileinfo.docx', $body['BaseFileName']);
		$this->assertSame(static::TEST_USER, $body['UserId']);
		$this->assertTrue($body['UserCanWrite']);
		$this->assertFalse($body['IsAnonymousUser']);
	}

	/**
	 * On an install under a web root the token keeps the browser's address with it, and an
	 * editor that compares origins as strings would drop every message from the host page.
	 */
	public function testCheckFileInfoSendsTheOriginOfAnInstallUnderAWebRoot(): void {
		$file = $this->createTestFile('web-root-origin.docx');
		$token = Server::get(WopiMapper::class)->generateFileToken(
			fileId: $file->getId(),
			ownerUid: static::TEST_USER,
			editorUid: static::TEST_USER,
			version: (string)$file->getMTime(),
			ceiling: WopiTokenIssuer::ceiling(canWrite: true, hideDownload: false, throughLink: false),
			serverHost: 'https://cloud.example/nc/',
		);

		$body = json_decode((string)static::$http->get($this->wopiFilesUrl($file->getId(), $token->token()))->getBody(), true);

		$this->assertSame('https://cloud.example', $body['PostMessageOrigin'] ?? null);
	}

	public function testCheckFileInfoReturns401ForUnknownToken(): void {
		$file = $this->createTestFile('checkfileinfo-unknown.docx');

		$response = static::$http->get($this->wopiFilesUrl($file->getId(), 'not-a-real-token'));

		$this->assertSame(401, $response->getStatusCode());
	}

	public function testGetFileReturnsBinaryBody(): void {
		$file = $this->createTestFile('getfile.docx', 'exact file content for GetFile');
		$issued = $this->generateToken($file);

		$response = static::$http->get($this->wopiContentsUrl($file->getId(), $issued->token()));

		$this->assertSame(200, $response->getStatusCode());
		$this->assertSame('exact file content for GetFile', (string)$response->getBody());
		$this->assertSame('application/octet-stream', $response->getHeaderLine('Content-Type'));
	}

	/** @return array<string, array{?string, int}> */
	public static function maxExpectedSizes(): array {
		return [
			'an expected size below the file\'s' => ['99', 412],
			'the file\'s size' => ['100', 200],
			'none' => [null, 200],
		];
	}

	/** An editor's X-WOPI-MaxExpectedSize below the file's size is refused with 412 instead of the file. */
	#[\PHPUnit\Framework\Attributes\DataProvider('maxExpectedSizes')]
	public function testGetFileRefusesAFileLargerThanTheEditorExpects(?string $maxExpectedSize, int $status): void {
		$file = $this->createTestFile('getfile-max-expected-size.docx', str_repeat('x', 100));
		$issued = $this->generateToken($file);

		$response = static::$http->get($this->wopiContentsUrl($file->getId(), $issued->token()), [
			'headers' => $maxExpectedSize === null ? [] : ['X-WOPI-MaxExpectedSize' => $maxExpectedSize],
		]);

		$this->assertSame($status, $response->getStatusCode());
		if ($status === 200) {
			$this->assertSame(str_repeat('x', 100), (string)$response->getBody());
		}
	}

	public function testGetFileRangeReturnsPartialContent(): void {
		$content = str_repeat('0123456789', 20); // 200 bytes
		$file = $this->createTestFile('getfile-range.docx', $content);
		$issued = $this->generateToken($file);

		$response = static::$http->get($this->wopiContentsUrl($file->getId(), $issued->token()), [
			'headers' => ['Range' => 'bytes=0-99'],
		]);

		$this->assertSame(206, $response->getStatusCode());
		$this->assertSame('bytes 0-99/200', $response->getHeaderLine('Content-Range'));
		$this->assertSame(substr($content, 0, 100), (string)$response->getBody());
	}

	public function testGetFileRangeBeyondEofReturns416(): void {
		$content = str_repeat('a', 50);
		$file = $this->createTestFile('getfile-416.docx', $content);
		$issued = $this->generateToken($file);

		$response = static::$http->get($this->wopiContentsUrl($file->getId(), $issued->token()), [
			'headers' => ['Range' => 'bytes=99999-'],
		]);

		$this->assertSame(416, $response->getStatusCode());
		$this->assertSame('bytes */50', $response->getHeaderLine('Content-Range'));
	}

	/**
	 * WOPI_TEST_RESULTS.md row 5 documented "PutFile, no lock held -> 200"
	 * without noting file size. Verified live in this environment: that only
	 * holds for an EMPTY file - see testPutFileOnNonEmptyFileWithNoLockReturns409
	 * below for the H-3 fix (commit 71e4f08) that now requires a lock for any
	 * non-empty save.
	 */
	public function testPutFileOnEmptyFileWithNoLockSucceeds(): void {
		$file = $this->createTestFile('putfile-empty.docx', '');
		$issued = $this->generateToken($file);

		$response = static::$http->post($this->wopiContentsUrl($file->getId(), $issued->token()), [
			'body' => 'first content, file was empty',
		]);

		$this->assertSame(200, $response->getStatusCode());
	}

	public function testPutFileOnNonEmptyFileWithNoLockReturns409(): void {
		$file = $this->createTestFile('putfile-nonempty.docx', 'not empty');
		$issued = $this->generateToken($file);

		$response = static::$http->post($this->wopiContentsUrl($file->getId(), $issued->token()), [
			'body' => 'attempted overwrite without a lock',
		]);

		$this->assertSame(409, $response->getStatusCode());
		$this->assertSame('', $response->getHeaderLine('X-WOPI-Lock'));
		$this->assertNotEmpty($response->getHeaderLine('X-WOPI-LockFailureReason'));
	}

	public function testPutFileWithCorrectLockSucceeds(): void {
		$file = $this->createTestFile('putfile-locked.docx', 'not empty');
		$issued = $this->generateToken($file);
		$filesUrl = $this->wopiFilesUrl($file->getId(), $issued->token());

		$lockResponse = static::$http->post($filesUrl, ['headers' => ['X-WOPI-Override' => 'LOCK', 'X-WOPI-Lock' => 'put-lock']]);
		$this->assertSame(200, $lockResponse->getStatusCode());

		$response = static::$http->post($this->wopiContentsUrl($file->getId(), $issued->token()), [
			'headers' => ['X-WOPI-Lock' => 'put-lock'],
			'body' => 'new content, correctly locked',
		]);

		$this->assertSame(200, $response->getStatusCode());
		$body = json_decode((string)$response->getBody(), true);
		$this->assertArrayHasKey('LastModifiedTime', $body);
	}

	public function testPutFileWithoutMatchingLockReturns409(): void {
		$file = $this->createTestFile('putfile-wronglock.docx', 'not empty');
		$issued = $this->generateToken($file);
		$filesUrl = $this->wopiFilesUrl($file->getId(), $issued->token());

		static::$http->post($filesUrl, ['headers' => ['X-WOPI-Override' => 'LOCK', 'X-WOPI-Lock' => 'holder-lock']]);

		$response = static::$http->post($this->wopiContentsUrl($file->getId(), $issued->token()), [
			'headers' => ['X-WOPI-Lock' => 'wrong-lock'],
			'body' => 'should be rejected',
		]);

		$this->assertSame(409, $response->getStatusCode());
		$this->assertSame('holder-lock', $response->getHeaderLine('X-WOPI-Lock'));
	}

	public function testPutFileWithStaleTimestampReturns409(): void {
		$file = $this->createTestFile('putfile-timestamp.docx', 'not empty');
		$issued = $this->generateToken($file);
		$filesUrl = $this->wopiFilesUrl($file->getId(), $issued->token());

		static::$http->post($filesUrl, ['headers' => ['X-WOPI-Override' => 'LOCK', 'X-WOPI-Lock' => 'version-lock']]);

		$response = static::$http->post($this->wopiContentsUrl($file->getId(), $issued->token()), [
			'headers' => ['X-WOPI-Lock' => 'version-lock', 'X-COOL-WOPI-Timestamp' => '2000-01-01T00:00:00.000Z'],
			'body' => 'stale version write attempt',
		]);

		$this->assertSame(409, $response->getStatusCode());
		$this->assertSame(['COOLStatusCode' => 1010], json_decode((string)$response->getBody(), true));
	}

	public function testLockNewFileReturns200(): void {
		$file = $this->createTestFile('lock-new.docx');
		$issued = $this->generateToken($file);

		$response = static::$http->post($this->wopiFilesUrl($file->getId(), $issued->token()), [
			'headers' => ['X-WOPI-Override' => 'LOCK', 'X-WOPI-Lock' => 'lock-1'],
		]);

		$this->assertSame(200, $response->getStatusCode());
	}

	public function testGetLockReturnsLockId(): void {
		$file = $this->createTestFile('get-lock.docx');
		$issued = $this->generateToken($file);
		$filesUrl = $this->wopiFilesUrl($file->getId(), $issued->token());

		static::$http->post($filesUrl, ['headers' => ['X-WOPI-Override' => 'LOCK', 'X-WOPI-Lock' => 'lock-2']]);
		$response = static::$http->post($filesUrl, ['headers' => ['X-WOPI-Override' => 'GET_LOCK']]);

		$this->assertSame(200, $response->getStatusCode());
		$this->assertSame('lock-2', $response->getHeaderLine('X-WOPI-Lock'));
	}

	public function testLockDifferentIdReturns409(): void {
		$file = $this->createTestFile('lock-conflict.docx');
		$issued = $this->generateToken($file);
		$filesUrl = $this->wopiFilesUrl($file->getId(), $issued->token());

		static::$http->post($filesUrl, ['headers' => ['X-WOPI-Override' => 'LOCK', 'X-WOPI-Lock' => 'holder']]);
		$response = static::$http->post($filesUrl, ['headers' => ['X-WOPI-Override' => 'LOCK', 'X-WOPI-Lock' => 'challenger']]);

		$this->assertSame(409, $response->getStatusCode());
		$this->assertSame('holder', $response->getHeaderLine('X-WOPI-Lock'));
		$this->assertNotEmpty($response->getHeaderLine('X-WOPI-LockFailureReason'));
	}

	public function testLockSameIdIsIdempotent(): void {
		$file = $this->createTestFile('lock-idempotent.docx');
		$issued = $this->generateToken($file);
		$filesUrl = $this->wopiFilesUrl($file->getId(), $issued->token());

		static::$http->post($filesUrl, ['headers' => ['X-WOPI-Override' => 'LOCK', 'X-WOPI-Lock' => 'same-id']]);
		$response = static::$http->post($filesUrl, ['headers' => ['X-WOPI-Override' => 'LOCK', 'X-WOPI-Lock' => 'same-id']]);

		$this->assertSame(200, $response->getStatusCode());
	}

	public function testRefreshLockReturns200(): void {
		$file = $this->createTestFile('refresh-lock.docx');
		$issued = $this->generateToken($file);
		$filesUrl = $this->wopiFilesUrl($file->getId(), $issued->token());

		static::$http->post($filesUrl, ['headers' => ['X-WOPI-Override' => 'LOCK', 'X-WOPI-Lock' => 'refresh-me']]);
		$response = static::$http->post($filesUrl, ['headers' => ['X-WOPI-Override' => 'REFRESH_LOCK', 'X-WOPI-Lock' => 'refresh-me']]);

		$this->assertSame(200, $response->getStatusCode());
	}

	public function testUnlockReturns200(): void {
		$file = $this->createTestFile('unlock.docx');
		$issued = $this->generateToken($file);
		$filesUrl = $this->wopiFilesUrl($file->getId(), $issued->token());

		static::$http->post($filesUrl, ['headers' => ['X-WOPI-Override' => 'LOCK', 'X-WOPI-Lock' => 'to-unlock']]);
		$response = static::$http->post($filesUrl, ['headers' => ['X-WOPI-Override' => 'UNLOCK', 'X-WOPI-Lock' => 'to-unlock']]);

		$this->assertSame(200, $response->getStatusCode());
	}

	public function testGetLockAfterUnlockReturnsEmptyHeader(): void {
		$file = $this->createTestFile('get-lock-after-unlock.docx');
		$issued = $this->generateToken($file);
		$filesUrl = $this->wopiFilesUrl($file->getId(), $issued->token());

		static::$http->post($filesUrl, ['headers' => ['X-WOPI-Override' => 'LOCK', 'X-WOPI-Lock' => 'temp']]);
		static::$http->post($filesUrl, ['headers' => ['X-WOPI-Override' => 'UNLOCK', 'X-WOPI-Lock' => 'temp']]);
		$response = static::$http->post($filesUrl, ['headers' => ['X-WOPI-Override' => 'GET_LOCK']]);

		$this->assertSame(200, $response->getStatusCode());
		$this->assertSame('', $response->getHeaderLine('X-WOPI-Lock'));
	}

	public function testUnlockAndRelockValid(): void {
		$file = $this->createTestFile('unlockandrelock.docx');
		$issued = $this->generateToken($file);
		$filesUrl = $this->wopiFilesUrl($file->getId(), $issued->token());

		static::$http->post($filesUrl, ['headers' => ['X-WOPI-Override' => 'LOCK', 'X-WOPI-Lock' => 'old']]);
		$response = static::$http->post($filesUrl, [
			'headers' => ['X-WOPI-Override' => 'LOCK', 'X-WOPI-Lock' => 'new', 'X-WOPI-OldLock' => 'old'],
		]);

		$this->assertSame(200, $response->getStatusCode());

		$getLock = static::$http->post($filesUrl, ['headers' => ['X-WOPI-Override' => 'GET_LOCK']]);
		$this->assertSame('new', $getLock->getHeaderLine('X-WOPI-Lock'));
	}

	public function testUnlockAndRelockWrongOldReturns409(): void {
		$file = $this->createTestFile('unlockandrelock-wrong.docx');
		$issued = $this->generateToken($file);
		$filesUrl = $this->wopiFilesUrl($file->getId(), $issued->token());

		static::$http->post($filesUrl, ['headers' => ['X-WOPI-Override' => 'LOCK', 'X-WOPI-Lock' => 'actual-old']]);
		$response = static::$http->post($filesUrl, [
			'headers' => ['X-WOPI-Override' => 'LOCK', 'X-WOPI-Lock' => 'new', 'X-WOPI-OldLock' => 'wrong-old'],
		]);

		$this->assertSame(409, $response->getStatusCode());
		$this->assertSame('actual-old', $response->getHeaderLine('X-WOPI-Lock'));
	}

	public function testRenameFileSucceeds(): void {
		$file = $this->createTestFile('rename-me.docx');
		$issued = $this->generateToken($file);
		$filesUrl = $this->wopiFilesUrl($file->getId(), $issued->token());

		static::$http->post($filesUrl, ['headers' => ['X-WOPI-Override' => 'LOCK', 'X-WOPI-Lock' => 'rename-lock']]);
		$response = static::$http->post($filesUrl, [
			'headers' => [
				'X-WOPI-Override' => 'RENAME_FILE',
				'X-WOPI-RequestedName' => 'renamed-integration-file',
				'X-WOPI-Lock' => 'rename-lock',
			],
		]);

		$this->assertSame(200, $response->getStatusCode());
		$body = json_decode((string)$response->getBody(), true);
		$this->assertSame('renamed-integration-file.docx', $body['Name']);
	}

	public function testRenameFileRejectsANameTheServerForbids(): void {
		$file = $this->createTestFile('rename-forbidden.docx');
		$issued = $this->generateToken($file);
		$filesUrl = $this->wopiFilesUrl($file->getId(), $issued->token());

		static::$http->post($filesUrl, ['headers' => ['X-WOPI-Override' => 'LOCK', 'X-WOPI-Lock' => 'rename-lock']]);
		foreach (['..\\..\\evil', 'evil/name'] as $name) {
			$response = static::$http->post($filesUrl, [
				'headers' => [
					'X-WOPI-Override' => 'RENAME_FILE',
					'X-WOPI-RequestedName' => $name,
					'X-WOPI-Lock' => 'rename-lock',
				],
			]);

			$this->assertSame(400, $response->getStatusCode(), "should reject: $name");
			$this->assertNotEmpty($response->getHeaderLine('X-WOPI-InvalidFileNameError'));
		}
	}

	public function testCheckFileInfoAdvertisesALengthARenameOfThatManyAsciiCharactersKeepsWhole(): void {
		$file = $this->createTestFile('name-limit.docx');
		$filesUrl = $this->wopiFilesUrl($file->getId(), $this->generateToken($file)->token());
		$maxLength = json_decode((string)static::$http->get($filesUrl)->getBody(), true)['FileNameMaxLength'] ?? null;
		$this->assertSame(245, $maxLength);
		static::$http->post($filesUrl, ['headers' => ['X-WOPI-Override' => 'LOCK', 'X-WOPI-Lock' => 'length-lock']]);

		$atTheLimit = $this->renameTo($filesUrl, str_repeat('a', $maxLength), 'length-lock');

		$this->assertSame(200, $atTheLimit->getStatusCode());
		$this->assertSame(str_repeat('a', $maxLength) . '.docx', json_decode((string)$atTheLimit->getBody(), true)['Name']);
	}

	/**
	 * What Euro-Office sends: at most FileNameMaxLength UTF-16 code units, which in UTF-8 can be
	 * up to three times as many bytes.
	 *
	 * @return array<string, array{string, string}>
	 */
	public static function namesOverTheByteBudget(): array {
		return [
			'one byte each, one too many' => [str_repeat('b', 246), str_repeat('b', 245)],
			'two bytes each' => [str_repeat('ж', 245), str_repeat('ж', 122)],
			'three bytes each' => [str_repeat('日', 245), str_repeat('日', 81)],
			'four bytes each' => [str_repeat('😀', 122), str_repeat('😀', 61)],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('namesOverTheByteBudget')]
	public function testRenameFileKeepsAsMuchOfALongNameAsNextcloudTakes(string $requested, string $kept): void {
		$file = $this->createTestFile('name-budget.docx');
		$filesUrl = $this->wopiFilesUrl($file->getId(), $this->generateToken($file)->token());
		static::$http->post($filesUrl, ['headers' => ['X-WOPI-Override' => 'LOCK', 'X-WOPI-Lock' => 'budget-lock']]);

		$response = $this->renameTo($filesUrl, $requested, 'budget-lock');

		$this->assertSame(200, $response->getStatusCode(), $response->getHeaderLine('X-WOPI-InvalidFileNameError'));
		$this->assertSame($kept . '.docx', json_decode((string)$response->getBody(), true)['Name']);
		$this->assertSame($kept . '.docx', static::$userFolder->getById($file->getId())[0]->getName());
	}

	public function testCheckFileInfoLinksToAFilesPageForTheFilesFolderThatAnswersWithoutARedirect(): void {
		if (static::$userFolder->nodeExists('cfi-location')) {
			static::$userFolder->get('cfi-location')->delete();
		}
		$file = static::$userFolder->newFolder('cfi-location')->newFile('located.docx', "content\n");

		$body = json_decode((string)static::$http->get($this->wopiFilesUrl($file->getId(), $this->generateToken($file)->token()))->getBody(), true);
		$this->assertSame('cfi-location', $body['BreadcrumbFolderName'] ?? null);
		$this->assertIsString($body['BreadcrumbFolderUrl'] ?? null);

		$link = parse_url($body['BreadcrumbFolderUrl']);
		parse_str($link['query'] ?? '', $query);
		$this->assertStringEndsWith('/apps/files/files/' . $file->getId(), $link['path'] ?? '');
		$this->assertSame('/cfi-location', $query['dir'] ?? null);
		$this->assertSame('false', $query['openfile'] ?? null, 'the file is shown in its folder, not opened again');

		// What the editor's "Open file location" opens, as the user: the Files page itself.
		$response = static::$http->get(($link['path'] ?? '') . '?' . ($link['query'] ?? ''), [
			'auth' => [static::TEST_USER, static::TEST_PASSWORD],
			'allow_redirects' => false,
		]);
		$this->assertSame(200, $response->getStatusCode());
	}

	/**
	 * The editor server may reach Nextcloud by another address than the user's browser
	 * (callback_url): the link is on the address the token was issued for.
	 */
	public function testCheckFileInfoLinksOnTheAddressTheTokenWasIssuedForNotTheOneTheEditorCalled(): void {
		$file = $this->createTestFile('other-host.docx');
		$token = Server::get(WopiMapper::class)->generateFileToken(
			fileId: $file->getId(),
			ownerUid: static::TEST_USER,
			editorUid: static::TEST_USER,
			version: (string)$file->getMTime(),
			ceiling: WopiTokenIssuer::ceiling(canWrite: true, hideDownload: false, throughLink: false),
			serverHost: 'https://browser-facing.example/',
		);

		$body = json_decode((string)static::$http->get($this->wopiFilesUrl($file->getId(), $token->token()))->getBody(), true);

		$this->assertStringStartsWith('https://browser-facing.example/', $body['BreadcrumbFolderUrl'] ?? '');
		$this->assertStringContainsString('/apps/files/files/' . $file->getId() . '?', $body['BreadcrumbFolderUrl'] ?? '');
	}

	public function testCheckFileInfoNamesNoFolderForAFileInTheHomeFolder(): void {
		$file = $this->createTestFile('at-home.docx');

		$body = json_decode((string)static::$http->get($this->wopiFilesUrl($file->getId(), $this->generateToken($file)->token()))->getBody(), true);

		$this->assertArrayHasKey('BreadcrumbFolderUrl', $body);
		$this->assertArrayNotHasKey('BreadcrumbFolderName', $body);
	}

	private function renameTo(string $filesUrl, string $name, string $lockId): \Psr\Http\Message\ResponseInterface {
		return static::$http->post($filesUrl, [
			// X-WOPI-RequestedName is UTF-7, as Euro-Office sends it.
			'headers' => ['X-WOPI-Override' => 'RENAME_FILE', 'X-WOPI-RequestedName' => mb_convert_encoding($name, 'UTF-7', 'UTF-8'), 'X-WOPI-Lock' => $lockId],
		]);
	}
}
