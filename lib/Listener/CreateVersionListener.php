<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Listener;

use OCA\Files_Versions\Events\CreateVersionEvent;
use OCA\Office\Service\SessionVersions;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;

/**
 * Answers the versions app, which asks before it stores a version.
 *
 * @template-implements IEventListener<Event>
 */
final class CreateVersionListener implements IEventListener {
	public function __construct(
		private SessionVersions $sessionVersions,
	) {
	}

	#[\Override]
	public function handle(Event $event): void {
		if ($event instanceof CreateVersionEvent && $this->sessionVersions->needsNone($event->getNode())) {
			$event->disableVersions();
		}
	}
}
