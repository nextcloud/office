<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\SetupCheck;

use OCP\SetupCheck\ISetupCheck;
use OCP\SetupCheck\SetupResult;

/**
 * office's own setup checks, run on demand for `occ office:check`. The admin overview runs the
 * same classes through Nextcloud; this runs only office's, not every check in its category.
 */
final class OfficeSetupChecks {
	/** Registered with Nextcloud in this order, and run in it here. */
	public const array CLASSES = [
		EditorConnectionSetupCheck::class,
		EditorCallbackSetupCheck::class,
		ProofKeySetupCheck::class,
		SaveFailureSetupCheck::class,
	];

	/** @var list<ISetupCheck> */
	private array $checks;

	public function __construct(ISetupCheck ...$checks) {
		$this->checks = array_values($checks);
	}

	/**
	 * Each check's name and result. A check that throws fails, as on the admin overview.
	 *
	 * @return list<array{name: string, result: SetupResult}>
	 */
	public function run(): array {
		$results = [];
		foreach ($this->checks as $check) {
			try {
				$result = $check->run();
			} catch (\Throwable $e) {
				$result = SetupResult::error('The check failed: ' . $e->getMessage());
			}
			$results[] = ['name' => $check->getName(), 'result' => $result];
		}
		return $results;
	}

	/**
	 * Whether any result is a warning or an error: information alone needs nothing done.
	 *
	 * @param list<array{name: string, result: SetupResult}> $results
	 */
	public static function needAttention(array $results): bool {
		foreach ($results as $entry) {
			if (in_array($entry['result']->getSeverity(), [SetupResult::WARNING, SetupResult::ERROR], true)) {
				return true;
			}
		}
		return false;
	}
}
