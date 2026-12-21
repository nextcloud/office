<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\SetupCheck;

use OCP\SetupCheck\SetupResult;

/**
 * office's check results as the occ commands report them: an exit code and an array for their
 * JSON output, for scripts, and lines of text for people. One policy for office:check and
 * office:setup.
 *
 * @psalm-type Check = array{id: string, name: string, severity: string, description: string}
 */
final readonly class OfficeCheckReport {
	public const int EXIT_OK = 0;
	public const int EXIT_WARNING = 1;
	public const int EXIT_ERROR = 2;

	/**
	 * Scripts read a check's id: its name is translated.
	 *
	 * @param bool $configured whether an editor server is set
	 * @param list<array{id: string, name: string, result: SetupResult}> $results
	 */
	public function __construct(
		public bool $configured,
		public array $results,
	) {
	}

	/**
	 * 2 for any error; otherwise 1 for any warning, or when no editor server is set; otherwise 0.
	 * No editor server is only information on the admin overview, where every install without one
	 * would otherwise be warned, but a script that set one up needs to see it is missing.
	 */
	public function exitCode(): int {
		$severities = array_map(static fn (array $entry): string => $entry['result']->getSeverity(), $this->results);
		return match (true) {
			in_array(SetupResult::ERROR, $severities, true) => self::EXIT_ERROR,
			!$this->configured || in_array(SetupResult::WARNING, $severities, true) => self::EXIT_WARNING,
			default => self::EXIT_OK,
		};
	}

	/**
	 * @return array{configured: bool, checks: list<Check>}
	 */
	public function toArray(): array {
		return [
			'configured' => $this->configured,
			'checks' => array_map(static fn (array $entry): array => [
				'id' => $entry['id'],
				'name' => $entry['name'],
				'severity' => $entry['result']->getSeverity(),
				'description' => $entry['result']->getDescription() ?? '',
			], $this->results),
		];
	}

	/**
	 * One line per check, marked by its severity, after a warning when no editor server is set, and
	 * then without the successes that have nothing to say.
	 * Results quote configured values: the caller prints the lines as text, not console markup.
	 *
	 * @param string $noEditor what to do when no editor server is set, which differs by command
	 * @return list<string>
	 */
	public function lines(string $noEditor): array {
		$lines = $this->configured ? [] : ['⚠ ' . $noEditor];
		foreach ($this->results as ['name' => $name, 'result' => $result]) {
			$description = $result->getDescription() ?? '';
			if (!$this->configured && $description === '' && $result->getSeverity() === SetupResult::SUCCESS) {
				continue;
			}
			$mark = match ($result->getSeverity()) {
				SetupResult::SUCCESS => '✓',
				SetupResult::WARNING => '⚠',
				SetupResult::ERROR => '✗',
				default => 'ℹ',
			};
			$lines[] = TextForDisplay::of($mark . ' ' . $name . ($description !== '' ? ': ' . $description : ''));
		}
		return $lines;
	}
}
