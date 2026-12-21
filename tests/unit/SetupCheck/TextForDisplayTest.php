<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Tests\Unit\SetupCheck;

use OCA\Office\SetupCheck\TextForDisplay;
use PHPUnit\Framework\TestCase;

final class TextForDisplayTest extends TestCase {
	public function testLeavesOutEveryControlCharacter(): void {
		$controls = implode('', array_map(chr(...), [...range(0, 31), 127]));

		$this->assertSame('ab', TextForDisplay::of('a' . $controls . 'b'));
	}

	public function testKeepsEverythingElse(): void {
		$this->assertSame(' ~ Überprüfung ✓ <info>x\\', TextForDisplay::of(' ~ Überprüfung ✓ <info>x\\'));
	}

	/** A value set with occ can hold any bytes, and is still shown. */
	public function testKeepsTextThatIsNotUtf8(): void {
		$this->assertSame("caf\xe9", TextForDisplay::of("caf\xe9\x1b"));
	}
}
