<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Listener;

use OCA\Office\Db\WopiMapper;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\Share\Events\ShareDeletedEvent;
use Psr\Log\LoggerInterface;

/**
 * Ends the editing sessions opened through a share link when the share is deleted: drops their
 * tokens. Shares without a link token (to users, groups) have no sessions opened through them;
 * their recipients' sessions are their own, and each WOPI request re-checks their access.
 *
 * @template-implements IEventListener<ShareDeletedEvent>
 */
final class ShareDeletedListener implements IEventListener {
	public function __construct(
		private WopiMapper $wopiMapper,
		private LoggerInterface $logger,
	) {
	}

	#[\Override]
	public function handle(Event $event): void {
		if (!$event instanceof ShareDeletedEvent) {
			return;
		}
		$share = $event->getShare();
		$shareToken = $share->getToken();
		/** @psalm-suppress DocblockTypeContradiction getToken() is documented as string, but is null for a share without a link */
		if ($shareToken === null || $shareToken === '') {
			return;
		}

		// The share is already gone: a failure here must not fail the request that deleted it.
		try {
			$this->wopiMapper->deleteByShareToken($shareToken);
		} catch (\Throwable $e) {
			$this->logger->error('Could not end the editing sessions of deleted share {shareId}.', ['shareId' => $share->getId(), 'exception' => $e]);
		}
	}
}
