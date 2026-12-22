<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Tests\Unit\Service;

use OCA\Office\Exception\FreeNameNotAllowedException;
use OCA\Office\Service\FreeName;
use OCP\Files\Folder;
use OCP\Files\IFilenameValidator;
use OCP\Files\InvalidPathException;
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
			'a number too long to count up, free' => ['x (99999999999999999999).docx', [], 'x (99999999999999999999).docx'],
			'a number too long to count up, taken' => ['x (99999999999999999999).docx', ['x (99999999999999999999).docx'], 'x (99999999999999999999) (2).docx'],
			'such a number before one that counts' => ['x (99999999999999999999) (5).docx', ['x (99999999999999999999) (5).docx'], 'x (99999999999999999999) (6).docx'],
			'cut between characters' => [str_repeat('日', 81) . '.docx', [str_repeat('日', 81) . '.docx'], str_repeat('日', 80) . '.docx'],
		];
	}

	/** @param list<string> $taken */
	#[DataProvider('names')]
	public function testGivesAFreeNameThatFits(string $wanted, array $taken, string $given): void {
		$folder = $this->folderWith($taken);

		$free = FreeName::in($this->validator(), $folder, $wanted);

		$this->assertSame($given, $free);
		$this->assertLessThanOrEqual(250, strlen($free));
		$this->assertNotContains($free, $taken);
	}

	public function testAFreeNameTheAdminForbidsIsRefused(): void {
		$this->expectException(FreeNameNotAllowedException::class);

		FreeName::in($this->validator('('), $this->folderWith(['Copy.docx']), 'Copy.docx');
	}

	/**
	 * Core's search, which counts up the last number in brackets.
	 *
	 * @param list<string> $taken
	 */
	private function folderWith(array $taken): Folder {
		$folder = $this->createMock(Folder::class);
		$folder->method('nodeExists')->willReturnCallback(static fn (string $name): bool => in_array($name, $taken, true));
		$folder->method('getNonExistingName')->willReturnCallback(function (string $name) use ($taken): string {
			['filename' => $base, 'extension' => $extension] = pathinfo($name);
			$n = 2;
			if (in_array($name, $taken, true) && preg_match('/^(.*) \((\d+)\)$/', $base, $m) === 1) {
				$this->assertLessThan(16, strlen($m[2]), 'core would never finish');
				[$base, $n] = [$m[1], (int)$m[2] + 1];
			}
			for ($free = $name; in_array($free, $taken, true); $n++) {
				$free = "$base ($n).$extension";
			}
			return $free;
		});
		return $folder;
	}

	private function validator(string $forbidden = ':'): IFilenameValidator {
		$validator = $this->createMock(IFilenameValidator::class);
		$validator->method('validateFilename')->willReturnCallback(static function (string $name) use ($forbidden): void {
			if (str_contains($name, $forbidden)) {
				throw new InvalidPathException();
			}
		});
		return $validator;
	}
}
