<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Tests\Unit\Http;

use OCA\Office\Tests\Unit\Support\EditingState;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\RedirectResponse;
use OCP\AppFramework\Http\TemplateResponse;
use PHPUnit\Framework\TestCase;

final class EditingOffResponderTest extends TestCase {
	private function adminMessage(EditingState $state): string {
		$state->isAdmin = true;
		$response = $state->responder()->forFile(82);
		$this->assertInstanceOf(TemplateResponse::class, $response);
		$this->assertSame(Http::STATUS_FORBIDDEN, $response->getStatus());
		$message = $response->getParams()['message'];
		$this->assertIsString($message);
		return $message;
	}

	public function testAUserIsSentToTheFileInFiles(): void {
		$response = EditingState::off()->responder()->forFile(82);

		$this->assertInstanceOf(RedirectResponse::class, $response);
		$this->assertSame('/index.php/f/82', $response->getRedirectURL());
	}

	public function testWithoutASessionTheVisitorIsSentToTheFileInFiles(): void {
		$state = EditingState::off();
		$state->userId = null;

		$response = $state->responder()->forFile(82);

		$this->assertInstanceOf(RedirectResponse::class, $response);
		$this->assertSame('/index.php/f/82', $response->getRedirectURL());
	}

	public function testALinkVisitorIsSentToTheSharePage(): void {
		$state = EditingState::off();
		$state->isAdmin = true;

		$this->assertSame('/index.php/s/shareTok', $state->responder()->forShare('shareTok')->getRedirectURL());
	}

	public function testAnAdminWithoutAnEditorServerIsToldToSetOneUp(): void {
		$state = EditingState::off();
		$state->officeConfig = ['editing_activated' => 'yes'];

		$this->assertSame(
			'Editing in Nextcloud Office is off: no editor server is set up. Set one up in Administration settings > Connected accounts > Nextcloud Office. The file in Files: https://cloud.example/index.php/f/82',
			$this->adminMessage($state),
		);
	}

	public function testBeforeTheSwitchAnAdminIsToldTheCommandThatDisablesTheApps(): void {
		$state = EditingState::off();
		$state->enabledApps = ['richdocuments', 'eurooffice'];
		$state->officeConfig = ['wopi_url' => 'https://editor.example'];

		$this->assertSame(
			'Editing in Nextcloud Office is off while the apps Collabora Online (richdocuments), eurooffice (Euro-Office connector) are enabled. "occ office:switch --confirm" disables them and turns editing on. The file in Files: https://cloud.example/index.php/f/82',
			$this->adminMessage($state),
		);
	}

	public function testAfterTheSwitchAnAdminIsToldToDisableTheAppEnabledAgain(): void {
		$state = EditingState::off();
		$state->enabledApps = ['eurooffice'];

		$this->assertSame(
			'Editing in Nextcloud Office is off while the app eurooffice (Euro-Office connector) is enabled. Disable it to use Nextcloud Office again. The file in Files: https://cloud.example/index.php/f/82',
			$this->adminMessage($state),
		);
	}

	public function testWithNothingToDisableAnAdminIsToldToRunTheSwitch(): void {
		$state = EditingState::on();
		$state->officeConfig = ['wopi_url' => 'https://editor.example'];

		$this->assertSame(
			'Editing in Nextcloud Office is off until "occ office:switch --confirm" turns it on. The file in Files: https://cloud.example/index.php/f/82',
			$this->adminMessage($state),
		);
	}

	public function testWithTheDevSettingTheMissingSwitchIsTheReason(): void {
		$state = EditingState::off();
		$state->officeConfig = ['wopi_url' => 'https://editor.example'];
		$state->devAlongside = true;

		$this->assertSame(
			'Editing in Nextcloud Office is off until "occ office:switch --confirm" turns it on. The file in Files: https://cloud.example/index.php/f/82',
			$this->adminMessage($state),
		);
	}
}
