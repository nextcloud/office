<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Tests\Unit\Service;

use OCA\Office\Service\LogThrottle;
use OCP\ICache;
use OCP\ICacheFactory;
use PHPUnit\Framework\TestCase;

final class LogThrottleTest extends TestCase {
	private function throttle(ICache $cache): LogThrottle {
		$factory = $this->createMock(ICacheFactory::class);
		$factory->method('createLocal')->willReturn($cache);
		return new LogThrottle($factory);
	}

	public function testAKeyIsHeldForItsPeriod(): void {
		$cache = $this->createMock(ICache::class);
		$cache->method('get')->willReturn(null);
		$cache->expects($this->once())->method('set')->with('some-warning', true, 300);

		$this->assertTrue($this->throttle($cache)->allows('some-warning', 300));
	}

	/** A broken call is a bug to surface, not a cache outage to ride out. */
	public function testAnErrorFromTheCacheIsNotSwallowed(): void {
		$cache = $this->createMock(ICache::class);
		$cache->method('get')->willThrowException(new \TypeError('wrong argument'));

		$this->expectException(\TypeError::class);
		$this->throttle($cache)->allows('some-warning', 300);
	}

	/** A cache that fails must not turn a refusal into a 500 or swallow its log line. */
	public function testAFailingCacheLetsTheLineThrough(): void {
		$cache = $this->createMock(ICache::class);
		$cache->method('get')->willThrowException(new \RuntimeException('cache server unreachable'));

		$this->assertTrue($this->throttle($cache)->allows('some-warning', 300));
	}
}
