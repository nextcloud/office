<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Tests\Integration;

use OCA\Office\AppInfo\Application;
use OCP\AppFramework\Http\TemplateResponse;
use PHPUnit\Framework\TestCase;

/**
 * Each page template adds the stylesheet Vite builds for its entry point. Read from the
 * server's internal style list, \OC_Util::$styles, which the page layout links from: OCP
 * has no getter for it. Reset around each test, since it's static.
 */
final class PageStylesheetsTest extends TestCase {
	protected function setUp(): void {
		\OC_Util::$styles = [];
	}

	protected function tearDown(): void {
		\OC_Util::$styles = [];
	}

	public function testTheEditorPageAddsItsStylesheet(): void {
		$this->render('editor', [
			'editorUrl' => 'http://editor.invalid/edit',
			'accessTokenTtl' => 0,
			'fileName' => 'a.docx',
		]);

		$this->assertContains('office/css/office-editor', \OC_Util::$styles);
	}

	public function testTheAdminSettingsPageAddsItsStylesheet(): void {
		$this->render('settings/admin', [
			'wopi_url' => '',
			'public_wopi_url' => '',
			'callback_url' => '',
			'disable_certificate_verification' => 'no',
			'wopi_caller_unchecked' => false,
		]);

		$this->assertContains('office/css/office-settings-admin', \OC_Util::$styles);
	}

	/** Its entry point is checked for the same id by src/edit-warning.spec.ts. */
	public function testTheEditWarningPageAddsItsStylesheetScriptAndMountPoint(): void {
		$page = $this->render('edit-warning', []);

		$this->assertContains('office/css/office-edit-warning', \OC_Util::$styles);
		$this->assertContains('office/js/office-edit-warning', \OCP\Util::getScripts());
		$this->assertStringContainsString('<div id="office-edit-warning"></div>', $page);
	}

	/** @param array<string, mixed> $params */
	private function render(string $template, array $params): string {
		return (new TemplateResponse(Application::APP_ID, $template, $params, TemplateResponse::RENDER_AS_BLANK))->render();
	}
}
