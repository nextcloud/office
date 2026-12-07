<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Tests\Unit\BackgroundJob;

use OCA\Office\BackgroundJob\RefreshDiscoveryJob;
use OCA\Office\Service\DiscoveryService;
use OCP\AppFramework\Utility\ITimeFactory;
use PHPUnit\Framework\TestCase;

final class RefreshDiscoveryJobTest extends TestCase {
	public function testRefreshesDiscoveryEvenAfterARecentFailure(): void {
		$discovery = $this->createMock(DiscoveryService::class);
		$discovery->expects($this->once())->method('refresh')->with(true);

		$job = new RefreshDiscoveryJob($this->createMock(ITimeFactory::class), $discovery);
		(new \ReflectionMethod($job, 'run'))->invoke($job, null);
	}
}
