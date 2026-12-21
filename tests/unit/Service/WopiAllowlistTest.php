<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Tests\Unit\Service;

use OCA\Office\Service\WopiAllowlist;
use OCP\Security\Ip\IFactory;
use OCP\Security\Ip\IRange;
use PHPUnit\Framework\TestCase;

final class WopiAllowlistTest extends TestCase {
	/** Accepts addresses and "/24" ranges, enough to tell valid entries from invalid ones. */
	private function allowlist(): WopiAllowlist {
		$factory = $this->createMock(IFactory::class);
		$factory->method('rangeFromString')->willReturnCallback(function (string $range): IRange {
			if (!str_ends_with($range, '/24') && filter_var($range, FILTER_VALIDATE_IP) === false) {
				throw new \InvalidArgumentException();
			}
			return $this->createMock(IRange::class);
		});
		return new WopiAllowlist($factory);
	}

	public function testEntriesAreSeparatedByCommasSemicolonsBarsOrWhiteSpace(): void {
		$this->assertSame(
			['10.0.0.1', '10.0.1.0/24', '::1', '10.0.0.2', '10.0.0.3'],
			$this->allowlist()->entries(" 10.0.0.1, 10.0.1.0/24;\n::1 | 10.0.0.2\t10.0.0.3 "),
		);
	}

	public function testAnEmptyAllowlistHasNoEntries(): void {
		$this->assertSame([], $this->allowlist()->entries(" ,\n "));
	}

	public function testAnEntryThatNamesNoAddressesHasNoRange(): void {
		$this->assertNotNull($this->allowlist()->range('10.0.1.0/24'));
		$this->assertNull($this->allowlist()->range('10.0.0.300'));
	}

	public function testInvalidEntriesAreListedInTheOrderGiven(): void {
		$this->assertSame(['eo.example.com', '10.0.0.300'], $this->allowlist()->invalidEntries('10.0.0.1 eo.example.com, 10.0.0.300 ::1'));
		$this->assertSame([], $this->allowlist()->invalidEntries('10.0.0.1 10.0.1.0/24'));
	}
}
