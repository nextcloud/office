<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\OfficeValidator\AppInfo;

use OCA\OfficeValidator\Middleware\DeleteFileStandIn;
use OCP\AppFramework\App;
use OCP\AppFramework\Bootstrap\IBootContext;
use OCP\AppFramework\Bootstrap\IBootstrap;
use OCP\AppFramework\Bootstrap\IRegistrationContext;

final class Application extends App implements IBootstrap {
	public function __construct() {
		parent::__construct('office_validator');
	}

	#[\Override]
	public function register(IRegistrationContext $context): void {
		// Global: it has to see office's WOPI requests.
		$context->registerMiddleware(DeleteFileStandIn::class, true);
	}

	#[\Override]
	public function boot(IBootContext $context): void {
	}
}
