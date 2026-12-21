<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\OfficeTestFailingStub\Migration;

use OCP\Migration\IOutput;
use OCP\Migration\IRepairStep;

/**
 * Dies the way a broken app's uninstall step would. The server's repair runner catches
 * \Exception only, so an \Error leaves IAppManager::disableApp() with the app already
 * marked disabled.
 */
final class DieOnUninstall implements IRepairStep {
	public function getName(): string {
		return 'Die on uninstall';
	}

	public function run(IOutput $output): void {
		throw new \Error('uninstall step died');
	}
}
