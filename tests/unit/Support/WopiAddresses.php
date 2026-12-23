<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Tests\Unit\Support;

use OCA\Office\Service\WopiAddress;
use OCP\IConfig;
use OCP\IURLGenerator;

trait WopiAddresses {
	/** Addresses as a server with this instanceid builds them. */
	private function wopiAddress(?IURLGenerator $urlGenerator = null, string $instanceId = 'ocinst'): WopiAddress {
		$config = $this->createMock(IConfig::class);
		$config->method('getSystemValueString')->with('instanceid')->willReturn($instanceId);
		return new WopiAddress($config, $urlGenerator ?? $this->createMock(IURLGenerator::class));
	}
}
