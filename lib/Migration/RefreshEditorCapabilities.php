<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Migration;

use OCA\Office\Service\EditorCapabilitiesRefresher;
use OCP\Migration\IOutput;
use OCP\Migration\IRepairStep;

/**
 * Fetches the editor capabilities on install and upgrade, so they're known before the first
 * RefreshEditorCapabilitiesJob run.
 */
final class RefreshEditorCapabilities implements IRepairStep {
	public function __construct(
		private EditorCapabilitiesRefresher $refresher,
	) {
	}

	#[\Override]
	public function getName(): string {
		return 'Fetch the editor server capabilities';
	}

	#[\Override]
	public function run(IOutput $output): void {
		// A failure is logged by refresh(), RefreshEditorCapabilitiesJob retries it.
		$this->refresher->refresh();
	}
}
