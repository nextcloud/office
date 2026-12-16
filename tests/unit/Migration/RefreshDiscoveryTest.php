<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Tests\Unit\Migration;

use OCA\Office\Migration\RefreshDiscovery;
use OCA\Office\Service\DiscoveryService;
use OCP\IAppConfig;
use OCP\Migration\IOutput;
use PHPUnit\Framework\TestCase;

class RefreshDiscoveryTest extends TestCase {
	public function testFetchesDiscoveryRightAwayOnInstallAndUpgrade(): void {
		$discovery = $this->createMock(DiscoveryService::class);
		$discovery->expects($this->once())->method('refresh')->with(true)->willReturn(false);

		(new RefreshDiscovery($discovery, $this->createMock(IAppConfig::class)))->run($this->createMock(IOutput::class));
	}

	public function testRemovesTheEditorUrlKeyOfEarlierBuilds(): void {
		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->expects($this->once())->method('deleteKey')->with('office', 'discovery_url');

		(new RefreshDiscovery($this->createMock(DiscoveryService::class), $appConfig))->run($this->createMock(IOutput::class));
	}

	public function testIsRegisteredAsInstallAndPostMigrationStep(): void {
		$info = simplexml_load_file(__DIR__ . '/../../../appinfo/info.xml');

		$this->assertSame(RefreshDiscovery::class, (string)$info->{'repair-steps'}->{'post-migration'}->step);
		$this->assertSame(RefreshDiscovery::class, (string)$info->{'repair-steps'}->install->step);
	}
}
