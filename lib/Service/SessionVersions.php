<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Service;

use OCA\Office\Db\WopiLockMapper;
use OCP\Files\File;
use OCP\Files\Node;
use OCP\IUserSession;
use Psr\Log\LoggerInterface;

/**
 * Keeps the version from before an editing session. The versions app thins out what it stores: a
 * version for each of an editor's timed saves would push that one out within hours. So a save that
 * only replaces the session's own last one leaves no version, unless the newest version before that is
 * an hour older or more.
 *
 * In any doubt a version is made, as without this class: that costs storage, not text.
 */
final class SessionVersions {
	private const int SECONDS_BETWEEN_VERSIONS = 3600;

	/** The file being saved while it still has the session's own last save, and the Version of that. */
	private ?int $fileId = null;
	private string $ownVersion = '';
	private bool $asked = false;

	public function __construct(
		private WopiLockMapper $locks,
		private FileVersion $fileVersion,
		private VersionList $versionList,
		private IUserSession $userSession,
		private LoggerInterface $logger,
		private LogThrottle $logThrottle,
	) {
	}

	/**
	 * Runs $write, a save of $file under the WOPI lock $lockId. Not for a closing save that brings new text:
	 * the editor doesn't send it again if its write breaks off, so what it replaces has to stay.
	 *
	 * @param bool $isLast whether it is the closing one. It isn't remembered: a session opened before it is
	 *                     stored has the same lock ID, and would otherwise replace it without a trace.
	 * @param \Closure(): void $write
	 */
	public function write(File $file, string $lockId, \Closure $write, bool $isLast = false): void {
		$before = $this->quietly(fn (): string => $this->fileVersion->of($file));
		try {
			if ($before !== null && $this->quietly(fn (): ?string => $this->locks->lastSave($file->getId(), $lockId)) === $before) {
				$this->fileId = $file->getId();
				$this->ownVersion = $before;
				// It asks nothing about an empty file.
				$this->asked = $file->getSize() === 0 || !$this->versionList->isAvailable();
			}
			$write();
			if ($this->fileId !== null && !$this->asked) {
				$this->warnThatNobodyAsked($this->fileId);
			}
		} finally {
			$this->fileId = null;
		}

		if ($before !== null && !$isLast) {
			$this->quietly(function () use ($file, $lockId, $before): void {
				$after = $this->fileVersion->of($file);
				// Otherwise someone else wrote right after this save, and the content is theirs.
				if (FileVersion::isOneWriteLater($before, $after)) {
					$this->locks->rememberSave($file->getId(), $lockId, $after);
				}
			});
		}
	}

	/**
	 * Whether the versions app should make no version of $node, which is about to be overwritten. Decided
	 * only now, because the write already holds the file's lock: no upload can come in between any more.
	 */
	public function needsNone(Node $node): bool {
		if ($this->fileId === null || !$node instanceof File || $node->getId() !== $this->fileId) {
			return false;
		}
		$this->asked = true;
		return $this->quietly(fn (): bool => $this->fileVersion->of($node) === $this->ownVersion
			// Changed on the storage itself, past Nextcloud.
			&& $node->getStorage()->filemtime($node->getInternalPath()) === $node->getMTime()
			&& self::hasRecentVersion($this->versionList->of($node), $node->getMTime(), $this->userSession->getUser() !== null)) === true;
	}

	/**
	 * Whether $file still has the last timed save remembered for the WOPI lock $lockId. Good enough to word a
	 * log line, but not to decide about a save, because of what it can't tell:
	 * - Which session made that save. All sessions of a file use the same lock ID, so it can be a newer one's,
	 *   and contain an upload that an older session never saw.
	 * - That any other content comes from outside the editor. Closing saves aren't remembered, nor are saves into
	 *   an empty file, from the Save button, or with a timestamp that was itself out of date.
	 */
	public function isLastTimedSave(File $file, string $lockId): bool {
		return $this->quietly(fn (): bool => $this->locks->lastSave($file->getId(), $lockId) === $this->fileVersion->of($file)) === true;
	}

	/**
	 * Whether the content saved at $time can go: nobody has named it, and there is a version less than an
	 * hour older.
	 *
	 * @param list<StoredVersion> $versions
	 */
	private static function hasRecentVersion(array $versions, int $time, bool $isAuthorKnown): bool {
		$current = null;
		$previous = null;
		foreach ($versions as $version) {
			if ($version->time === $time) {
				$current = $version;
			} elseif ($version->time < $time) {
				$previous = max($previous ?? $version->time, $version->time);
			}
		}
		// Without a version of its own, the new content takes over this one's entry, name included. Without
		// a user, as on a share link, it would take over the author as well.
		return $current !== null && $current->name === '' && ($isAuthorKnown || $current->author === '')
			&& $previous !== null && $time - $previous < self::SECONDS_BETWEEN_VERSIONS;
	}

	/**
	 * A save must not fail because of its versions.
	 *
	 * @template T
	 * @param \Closure(): T $do
	 * @return T|null null if it failed, which is logged
	 */
	private function quietly(\Closure $do): mixed {
		try {
			return $do();
		} catch (\Throwable $e) {
			$message = 'Could not work out which saves need a version. In doubt one is made.';
			if ($this->logThrottle->allows('session-versions-failed', 3600)) {
				$this->logger->error($message . ' (repeats within an hour, for any file, are logged at debug level)', ['exception' => $e]);
			} else {
				$this->logger->debug($message, ['exception' => $e]);
			}
			return null;
		}
	}

	private function warnThatNobodyAsked(int $fileId): void {
		if ($this->logThrottle->allows('session-versions-not-asked', 86400)) {
			$this->logger->warning('The versions app did not ask office whether a save of file {fileId} needs a version. If it stores one for every save, those can push out the version from before the editing session. (Logged once a day, for any file.)', ['fileId' => $fileId]);
		}
	}
}
