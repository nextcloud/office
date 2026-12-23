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
use OCA\Office\Service\SessionFilesInFolder;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\Files\Config\IMountProviderCollection;
use OCP\IUser;
use OCP\User\Events\BeforeUserDeletedEvent;
use OCP\User\Events\UserDeletedEvent;
use Psr\Log\LoggerInterface;

/**
 * Ends a deleted user's editing sessions: drops the tokens where they are the editor or the
 * file's owner, and the tokens, locks and notes of postponed saves on the files in their home.
 *
 * Their home goes without a delete event for each file, so its files are found here, before the
 * user is deleted: afterwards the home can't be reliably looked up. Registered for both events,
 * and the container gives both the same instance. Nothing is dropped until the user is deleted,
 * since the deletion can still fail.
 *
 * @template-implements IEventListener<BeforeUserDeletedEvent|UserDeletedEvent>
 */
final class UserDeletedListener implements IEventListener {
	/** @var array<string, int[]> files with sessions in each deleted user's home, by user ID */
	private array $inHome = [];

	public function __construct(
		private WopiMapper $wopiMapper,
		private WopiLockMapper $wopiLockMapper,
		private SessionFilesInFolder $sessionFilesInFolder,
		private IMountProviderCollection $mountProviderCollection,
		private LoggerInterface $logger,
		private PostponedSaves $postponedSaves,
	) {
	}

	#[\Override]
	public function handle(Event $event): void {
		if ($event instanceof BeforeUserDeletedEvent) {
			$this->rememberFilesInHome($event->getUser());
			return;
		}
		if (!$event instanceof UserDeletedEvent) {
			return;
		}
		$this->endSessions($event->getUser()->getUID());
	}

	private function rememberFilesInHome(IUser $user): void {
		$uid = $user->getUID();
		// What an earlier, stopped deletion of this user found is stale.
		unset($this->inHome[$uid]);
		try {
			$storageId = $this->mountProviderCollection->getHomeMountForUser($user)->getNumericStorageId();
			if ($storageId !== null) {
				$this->inHome[$uid] = $this->sessionFilesInFolder->findInStorage($storageId);
			}
		} catch (\Throwable $e) {
			// Housekeeping must not stop the user's deletion.
			$this->logger->error('Could not find the editing sessions in the home of user {uid} before it is deleted.', ['uid' => $uid, 'exception' => $e]);
		}
	}

	private function endSessions(string $uid): void {
		$fileIds = $this->inHome[$uid] ?? [];
		unset($this->inHome[$uid]);

		// The user is already gone: a failure here must not fail the request that deleted them,
		// and one table failing must not keep the others' rows.
		$this->dropOrLog('tokens', $uid, function () use ($uid, $fileIds): void {
			$this->wopiMapper->deleteByUser($uid);
			$this->wopiMapper->deleteByFileIds($fileIds);
		});
		$this->dropOrLog('locks', $uid, fn () => $this->wopiLockMapper->deleteByFileIds($fileIds));
		$this->dropOrLog('postponed saves', $uid, fn () => $this->postponedSaves->deleteByFileIds($fileIds));
	}

	/** @param callable(): void $drop */
	private function dropOrLog(string $rows, string $uid, callable $drop): void {
		try {
			$drop();
		} catch (\Throwable $e) {
			$this->logger->error('Could not drop the {rows} of deleted user {uid}.', ['rows' => $rows, 'uid' => $uid, 'exception' => $e]);
		}
	}
}
