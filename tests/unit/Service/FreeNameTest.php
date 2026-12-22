<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Tests\Unit\Service;

use OCA\Office\Service\FreeName;
use OCP\Files\Folder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class FreeNameTest extends TestCase {
	/** @return array<string, array{string, list<string>, string}> wanted, taken, given */
	public static function names(): array {
		$a = static fn (int $length, string $rest = '.docx'): string => str_repeat('a', $length) . $rest;
		return [
			'free' => ['Copy.docx', [], 'Copy.docx'],
			'taken' => ['Copy.docx', ['Copy.docx', 'Copy (2).docx'], 'Copy (3).docx'],
			'the number just fits' => [$a(241), [$a(241)], $a(241, ' (2).docx')],
			'the number does not fit' => [$a(245), [$a(245)], $a(241)],
			'the shorter name is taken too' => [$a(245), [$a(245), $a(241)], $a(241, ' (2).docx')],
			'a second digit does not fit' => [
				$a(245),
				[$a(245), $a(241), ...array_map(static fn (int $n): string => $a(241, " ($n).docx"), range(2, 9))],
				$a(240),
			],
			'cut between characters' => [str_repeat('日', 81) . '.docx', [str_repeat('日', 81) . '.docx'], str_repeat('日', 80) . '.docx'],
		];
	}

	/** @param list<string> $taken */
	#[DataProvider('names')]
	public function testGivesAFreeNameThatFits(string $wanted, array $taken, string $given): void {
		$folder = $this->createMock(Folder::class);
		$folder->method('getNonExistingName')->willReturnCallback(static function (string $name) use ($taken): string {
			['filename' => $base, 'extension' => $extension] = pathinfo($name);
			for ($n = 2, $free = $name; in_array($free, $taken, true); $n++) {
				$free = "$base ($n).$extension";
			}
			return $free;
		});

		$free = FreeName::in($folder, $wanted);

		$this->assertSame($given, $free);
		$this->assertLessThanOrEqual(250, strlen($free));
		$this->assertNotContains($free, $taken);
	}
}
