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
	public function testReplacesARunOfControlCharactersWithOneSpace(): void {
		$controls = implode('', array_map(mb_chr(...), [...range(0, 31), ...range(127, 159)]));

		$this->assertSame('a b c', TextForDisplay::of('a' . $controls . "b\nc"));
	}

	public function testKeepsEverythingElse(): void {
		$this->assertSame(" ~ Überprüfung ✓ <info>x\\\u{00A0}", TextForDisplay::of(" ~ Überprüfung ✓ <info>x\\\u{00A0}"));
	}

	/** A value set with occ can hold any bytes: the ones that aren't UTF-8 are shown as "?". */
	public function testShowsTextThatIsNotUtf8(): void {
		$this->assertSame('caf? ', TextForDisplay::of("caf\xe9\x1b"));
	}

	/** Taking a control character out must not leave the bytes around it to make another. */
	public function testLeavesNoControlCharacterBehind(): void {
		$this->assertSame('? ?', TextForDisplay::of("\xc2\x1b\x9b"));
	}
}
