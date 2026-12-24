<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Listener;

use OCA\Office\Db\PostponedSaves;
use OCA\Office\Db\WopiLockMapper;
use OCA\Office\Db\WopiMapper;
use OCA\Office\Service\FilesLockMirror;
use OCA\Office\Service\SessionFilesInFolder;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\Files\Events\Node\BeforeNodeDeletedEvent;
use OCP\Files\Events\Node\NodeDeletedEvent;
use OCP\Files\FileInfo;
use OCP\Files\InvalidPathException;
use OCP\Files\Node;
use OCP\Files\NotFoundException;
use Psr\Log\LoggerInterface;

/**
 * Ends the editing sessions on a deleted file, or on every file under a deleted folder: drops
 * their tokens and locks, and the notes of saves that were to come again. Moving a file to the trash counts as deleting it.
 *
 * Registered for both events, and the container gives both the same instance. The files under
 * a folder are found before it is deleted, because afterwards the file cache no longer has them
 * where the folder was (they are gone, or in the trash). Nothing is dropped until the delete
 * has happened, since a listener can still stop it.
 *
 * @template-implements IEventListener<BeforeNodeDeletedEvent|NodeDeletedEvent>
 */
final class NodeDeletedListener implements IEventListener {
	/** @var array<int, int[]> files with sessions under each folder being deleted, by folder ID */
	private array $underFolder = [];

	public function __construct(
		private WopiMapper $wopiMapper,
		private WopiLockMapper $wopiLockMapper,
		private SessionFilesInFolder $sessionFilesInFolder,
		private FilesLockMirror $filesLock,
		private LoggerInterface $logger,
		private PostponedSaves $postponedSaves,
	) {
	}

	#[\Override]
	public function handle(Event $event): void {
		if ($event instanceof BeforeNodeDeletedEvent) {
			$this->rememberFilesUnder($event->getNode());
			return;
		}
		if (!$event instanceof NodeDeletedEvent) {
			return;
		}
		$this->endSessions($event->getNode());
	}

	private function rememberFilesUnder(Node $node): void {
		$folderId = $this->fileId($node);
		if ($folderId === null) {
			return;
		}
		// What an earlier, stopped delete of this folder found is stale.
		unset($this->underFolder[$folderId]);
		try {
			if ($node->getType() !== FileInfo::TYPE_FOLDER) {
				return;
			}
			$this->underFolder[$folderId] = $this->sessionFilesInFolder->find($folderId);
		} catch (\Throwable $e) {
			// Housekeeping must not stop the user's delete.
			$this->logger->error('Could not find the editing sessions under folder {fileId} before it is deleted.', ['fileId' => $folderId, 'exception' => $e]);
		}
	}

	private function endSessions(Node $node): void {
		$fileId = $this->fileId($node);
		if ($fileId === null) {
			return;
		}
		$fileIds = [$fileId, ...($this->underFolder[$fileId] ?? [])];
		unset($this->underFolder[$fileId]);

		// The files whose lock in Files to release, found before their lock rows are dropped.
		try {
			$locked = $this->wopiLockMapper->lockedAmong($fileIds);
		} catch (\Throwable $e) {
			// Then release them all: once the rows are gone, nothing would release them later.
			$this->logger->error('Could not find the locks of deleted file {fileId}.', ['fileId' => $fileId, 'exception' => $e]);
			$locked = $fileIds;
		}

		// The locks stop counting first, so that a release that fails, or never happens, leaves an
		// expired row for ReleaseExpiredLocksJob to retry.
		try {
			$this->wopiLockMapper->expireByFileIds($locked);
		} catch (\Throwable $e) {
			$this->logger->error('Could not expire the locks of deleted file {fileId}.', ['fileId' => $fileId, 'exception' => $e]);
		}
		// The document itself can't be deleted while it is locked in Files, but a folder holding it
		// can: release the lock, or the document would come back from the trash still locked.
		$unreleased = $this->filesLock->releaseDeleted($locked);

		// The file is already gone: a failure here must not fail the request that deleted it, and
		// one table failing must not keep the others' rows.
		$drop = ['tokens' => [$this->wopiMapper, $fileIds], 'locks' => [$this->wopiLockMapper, array_values(array_diff($fileIds, $unreleased))], 'postponed saves' => [$this->postponedSaves, $fileIds]];
		foreach ($drop as $rows => [$mapper, $ids]) {
			if ($ids === []) {
				continue;
			}
			try {
				$mapper->deleteByFileIds($ids);
			} catch (\Throwable $e) {
				$this->logger->error('Could not drop the {rows} of deleted file {fileId}.', ['rows' => $rows, 'fileId' => $fileId, 'exception' => $e]);
			}
		}
	}

	/** Null when the node has no ID: nothing office stores can be for it. */
	private function fileId(Node $node): ?int {
		try {
			$fileId = $node->getId();
		} catch (NotFoundException|InvalidPathException) {
			return null;
		} catch (\Throwable $e) {
			$this->logger->error('Could not read the ID of a deleted file or folder.', ['exception' => $e]);
			return null;
		}

		return $fileId > 0 ? $fileId : null;
	}
}
