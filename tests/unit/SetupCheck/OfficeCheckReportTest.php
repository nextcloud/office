<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Tests\Unit\SetupCheck;

use OCA\Office\SetupCheck\OfficeCheckReport;
use OCP\SetupCheck\SetupResult;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Exit codes are literal numbers: scripts depend on them. */
final class OfficeCheckReportTest extends TestCase {
	/** @param list<SetupResult> $outcomes */
	private static function report(bool $configured, array $outcomes): OfficeCheckReport {
		return new OfficeCheckReport($configured, array_map(static fn (SetupResult $result): array => ['id' => 'c', 'name' => 'c', 'result' => $result], $outcomes));
	}

	/** @return array<string, array{bool, list<SetupResult>, int}> */
	public static function outcomes(): array {
		return [
			'all passed' => [true, [SetupResult::success(), SetupResult::success()], 0],
			'information only' => [true, [SetupResult::success(), SetupResult::info('keys not known yet')], 0],
			'a warning' => [true, [SetupResult::success(), SetupResult::warning('stale')], 1],
			'an error' => [true, [SetupResult::info('x'), SetupResult::error('unreachable')], 2],
			'an error and a warning' => [true, [SetupResult::warning('stale'), SetupResult::error('unreachable')], 2],
			'no editor server, only information' => [false, [SetupResult::info('No editor server is set up.'), SetupResult::success()], 1],
			'no editor server and an error' => [false, [SetupResult::error('broken')], 2],
			'nothing to run' => [true, [], 0],
		];
	}

	/** @param list<SetupResult> $outcomes */
	#[DataProvider('outcomes')]
	public function testExitCode(bool $configured, array $outcomes, int $exitCode): void {
		$this->assertSame($exitCode, self::report($configured, $outcomes)->exitCode());
	}

	public function testTheExitCodesScriptsSee(): void {
		$this->assertSame([0, 1, 2], [OfficeCheckReport::EXIT_OK, OfficeCheckReport::EXIT_WARNING, OfficeCheckReport::EXIT_ERROR]);
	}

	public function testToArrayGivesEachChecksIdNameSeverityAndDescription(): void {
		$report = new OfficeCheckReport(false, [
			['id' => 'editor_server', 'name' => 'Nextcloud Office editor server', 'result' => SetupResult::info('No editor server is set up.')],
			['id' => 'proof_keys', 'name' => 'Nextcloud Office editor server proof keys', 'result' => SetupResult::success()],
		]);

		$this->assertSame([
			'configured' => false,
			'checks' => [
				['id' => 'editor_server', 'name' => 'Nextcloud Office editor server', 'severity' => 'info', 'description' => 'No editor server is set up.'],
				['id' => 'proof_keys', 'name' => 'Nextcloud Office editor server proof keys', 'severity' => 'success', 'description' => ''],
			],
		], $report->toArray());
	}

	public function testLinesMarkEachCheckBySeverity(): void {
		$report = new OfficeCheckReport(true, [
			['id' => 'a', 'name' => 'A', 'result' => SetupResult::success('fine')],
			['id' => 'b', 'name' => 'B', 'result' => SetupResult::info('note')],
			['id' => 'c', 'name' => 'C', 'result' => SetupResult::warning('look')],
			['id' => 'd', 'name' => 'D', 'result' => SetupResult::error('broken')],
			['id' => 'e', 'name' => 'E', 'result' => SetupResult::success()],
		]);

		$this->assertSame(['✓ A: fine', 'ℹ B: note', '⚠ C: look', '✗ D: broken', '✓ E'], $report->lines('No editor server.'));
	}

	/** Names and descriptions can quote configured values. */
	public function testLinesLeaveOutControlCharacters(): void {
		$report = new OfficeCheckReport(true, [['id' => 'a', 'name' => "A\x07", 'result' => SetupResult::success("b\x1b[31mc\x7f\nd")]]);

		$this->assertSame(['✓ A : b [31mc d'], $report->lines('No editor server.'));
	}

	/** Without an editor server most checks have nothing to say: a bare tick would read as passed. */
	public function testLinesStartWithTheHintAndLeaveOutEmptySuccessesWhenNoEditorServerIsSet(): void {
		$report = new OfficeCheckReport(false, [
			['id' => 'a', 'name' => 'A', 'result' => SetupResult::success()],
			['id' => 'b', 'name' => 'B', 'result' => SetupResult::success('recorded nothing')],
			['id' => 'c', 'name' => 'C', 'result' => SetupResult::warning()],
		]);

		$this->assertSame(['⚠ No editor server: give --wopi-url.', '✓ B: recorded nothing', '⚠ C'], $report->lines('No editor server: give --wopi-url.'));
		$this->assertSame(['a', 'b', 'c'], array_column($report->toArray()['checks'], 'id'), 'the JSON keeps every check');
	}
}
