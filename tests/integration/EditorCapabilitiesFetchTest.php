<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Tests\Integration;

use OCA\Office\Service\DiscoveryService;
use OCA\Office\Service\EditorCapabilitiesRefresher;
use OCA\Office\Service\EditorCapabilitiesStore;
use OCP\Server;

/**
 * The editor capabilities, fetched from the stub editor over HTTP and stored. The stub's
 * discovery links its capabilities to a decoy that answers another version.
 */
final class EditorCapabilitiesFetchTest extends IntegrationTestCase {
	public function testFetchesTheCapabilitiesFromWopiUrlNotFromTheLinkInDiscovery(): void {
		$this->assertStringContainsString(
			static::$editor->url . '/elsewhere/capabilities',
			(string)Server::get(DiscoveryService::class)->get(),
			'the stub editor\'s discovery links the decoy',
		);

		Server::get(EditorCapabilitiesRefresher::class)->refresh();

		$capabilities = Server::get(EditorCapabilitiesStore::class)->get();
		$this->assertNotNull($capabilities);
		$this->assertSame(StubEditor::PRODUCT_VERSION, $capabilities->productVersion);
		$this->assertTrue($capabilities->hasTemplateSource);
	}
}
