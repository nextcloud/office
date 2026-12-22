<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Tests\Unit\Wopi;

use OCA\Office\Wopi\WopiFileName;
use OCP\Files\IFilenameValidator;
use OCP\Files\InvalidPathException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class WopiFileNameTest extends TestCase {
	/** @return array<string, array{string, ?string}> */
	public static function names(): array {
		return [
			'allowed' => ['Copy (1).docx', 'Copy (1).docx'],
			'a forbidden character' => ['a:b.docx', 'a_b.docx'],
			'a control character' => ["a\x01b.docx", 'ab.docx'],
			'an ending left after one pass' => ['a.filepart.part', 'a'],
			'many such endings' => ['a' . str_repeat('.part', 49), 'a'],
			'too long once a character is replaced' => [str_repeat('n', 300) . ':.docx', str_repeat('n', 245) . '.docx'],
			'empty' => ['', null],
			'blank' => ["\x01 \x02", null],
			'the folder itself' => [' . ', null],
			'the parent folder behind a control character' => ["\x01..", null],
			'a path' => ['a/b.docx', null],
			'a path with backslashes' => ['a\\b.docx', null],
			'a name that stays forbidden' => ['never.docx', null],
		];
	}

	#[DataProvider('names')]
	public function testRepairsANameUnlessItIsEmptyOrAPath(string $name, ?string $repaired): void {
		$this->assertSame($repaired, WopiFileName::repaired($this->validator(), $name));
	}

	public function testANameThatCannotBeRepairedForWantOfACharacterIsNull(): void {
		$validator = $this->createMock(IFilenameValidator::class);
		$validator->method('validateFilename')->willThrowException(new InvalidPathException());
		$validator->method('sanitizeFilename')->willThrowException(new \InvalidArgumentException());

		$this->assertNull(WopiFileName::repaired($validator, 'a:b.docx'));
	}

	/** @return array<string, array{string, int, string}> */
	public static function cuts(): array {
		return [
			'fits' => ['report.docx', 11, 'report.docx'],
			'before the extension' => ['report.docx', 10, 'repor.docx'],
			'between characters' => ['日日.docx', 10, '日.docx'],
			'an extension as long as the limit' => ['a.docx', 5, 'a.doc'],
			'no extension' => ['report', 3, 'rep'],
			'a hidden file has no extension' => ['.gitignore', 4, '.git'],
		];
	}

	#[DataProvider('cuts')]
	public function testShortensANameBeforeItsExtension(string $name, int $maxBytes, string $shortened): void {
		$this->assertSame($shortened, WopiFileName::shortened($name, $maxBytes));
	}

	/** Core's rules for what these names touch, with ':' forbidden by the admin. */
	private function validator(): IFilenameValidator {
		$validator = $this->createMock(IFilenameValidator::class);
		$validator->method('validateFilename')->willReturnCallback(static function (string $name): void {
			if (strlen($name) > 250 || preg_match('/[\x00-\x1f:]|\.(file)?part$/', $name) === 1 || $name === 'never.docx') {
				throw new InvalidPathException();
			}
		});
		$validator->method('sanitizeFilename')->willReturnCallback(static function (string $name): string {
			foreach (['.filepart', '.part'] as $ending) {
				if (str_ends_with($name, $ending)) {
					$name = substr($name, 0, -strlen($ending));
				}
			}
			return str_replace(':', '_', $name);
		});
		return $validator;
	}
}
