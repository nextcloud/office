<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\BackgroundJob;

use OCA\Office\Service\DiscoveryService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\TimedJob;

/**
 * Keeps the stored discovery document current, so no request has to fetch it from the
 * editor server while a page renders.
 */
final class RefreshDiscoveryJob extends TimedJob {
	public function __construct(
		ITimeFactory $time,
		private DiscoveryService $discoveryService,
	) {
		parent::__construct($time);
		$this->setInterval(15 * 60);
	}

	#[\Override]
	protected function run(mixed $argument): void {
		$this->discoveryService->refresh(force: true);
	}
}
