<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\BackgroundJob;

use OCA\Office\Service\EditorCapabilitiesRefresher;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\TimedJob;

/**
 * Keeps the stored editor capabilities current; they change when the editor server is
 * upgraded, so an hourly fetch is enough. Time-sensitive like the discovery job: as a
 * time-insensitive job it would wait for the maintenance window, up to a day.
 */
final class RefreshEditorCapabilitiesJob extends TimedJob {
	public function __construct(
		ITimeFactory $time,
		private EditorCapabilitiesRefresher $refresher,
	) {
		parent::__construct($time);
		$this->setInterval(60 * 60);
	}

	#[\Override]
	protected function run(mixed $argument): void {
		$this->refresher->refresh();
	}
}
