<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Listener;

use OCA\Office\Service\NewDocumentTypes;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\Files\Template\FileCreatedFromTemplateEvent;

/**
 * Fills a document created from "New" without a template: the server creates it with
 * no content, which is no valid document of its kind.
 *
 * The event doesn't say which app's creator made the file, so this fills any empty file
 * of a kind this app creates, and leaves alone one another app's listener already filled.
 *
 * @template-implements IEventListener<Event|FileCreatedFromTemplateEvent>
 */
final class FileCreatedFromTemplateListener implements IEventListener {
	public function __construct(
		private NewDocumentTypes $newDocumentTypes,
	) {
	}

	#[\Override]
	public function handle(Event $event): void {
		if (!$event instanceof FileCreatedFromTemplateEvent || $event->getTemplate() !== null) {
			return;
		}

		$target = $event->getTarget();
		if ($target->getSize() > 0) {
			return;
		}

		$content = $this->newDocumentTypes->emptyContent(strtolower($target->getExtension()));
		if ($content !== null) {
			$target->putContent($content);
		}
	}
}
