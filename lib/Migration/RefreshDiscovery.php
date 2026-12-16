<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Migration;

use OCA\Office\AppInfo\Application;
use OCA\Office\Service\DiscoveryService;
use OCP\IAppConfig;
use OCP\Migration\IOutput;
use OCP\Migration\IRepairStep;

/**
 * Fetches discovery on install and upgrade, so the file actions work right away instead of
 * after the first RefreshDiscoveryJob run.
 */
final class RefreshDiscovery implements IRepairStep {
	public function __construct(
		private DiscoveryService $discoveryService,
		private IAppConfig $appConfig,
	) {
	}

	#[\Override]
	public function getName(): string {
		return 'Fetch the editor server discovery';
	}

	#[\Override]
	public function run(IOutput $output): void {
		// Left by development builds that stored the editor URL next to the document.
		$this->appConfig->deleteKey(Application::APP_ID, 'discovery_url');
		// A failure is logged by refresh(), RefreshDiscoveryJob retries it.
		$this->discoveryService->refresh(force: true);
	}
}
