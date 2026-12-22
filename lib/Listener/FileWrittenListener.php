<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Listener;

use OCA\Files_Versions\Events\VersionRestoredEvent;
use OCA\Office\Db\WriteCounts;
use OCA\Office\Service\LogThrottle;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\Files\Events\Node\NodeWrittenEvent;
use OCP\Files\File;
use OCP\Files\NotFoundException;
use Psr\Log\LoggerInterface;

/**
 * Counts each write to a file, whoever makes it, and each restored version, which the server
 * doesn't report as a write.
 *
 * @template-implements IEventListener<Event>
 */
final class FileWrittenListener implements IEventListener {
	public function __construct(
		private WriteCounts $writeCounts,
		private LoggerInterface $logger,
		private LogThrottle $logThrottle,
	) {
	}

	#[\Override]
	public function handle(Event $event): void {
		// This runs inside other people's uploads, which must not fail because of it.
		try {
			$fileId = $this->writtenFile($event);
			if ($fileId !== null) {
				$this->writeCounts->increase($fileId);
			}
		} catch (NotFoundException) {
			// Gone already: nobody is left to be told its Version.
		} catch (\Throwable $e) {
			// What fails here usually fails for every write on the server. An hour, not a day, so that
			// an error that passes doesn't hide a lasting one for long.
			$message = 'Could not count a write to a file. An editor may go on using its earlier copy of it.';
			if ($this->logThrottle->allows('write-not-counted', 3600)) {
				$this->logger->error($message . ' (repeats within an hour are logged at debug level)', ['exception' => $e]);
			} else {
				$this->logger->debug($message, ['exception' => $e]);
			}
		}
	}

	private function writtenFile(Event $event): ?int {
		if ($event instanceof NodeWrittenEvent) {
			$node = $event->getNode();
			return $node instanceof File ? $node->getId() : null;
		}
		if ($event instanceof VersionRestoredEvent) {
			return $event->getVersion()->getSourceFile()->getId();
		}
		return null;
	}
}
