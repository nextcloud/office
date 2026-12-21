<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Tests\Unit\SetupCheck;

use OCA\Office\SetupCheck\OfficeSetupChecks;
use OCP\SetupCheck\ISetupCheck;
use OCP\SetupCheck\SetupResult;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class OfficeSetupChecksTest extends TestCase {
	private static function check(string $name, SetupResult|\Throwable $outcome): ISetupCheck {
		return new class($name, $outcome) implements ISetupCheck {
			public function __construct(
				private string $name,
				private SetupResult|\Throwable $outcome,
			) {
			}

			public function getCategory(): string {
				return 'office';
			}

			public function getName(): string {
				return $this->name;
			}

			public function run(): SetupResult {
				return $this->outcome instanceof \Throwable ? throw $this->outcome : $this->outcome;
			}
		};
	}

	public function testRunsEveryCheckInOrderWithItsName(): void {
		$checks = new OfficeSetupChecks(self::check('first', SetupResult::success('fine')), self::check('second', SetupResult::warning('look')));

		$results = $checks->run();

		$this->assertSame(['first', 'second'], array_column($results, 'name'));
		$this->assertSame(['success', 'warning'], array_map(static fn (array $entry): string => $entry['result']->getSeverity(), $results));
		$this->assertSame('look', $results[1]['result']->getDescription());
	}

	public function testACheckThatThrowsFailsAndTheOthersStillRun(): void {
		$checks = new OfficeSetupChecks(self::check('broken', new \RuntimeException('database gone')), self::check('next', SetupResult::success()));

		$results = $checks->run();

		$this->assertSame(SetupResult::ERROR, $results[0]['result']->getSeverity());
		$this->assertSame('The check failed: database gone', $results[0]['result']->getDescription());
		$this->assertSame(SetupResult::SUCCESS, $results[1]['result']->getSeverity());
	}

	/** @return array<string, array{list<SetupResult>, bool}> */
	public static function outcomes(): array {
		return [
			'all passed' => [[SetupResult::success(), SetupResult::success()], false],
			'information only' => [[SetupResult::success(), SetupResult::info('not set up')], false],
			'a warning' => [[SetupResult::success(), SetupResult::warning('stale')], true],
			'an error' => [[SetupResult::info('x'), SetupResult::error('unreachable')], true],
			'nothing to run' => [[], false],
		];
	}

	/** @param list<SetupResult> $outcomes */
	#[DataProvider('outcomes')]
	public function testWarningsAndErrorsNeedAttentionInformationDoesNot(array $outcomes, bool $needAttention): void {
		$results = (new OfficeSetupChecks(...array_map(static fn (SetupResult $r): ISetupCheck => self::check('c', $r), $outcomes)))->run();

		$this->assertSame($needAttention, OfficeSetupChecks::needAttention($results));
	}

	public function testListsOfficesFourChecksAllInTheOfficeCategory(): void {
		$this->assertCount(4, OfficeSetupChecks::CLASSES);
		foreach (OfficeSetupChecks::CLASSES as $class) {
			$this->assertTrue(is_subclass_of($class, ISetupCheck::class), $class);
		}
	}
}
