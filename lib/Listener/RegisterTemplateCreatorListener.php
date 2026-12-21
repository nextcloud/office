<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Listener;

use OCA\Office\AppInfo\Application;
use OCA\Office\Service\EditingAvailability;
use OCA\Office\Service\NewDocumentTypes;
use OCP\App\IAppManager;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\Files\Template\RegisterTemplateCreatorEvent;
use OCP\Files\Template\TemplateFileCreator;

/**
 * Offers this app's document kinds under "New" in Files.
 *
 * @template-implements IEventListener<Event|RegisterTemplateCreatorEvent>
 */
final class RegisterTemplateCreatorListener implements IEventListener {
	public function __construct(
		private IAppManager $appManager,
		private NewDocumentTypes $newDocumentTypes,
		private EditingAvailability $availability,
	) {
	}

	#[\Override]
	public function handle(Event $event): void {
		// Not for a user outside the groups the app is limited to.
		if (!$event instanceof RegisterTemplateCreatorEvent || !$this->appManager->isEnabledForUser(Application::APP_ID)) {
			return;
		}
		// Only while Nextcloud Office edits: otherwise the new file couldn't open in it, and a legacy app offers its own.
		if (!$this->availability->isActive()) {
			return;
		}

		$templateManager = $event->getTemplateManager();
		foreach ($this->newDocumentTypes->editableCreators() as $creator) {
			$templateManager->registerTemplateFileCreator(static fn (): TemplateFileCreator => $creator);
		}
	}
}
