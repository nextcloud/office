<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\SetupCheck;

use OCA\Office\AppInfo\Application;
use OCA\Office\Service\DiscoveryService;
use OCA\Office\Service\EditorCapabilitiesRefresher;
use OCP\IAppConfig;
use OCP\SetupCheck\ISetupCheck;
use OCP\SetupCheck\SetupResult;

/**
 * office's own setup checks, run on demand for the occ commands. The admin overview runs the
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

	public function __construct(
		private IAppConfig $appConfig,
		private DiscoveryService $discovery,
		private EditorCapabilitiesRefresher $capabilitiesRefresher,
		ISetupCheck ...$checks,
	) {
		$this->checks = array_values($checks);
	}

	/**
	 * Read the editor server's discovery and capabilities now, as the background job does, then
	 * run the checks. For `occ office:check`.
	 */
	public function checkNow(): OfficeCheckReport {
		// The capabilities only once discovery shows the editor answers, so an unreachable one
		// costs one timeout, as when the admin settings are saved.
		if ($this->isConfigured() && $this->discovery->refresh(force: true)) {
			$this->capabilitiesRefresher->refresh();
		}
		return $this->run();
	}

	/**
	 * Run the checks on what is stored, without reading from the editor server. For a caller that
	 * has just read from it, as saving the settings does.
	 */
	public function run(): OfficeCheckReport {
		$results = [];
		foreach ($this->checks as $check) {
			try {
				$result = $check->run();
			} catch (\Throwable $e) {
				// A check that throws fails, as on the admin overview.
				$result = SetupResult::error('The check failed: ' . $e->getMessage());
			}
			$results[] = ['name' => $check->getName(), 'result' => $result];
		}
		return new OfficeCheckReport($this->isConfigured(), $results);
	}

	private function isConfigured(): bool {
		return rtrim($this->appConfig->getValueString(Application::APP_ID, 'wopi_url', ''), '/') !== '';
	}
}
