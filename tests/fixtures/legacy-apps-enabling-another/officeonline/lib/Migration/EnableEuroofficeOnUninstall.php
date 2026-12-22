<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\OfficeTestEnablingStub\Migration;

use OCP\App\IAppManager;
use OCP\Migration\IOutput;
use OCP\Migration\IRepairStep;
use OCP\Server;

/**
 * Enables eurooffice while the switch is disabling apps: what an admin could do at the same time.
 */
final class EnableEuroofficeOnUninstall implements IRepairStep {
	public function getName(): string {
		return 'Enable eurooffice on uninstall';
	}

	public function run(IOutput $output): void {
		Server::get(IAppManager::class)->enableApp('eurooffice');
	}
}
