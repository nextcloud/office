<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Tests\Unit\Service;

use OCA\Office\Service\EditWarning;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class EditWarningTest extends TestCase {
	private const EDITS = ['edit' => 'urlsrc', 'view' => 'urlsrc'];

	/** @return array<string, array{string}> */
	public static function damaged(): array {
		return [
			'dbf' => ['dbf'],
			'dotm' => ['dotm'],
			'epub' => ['epub'],
			'fb2' => ['fb2'],
			'html' => ['html'],
			'potm' => ['potm'],
			'ppsm' => ['ppsm'],
			'slk' => ['slk'],
			'xlsb' => ['xlsb'],
			'xltm' => ['xltm'],
			'upper case' => ['DOTM'],
		];
	}

	#[DataProvider('damaged')]
	public function testIsDueForATypeSavingCanDamage(string $extension): void {
		$this->assertTrue(EditWarning::isDue($extension, self::EDITS, true, null));
	}

	/** @return array<string, array{string, array<string, string>, bool, ?string, bool}> */
	public static function openings(): array {
		return [
			'another type' => ['docx', self::EDITS, true, null, false],
			'no extension' => ['', self::EDITS, true, null, false],
			'may not write' => ['dotm', self::EDITS, false, null, false],
			'only a phone editor' => ['dotm', ['mobileEdit' => 'urlsrc', 'view' => 'urlsrc'], true, null, true],
			'only viewed by this editor' => ['xlsb', ['view' => 'urlsrc'], true, null, false],
			'answered read-only' => ['dotm', self::EDITS, true, 'view', false],
			'answered edit' => ['dotm', self::EDITS, true, 'edit', false],
			'empty answer' => ['dotm', self::EDITS, true, '', true],
			'unknown answer' => ['dotm', self::EDITS, true, 'EDIT', true],
		];
	}

	/** @param array<string, string> $urlsrcs */
	#[DataProvider('openings')]
	public function testIsDueOnlyForAWriterWhoHasNotAnswered(string $extension, array $urlsrcs, bool $mayWrite, ?string $mode, bool $due): void {
		$this->assertSame($due, EditWarning::isDue($extension, $urlsrcs, $mayWrite, $mode));
	}

	/** @return array<string, array{?string, bool}> */
	public static function answers(): array {
		return [
			'view' => ['view', true],
			'edit' => ['edit', false],
			'none' => [null, false],
			'unknown' => ['read', false],
		];
	}

	#[DataProvider('answers')]
	public function testOnlyTheReadOnlyAnswerTakesTheWriteRightAway(?string $mode, bool $readOnly): void {
		$this->assertSame($readOnly, EditWarning::asksForReadOnly($mode));
	}
}
