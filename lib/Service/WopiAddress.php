<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Service;

use OCP\IConfig;
use OCP\IURLGenerator;

/**
 * The address an editor knows a file by: its WOPISrc, which ends in the WOPI file id
 * "{fileid}_{instanceid}". The instance id keeps two servers that share an editor apart: Euro-Office
 * 9.3 tells documents apart by that last part of the address alone.
 */
final class WopiAddress {
	public function __construct(
		private IConfig $config,
		private IURLGenerator $urlGenerator,
	) {
	}

	/** @throws \RuntimeException if this server has no instance id */
	public function id(int $fileId): string {
		$instanceId = $this->config->getSystemValueString('instanceid');
		if ($instanceId === '') {
			throw new \RuntimeException('No instanceid in config.php, so no file has a WOPI address');
		}
		return $fileId . '_' . $instanceId;
	}

	/** @throws \RuntimeException if this server has no instance id */
	public function url(int $fileId): string {
		return $this->urlGenerator->linkToRouteAbsolute('office.wopi.checkFileInfo', ['fileId' => $this->id($fileId)]);
	}
}
