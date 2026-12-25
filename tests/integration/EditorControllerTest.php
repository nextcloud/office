<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * Ports WOPI_TEST_RESULTS.md row 21. Discovery comes from the StubEditor, which
 * advertises an edit action for docx only.
 */

namespace OCA\Office\Tests\Integration;

use OCP\IConfig;
use OCP\Server;

class EditorControllerTest extends IntegrationTestCase {
	public function testOpenReturns401WithoutAuth(): void {
		$response = static::$http->get('/index.php/apps/office/open?fileId=1');

		$this->assertSame(401, $response->getStatusCode());
	}

	public function testOpenReturns404ForNonexistentFile(): void {
		$response = static::$http->get('/index.php/apps/office/open?fileId=999999999', [
			'auth' => [static::TEST_USER, static::TEST_PASSWORD],
		]);

		$this->assertSame(404, $response->getStatusCode());
	}

	public function testOpenHandsTheEditorAUrlItCanOpenTheFileWith(): void {
		$file = $this->createTestFile('editor-open.docx');

		$response = static::$http->get('/index.php/apps/office/open?fileId=' . $file->getId(), [
			'auth' => [static::TEST_USER, static::TEST_PASSWORD],
		]);

		$this->assertSame(200, $response->getStatusCode());
		$editorUrl = $this->editorUrlFrom($response);
		$this->assertStringStartsWith(static::$editor->url . '/hosting/wopi/word/edit?', $editorUrl);
		parse_str((string)parse_url($editorUrl, PHP_URL_QUERY), $query);
		$this->assertEditorUrlAddresses($file->getId(), $editorUrl);
		$this->assertStringContainsString(static::$editor->url, $response->getHeaderLine('Content-Security-Policy'));

		$checkFileInfo = $this->checkFileInfoFromEditorUrl($editorUrl);
		$this->assertSame(200, $checkFileInfo->getStatusCode());
		$body = json_decode((string)$checkFileInfo->getBody(), true);
		$this->assertSame('editor-open.docx', $body['BaseFileName']);
		$this->assertSame(static::TEST_USER, $body['UserId']);
	}

	public function testOpenGivesAPhoneTheMobileEditor(): void {
		$file = $this->createTestFile('editor-phone.docx');

		$response = static::$http->get('/index.php/apps/office/open?fileId=' . $file->getId(), [
			'auth' => [static::TEST_USER, static::TEST_PASSWORD],
			'headers' => ['User-Agent' => 'Mozilla/5.0 (Linux; Android 14; Pixel 8) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Mobile Safari/537.36'],
		]);

		$this->assertSame(200, $response->getStatusCode());
		$this->assertStringStartsWith(static::$editor->url . '/hosting/wopi/word/edit?mobile=1&', $this->editorUrlFrom($response));
	}

	/** Collabora offers a PDF only for viewing with comments. */
	public function testOpenOpensAFileTheEditorOffersOnlyAsViewComment(): void {
		$file = $this->createTestFile('editor-open.pdf');

		$response = static::$http->get('/index.php/apps/office/open?fileId=' . $file->getId(), [
			'auth' => [static::TEST_USER, static::TEST_PASSWORD],
		]);

		$this->assertSame(200, $response->getStatusCode());
		$this->assertStringStartsWith(static::$editor->url . '/hosting/wopi/word/view_comment?', $this->editorUrlFrom($response));
	}

	public function testOpenOpensAFileWhoseExtensionIsUpperCase(): void {
		$file = $this->createTestFile('EDITOR-OPEN.DOCX');

		$response = static::$http->get('/index.php/apps/office/open?fileId=' . $file->getId(), [
			'auth' => [static::TEST_USER, static::TEST_PASSWORD],
		]);

		$this->assertSame(200, $response->getStatusCode());
		$this->assertStringStartsWith(static::$editor->url . '/hosting/wopi/word/edit?', $this->editorUrlFrom($response));
	}

	public function testOpenAsksBeforeEditingATypeSavingCanDamageAndIssuesNoSession(): void {
		$file = $this->createTestFile('editor-macros.dotm');

		$response = static::$http->get('/index.php/apps/office/open?fileId=' . $file->getId(), [
			'auth' => [static::TEST_USER, static::TEST_PASSWORD],
		]);

		$this->assertAsksBeforeEditing('editor-macros.dotm', $response);
		$this->assertSame(0, $this->sessionsOn($file->getId()));
	}

	public function testOpenReadOnlyAfterTheWarningCannotChangeTheFile(): void {
		$file = $this->createTestFile('editor-macros-view.dotm', 'as it was');

		$response = static::$http->get('/index.php/apps/office/open?fileId=' . $file->getId() . '&mode=view', [
			'auth' => [static::TEST_USER, static::TEST_PASSWORD],
		]);

		$this->assertSame(200, $response->getStatusCode());
		$editorUrl = $this->editorUrlFrom($response);
		$this->assertStringStartsWith(static::$editor->url . '/hosting/wopi/word/view?', $editorUrl);
		$this->assertCannotWrite($file->getId(), $editorUrl);
		$this->assertSame('as it was', static::$userFolder->get('editor-macros-view.dotm')->getContent());
	}

	public function testOpenEditsAfterTheWarningWhenAsked(): void {
		$file = $this->createTestFile('editor-macros-edit.dotm');

		$response = static::$http->get('/index.php/apps/office/open?fileId=' . $file->getId() . '&mode=edit', [
			'auth' => [static::TEST_USER, static::TEST_PASSWORD],
		]);

		$this->assertSame(200, $response->getStatusCode());
		$editorUrl = $this->editorUrlFrom($response);
		$this->assertStringStartsWith(static::$editor->url . '/hosting/wopi/word/edit?', $editorUrl);
		$this->assertTrue(json_decode((string)$this->checkFileInfoFromEditorUrl($editorUrl)->getBody(), true)['UserCanWrite']);
	}

	public function testOpenReturns415ForAFileTypeTheEditorDoesNotHandle(): void {
		$file = $this->createTestFile('editor-open.txt');

		$response = static::$http->get('/index.php/apps/office/open?fileId=' . $file->getId(), [
			'auth' => [static::TEST_USER, static::TEST_PASSWORD],
		]);

		$this->assertSame(415, $response->getStatusCode());
	}

	public function testOpenStartsTheEditorInTheUsersLanguageRegionAndTheme(): void {
		$config = Server::get(IConfig::class);
		$config->setUserValue(static::TEST_USER, 'core', 'lang', 'de');
		$config->setUserValue(static::TEST_USER, 'core', 'locale', 'de_AT');
		$config->setUserValue(static::TEST_USER, 'theming', 'enabled-themes', '["dark"]');
		try {
			$file = $this->createTestFile('editor-language.docx');

			$response = static::$http->get('/index.php/apps/office/open?fileId=' . $file->getId(), [
				'auth' => [static::TEST_USER, static::TEST_PASSWORD],
			]);

			$this->assertSame(200, $response->getStatusCode());
			parse_str((string)parse_url($this->editorUrlFrom($response), PHP_URL_QUERY), $query);
			$this->assertSame('de', $query['ui'] ?? null);
			$this->assertSame('de-AT', $query['rs'] ?? null);
			$this->assertSame('2', $query['thm'] ?? null);
			$this->assertArrayNotHasKey('dchat', $query, 'placeholders without a value are dropped');
			$this->assertArrayNotHasKey('embed', $query, 'placeholders without a value are dropped');
		} finally {
			$config->deleteUserValue(static::TEST_USER, 'core', 'lang');
			$config->deleteUserValue(static::TEST_USER, 'core', 'locale');
			$config->deleteUserValue(static::TEST_USER, 'theming', 'enabled-themes');
		}
	}
}
