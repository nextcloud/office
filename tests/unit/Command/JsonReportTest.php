<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Tests\Unit\Command;

use OCA\Office\Command\JsonReport;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class JsonReportTest extends TestCase {
	/** @return array<string, array{bool}> */
	public static function formats(): array {
		return ['json' => [false], 'json_pretty' => [true]];
	}

	/** A saved URL with a byte that isn't UTF-8 must not stop the report. */
	#[DataProvider('formats')]
	public function testReplacesBytesThatAreNotUtf8(bool $pretty): void {
		$json = JsonReport::encode(['saved' => true, 'settings' => ['wopi_url' => "http://eo.example.com/\xff"]], $pretty);

		$report = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
		$this->assertSame("http://eo.example.com/\u{FFFD}", $report['settings']['wopi_url']);
	}

	public function testKeepsSlashesAsTheyAre(): void {
		$this->assertSame('{"url":"http://eo.example.com/hosting/discovery"}', JsonReport::encode(['url' => 'http://eo.example.com/hosting/discovery'], false));
	}
}
