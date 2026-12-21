<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * The admin overview's check for encryption with per-user keys, on a server without them.
 * With them, see WopiEncryptionTest.
 */

namespace OCA\Office\Tests\Integration;

use OCA\Office\SetupChecks\PerUserEncryptionKeys;
use OCP\Server;
use OCP\SetupCheck\ISetupCheckManager;
use OCP\SetupCheck\SetupResult;

final class PerUserEncryptionKeysCheckTest extends IntegrationTestCase {
	public function testTheCheckPassesWithoutPerUserKeys(): void {
		$results = Server::get(ISetupCheckManager::class)->runByClass(PerUserEncryptionKeys::class);

		$this->assertSame(['office'], array_keys($results), 'the check is registered, in the office category');
		$this->assertCount(1, $results['office']);
		$this->assertSame(SetupResult::SUCCESS, array_values($results['office'])[0]->getSeverity());
	}
}
