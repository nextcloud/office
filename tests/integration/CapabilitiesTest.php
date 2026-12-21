<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Tests\Integration;

use OCA\Office\AppInfo\Application;
use OCP\App\IAppManager;
use OCP\IGroupManager;
use OCP\IUserManager;
use OCP\Server;

/**
 * The office block of the OCS capabilities, as clients fetch it, against the stub editor's
 * discovery (edit actions for docx, odt and ods).
 */
final class CapabilitiesTest extends IntegrationTestCase {
	private const GROUP = 'office_it_capability_users';

	/** @return array<string, mixed>|null the office block, or null when there is none */
	private function officeBlock(?array $auth): ?array {
		$response = static::$http->get('/ocs/v2.php/cloud/capabilities?format=json', array_filter([
			'auth' => $auth,
			'headers' => ['OCS-APIREQUEST' => 'true'],
		], static fn ($value): bool => $value !== null));
		$this->assertSame(200, $response->getStatusCode());
		$body = json_decode((string)$response->getBody(), true);
		$this->assertIsArray($body);
		$capabilities = $body['ocs']['data']['capabilities'] ?? null;
		$this->assertIsArray($capabilities);
		$block = $capabilities[Application::APP_ID] ?? null;
		$this->assertTrue($block === null || is_array($block));
		return $block;
	}

	public function testAUserTheAppIsEnabledForGetsExactlyTheMinimalFields(): void {
		$block = $this->officeBlock([static::TEST_USER, static::TEST_PASSWORD]);

		$this->assertNotNull($block);
		$this->assertSame(['version', 'mimetypes', 'mimetypesNoDefaultOpen', 'direct_editing', 'templates'], array_keys($block));
		$this->assertSame(Server::get(IAppManager::class)->getAppVersion(Application::APP_ID), $block['version']);
		$this->assertContains('application/vnd.openxmlformats-officedocument.wordprocessingml.document', $block['mimetypes']);
		$this->assertSame([], $block['mimetypesNoDefaultOpen']);
		$this->assertFalse($block['direct_editing']);
		$this->assertTrue($block['templates']);
	}

	public function testAUserOutsideTheAppsGroupsGetsNoBlock(): void {
		$groupManager = Server::get(IGroupManager::class);
		$group = $groupManager->get(self::GROUP) ?? $groupManager->createGroup(self::GROUP);
		$this->assertNotNull($group);
		$admin = Server::get(IUserManager::class)->get('admin');
		$this->assertNotNull($admin);
		$group->addUser($admin);
		$appManager = Server::get(IAppManager::class);
		$appManager->enableAppForGroups(Application::APP_ID, [$group]);
		static::waitForWebServerConfig();
		try {
			$this->assertNull($this->officeBlock([static::TEST_USER, static::TEST_PASSWORD]));
			$this->assertNotNull($this->officeBlock(['admin', 'admin']), 'a member of the group still gets it');
		} finally {
			$appManager->enableApp(Application::APP_ID);
			$group->delete();
			// Later classes' requests must see the app enabled for everyone again.
			static::waitForWebServerConfig();
		}
	}

	/**
	 * Core asks only public capabilities for an anonymous OCS request, so this pins the endpoint's
	 * contract, not office's own check: a page rendered for a guest still builds the capabilities,
	 * and the unit test pins that office returns nothing there.
	 */
	public function testAnAnonymousOcsRequestGetsNoBlock(): void {
		$this->assertNull($this->officeBlock(null));
	}
}
