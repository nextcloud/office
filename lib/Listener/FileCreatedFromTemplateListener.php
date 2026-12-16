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
use Psr\Log\LoggerInterface;

/**
 * Fills a document created from "New" without a template: the server creates it with
 * no content, which is no valid document of its kind.
 *
 * The event doesn't say which app's creator made the file, so this fills any empty file
 * of a kind this app creates, and leaves alone one another app's listener already filled.
 *
 * The server has created the file by the time this runs, so a failed write is logged rather
 * than thrown: thrown, it would fail the creation and still leave the empty file behind.
 *
 * @template-implements IEventListener<Event|FileCreatedFromTemplateEvent>
 */
final class FileCreatedFromTemplateListener implements IEventListener {
	public function __construct(
		private NewDocumentTypes $newDocumentTypes,
		private LoggerInterface $logger,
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

		try {
			$content = $this->newDocumentTypes->emptyContent(strtolower($target->getExtension()));
			if ($content !== null) {
				$target->putContent($content);
			}
		} catch (\Throwable $e) {
			// A share that allows creating files but not changing them, or a full quota.
			$this->logger->warning('Could not write the empty document into a new file', ['exception' => $e]);
		}
	}
}
