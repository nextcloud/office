<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office;

use OCA\Office\AppInfo\Application;
use OCA\Office\Service\DiscoveryService;
use OCA\Office\Service\NewDocumentTypes;
use OCP\App\IAppManager;
use OCP\Capabilities\ICapability;
use OCP\Capabilities\IInitialStateExcludedCapability;
use OCP\IAppConfig;
use OCP\IUserSession;

/**
 * What clients need to offer office for a file: the types it opens and whether it creates
 * documents. The field names are richdocuments', so a client reading those maps one to one.
 * No server URLs or settings: every user of the app reads this.
 *
 * Every client's capabilities request reads it, so it reads only what is stored and never asks
 * the editor. Pages don't read it, so it is left out of their initial state.
 */
final class Capabilities implements ICapability, IInitialStateExcludedCapability {
	public function __construct(
		private IAppManager $appManager,
		private IUserSession $userSession,
		private IAppConfig $appConfig,
		private DiscoveryService $discoveryService,
		private NewDocumentTypes $newDocumentTypes,
	) {
	}

	/**
	 * Nothing for a guest, for a user outside the groups the app is limited to, or while no editor
	 * server is set: none of them can open anything with it.
	 *
	 * @return array{}|array{office: array{version: string, mimetypes: list<string>, mimetypesNoDefaultOpen: list<string>, direct_editing: bool, templates: bool}}
	 */
	#[\Override]
	public function getCapabilities(): array {
		if ($this->userSession->getUser() === null
			|| !$this->appManager->isEnabledForUser(Application::APP_ID)
			|| $this->appConfig->getValueString(Application::APP_ID, 'wopi_url', '') === '') {
			return [];
		}

		return [
			'office' => [
				'version' => $this->appManager->getAppVersion(Application::APP_ID),
				'mimetypes' => $this->discoveryService->getOpenableMimeTypes(),
				// Types offered but not opened by default; none until the file actions keep the two apart.
				'mimetypesNoDefaultOpen' => [],
				// No direct editor is registered for the mobile apps yet.
				'direct_editing' => false,
				'templates' => $this->newDocumentTypes->offersAny(),
			],
		];
	}
}
