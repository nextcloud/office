<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\BackgroundJob;

use OCA\Office\Service\EditorCapabilitiesRefresher;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJob;
use OCP\BackgroundJob\TimedJob;

/**
 * Keeps the stored editor capabilities current; they change when the editor server is
 * upgraded, so an hourly fetch is enough.
 */
final class RefreshEditorCapabilitiesJob extends TimedJob {
	public function __construct(
		ITimeFactory $time,
		private EditorCapabilitiesRefresher $refresher,
	) {
		parent::__construct($time);
		$this->setInterval(60 * 60);
		$this->setTimeSensitivity(IJob::TIME_INSENSITIVE);
	}

	#[\Override]
	protected function run(mixed $argument): void {
		$this->refresher->refresh();
	}
}
