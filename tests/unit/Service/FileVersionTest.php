<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Tests\Unit\Service;

use OCA\Office\Service\FileVersion;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** What the parts of a Version stand for is covered on a server (integration/FileVersionTest). */
final class FileVersionTest extends TestCase {
	/** @return array<string, array{string, string, bool}> */
	public static function pairs(): array {
		return [
			'one write' => ['1700000000-100-7', '1700000060-120-8', true],
			'one write that set the time back before 1970' => ['1700000000-100-7', '-5-100-8', true],
			'no write' => ['1700000000-100-7', '1700000060-120-7', false],
			'two writes' => ['1700000000-100-7', '1700000060-120-9', false],
			'counted from the start again' => ['1700000000-100-7', '1700000060-120-3', false],
		];
	}

	#[DataProvider('pairs')]
	public function testIsOneWriteLater(string $before, string $after, bool $expected): void {
		$this->assertSame($expected, FileVersion::isOneWriteLater($before, $after));
	}
}
