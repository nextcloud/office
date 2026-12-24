<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Service;

use OCA\Files_Versions\Versions\IMetadataVersion;
use OCA\Files_Versions\Versions\IVersionManager;
use OCP\Files\File;
use OCP\IUserManager;
use Psr\Container\ContainerInterface;

/** The versions the files_versions app lists for a file. */
class VersionList {
	public function __construct(
		private ContainerInterface $container,
		private IUserManager $userManager,
	) {
	}

	/** Whether the app is there. */
	public function isAvailable(): bool {
		return interface_exists(IVersionManager::class);
	}

	/**
	 * Asking also adds a missing entry for the current content, except in a team folder (measured).
	 *
	 * @return list<StoredVersion> without those whose name and author can't be read; empty without the app
	 */
	public function of(File $file): array {
		// Not injected: a class that needs it couldn't be made while that app is off.
		if (!$this->isAvailable()) {
			return [];
		}
		// The app looks for the file in this user's folder. A file in a team folder has no owner to ask for.
		$uid = explode('/', $file->getPath(), 3)[1] ?? '';
		$user = $this->userManager->get($uid) ?? throw new \RuntimeException('File ' . $file->getId() . ' is not in a user\'s folder');

		$manager = $this->container->get(IVersionManager::class);
		if (!$manager instanceof IVersionManager) {
			throw new \RuntimeException('The versions app has no version manager');
		}

		$versions = [];
		foreach ($manager->getVersionsForFile($user, $file) as $version) {
			if ($version instanceof IMetadataVersion) {
				$versions[] = new StoredVersion($version->getTimestamp(), $version->getMetadataValue('label') ?? '', $version->getMetadataValue('author') ?? '');
			}
		}
		return $versions;
	}
}
