<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Tests\Unit\Service;

use OCA\Office\Service\EditorCapabilities;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class EditorCapabilitiesTest extends TestCase {
	public function testReadsEuroOfficesAnswer(): void {
		// What Euro-Office 9.3.8 answers on /hosting/capabilities.
		$capabilities = EditorCapabilities::fromJson((string)file_get_contents(__DIR__ . '/../../fixtures/capabilities-euro-office-9.3.8.json'));

		$this->assertSame('9.3.8', $capabilities->productVersion);
		$this->assertTrue($capabilities->hasTemplateSource);
		$this->assertTrue($capabilities->hasMobileSupport);
		$this->assertTrue($capabilities->canConvert);
	}

	public function testAKeyThatIsMissingOrOfAnotherTypeReadsAsAbsent(): void {
		$capabilities = EditorCapabilities::fromJson('{"productVersion":"9.3.8","hasTemplateSource":"true","hasMobileSupport":1,"convert-to":{"available":"yes"}}');

		$this->assertFalse($capabilities->hasTemplateSource);
		$this->assertFalse($capabilities->hasMobileSupport);
		$this->assertFalse($capabilities->canConvert);
	}

	/** @return array<string, array{mixed}> */
	public static function versionsNotKept(): array {
		return [
			'markup' => ['<img src=x onerror=alert(1)>'],
			'text after the number' => ['9.3.8 (build 37)'],
			'too many parts' => ['1.2.3.4.5'],
			'a part over six digits' => ['1234567.0'],
			'a number' => [9.3],
			'empty' => [''],
			'a trailing newline' => ["1.2.3\n"],
		];
	}

	#[DataProvider('versionsNotKept')]
	public function testKeepsAVersionOnlyWhenItIsDottedNumbers(mixed $version): void {
		$capabilities = EditorCapabilities::fromJson((string)json_encode(['productVersion' => $version, 'hasTemplateSource' => true]));

		$this->assertNull($capabilities->productVersion);
	}

	public function testKeepsAFourPartVersion(): void {
		$this->assertSame('25.04.7.2', EditorCapabilities::fromJson('{"productVersion":"25.04.7.2"}')->productVersion);
	}

	/** @return array<string, array{string}> */
	public static function notCapabilities(): array {
		return [
			'not JSON' => ['<html>Login</html>'],
			'a list' => ['[1, 2]'],
			'a string' => ['"9.3.8"'],
			// A known key, so only the depth limit refuses it.
			'nested too deep' => ['{"productVersion":"9.3.8","x":' . str_repeat('{"a":', 10) . '1' . str_repeat('}', 10) . '}'],
			'none of the known keys' => ['{"error":"Not found"}'],
			'only a null version' => ['{"productVersion":null}'],
			'nothing it can keep' => ['{"productVersion":"<b>","hasTemplateSource":false}'],
			'empty' => ['{}'],
		];
	}

	#[DataProvider('notCapabilities')]
	public function testRefusesAnAnswerThatIsNotCapabilities(string $answer): void {
		$this->expectException(\UnexpectedValueException::class);

		EditorCapabilities::fromJson($answer);
	}

	public function testRoundTripsThroughItsStoredForm(): void {
		$capabilities = new EditorCapabilities('9.3.8', true, false, true);

		$this->assertEquals($capabilities, EditorCapabilities::fromArray($capabilities->toArray()));
	}
}
