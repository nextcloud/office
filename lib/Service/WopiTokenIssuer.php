<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Service;

use OCA\Office\Db\Wopi;
use OCA\Office\Db\WopiMapper;
use OCA\Office\Wopi\Rights;
use OCA\Office\Wopi\WopiRight;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Files\Events\Node\BeforeNodeReadEvent;
use OCP\Files\File;
use OCP\Files\IRootFolder;
use OCP\Files\Node;
use OCP\Files\NotFoundException;
use OCP\Files\NotPermittedException;
use OCP\Files\Storage\ISharedStorage;
use OCP\IURLGenerator;

/**
 * Opens WOPI sessions: stores a session row and hands out its access token, once.
 */
class WopiTokenIssuer {
	public function __construct(
		private IRootFolder $rootFolder,
		private WopiMapper $wopiMapper,
		private IURLGenerator $urlGenerator,
		private IEventDispatcher $eventDispatcher,
		private ?string $userId,
	) {
	}

	/**
	 * Open a session for the logged-in user on a file they can read.
	 *
	 * @param int $fileId NC file ID
	 * @param bool $readOnly the user asked not to change the file: the session gets no write right
	 * @param ?Node[] $nodes what nodesForUser() gave, so that a caller who already decided something
	 *                       from them gets a session on those same paths, without looking the file up again
	 * @throws NotPermittedException if the file is unreadable or the user has no access
	 * @throws \OCP\Files\NotFoundException if the file does not exist
	 */
	public function forUser(int $fileId, bool $readOnly = false, ?array $nodes = null): IssuedToken {
		return $this->openForUser((string)$this->userId, $fileId, null, $readOnly, $nodes ?? $this->nodesForUser($fileId));
	}

	/** @return Node[] every path the file reaches the logged-in user along */
	public function nodesForUser(int $fileId): array {
		return $this->nodesFor((string)$this->userId, $fileId);
	}

	/**
	 * Open a session on a file a session just created from its document (PutRelativeFile), for the same
	 * editor. It has the editor's own rights on the copy, as if opened from Files, and ends no later
	 * than the session that created it. Its address is that session's: the request at hand is the editor
	 * server's, which may reach Nextcloud by another one than the user's browser.
	 *
	 * @throws NotPermittedException if the editor can't reach the new file
	 */
	public function forCopy(Wopi $creator, File $copy): IssuedToken {
		$editorUid = (string)$creator->getEditorUid();
		return $this->openForUser($editorUid, $copy->getId(), $creator, false, $this->nodesFor($editorUid, $copy->getId()));
	}

	/**
	 * @param ?Wopi $creator the session this one must end no later than and takes its address from, if any
	 * @param Node[] $nodes every path the file reaches the editor along
	 * @throws NotPermittedException
	 */
	private function openForUser(string $editorUid, int $fileId, ?Wopi $creator, bool $readOnly, array $nodes): IssuedToken {
		$serverHost = $creator?->getServerHost() ?? '';
		$file = self::preferred($nodes);

		$ceiling = self::ceiling(!$readOnly && $file->isUpdateable(), $this->isDownloadDisabled($nodes), throughLink: false);

		$owner = $file->getOwner();
		$ownerUid = $owner !== null ? $owner->getUID() : $editorUid;

		// Fire the read event so audit logging picks it up.
		$this->eventDispatcher->dispatchTyped(new BeforeNodeReadEvent($file));

		return $this->wopiMapper->generateFileToken(
			fileId: $fileId,
			ownerUid: $ownerUid,
			editorUid: $editorUid,
			version: (string)$file->getMtime(),
			ceiling: $ceiling,
			serverHost: $serverHost !== '' ? $serverHost : $this->urlGenerator->getAbsoluteURL('/'),
			expiresBy: $creator?->getExpiry(),
		);
	}

	/** @return Node[] every path the file reaches $uid along */
	private function nodesFor(string $uid, int $fileId): array {
		return $this->rootFolder->getUserFolder($uid)->getById($fileId);
	}

	/**
	 * @param Node[] $nodes
	 * @throws NotPermittedException if none of them can be read
	 */
	private static function preferred(array $nodes): File {
		return PreferredFileNode::among($nodes) ?? throw new NotPermittedException();
	}

	/**
	 * Whether a share the user received the file through forbids downloading it. The same
	 * file can reach a user along several paths; one that forbids it is enough.
	 *
	 * @param Node[] $nodes
	 */
	private function isDownloadDisabled(array $nodes): bool {
		foreach ($nodes as $node) {
			try {
				$storage = $node->getStorage();
			} catch (NotFoundException) {
				continue;
			}
			if (!$storage->instanceOfStorage(ISharedStorage::class)) {
				continue;
			}
			if ($storage->getShare()->getAttributes()?->getAttribute('permissions', 'download') === false) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Open a session through a share link, for a guest or a logged-in visitor the link is the only way in for.
	 *
	 * @param int $fileId NC file ID (must be reachable via $ownerUid)
	 * @param string $ownerUid File owner whose storage is used for I/O
	 * @param string $shareToken The share the session is opened through; access is re-checked against it
	 * @param string|null $editorUid The logged-in visitor, or null for an anonymous guest
	 * @param string $guestName Display name shown in the editor
	 * @param bool $canWrite Whether the share allows editing
	 * @param string|null $sharePassword The share's stored password hash, as IShare::getPassword() gives it
	 */
	public function forShareLink(
		int $fileId,
		string $ownerUid,
		#[\SensitiveParameter]
		string $shareToken,
		?string $editorUid,
		string $guestName,
		bool $canWrite,
		bool $hideDownload,
		#[\SensitiveParameter]
		?string $sharePassword,
	): IssuedToken {
		$ownerFolder = $this->rootFolder->getUserFolder($ownerUid);
		$file = $ownerFolder->getFirstNodeById($fileId);

		if (!$file instanceof File || !$file->isReadable()) {
			throw new NotPermittedException();
		}

		$this->eventDispatcher->dispatchTyped(new BeforeNodeReadEvent($file));

		$serverHost = $this->urlGenerator->getAbsoluteURL('/');
		$version = (string)$file->getMtime();

		return $this->wopiMapper->generateGuestToken(
			fileId: $fileId,
			ownerUid: $ownerUid,
			shareToken: $shareToken,
			editorUid: $editorUid,
			guestDisplayname: $guestName,
			version: $version,
			ceiling: self::ceiling($canWrite, $hideDownload, throughLink: true),
			serverHost: $serverHost,
			linkPasswordFp: Wopi::linkPasswordFingerprint($sharePassword),
		);
	}

	/**
	 * The most a session may ever do, fixed when it opens: the access checked on each
	 * request can take rights away from it but never add any.
	 */
	public static function ceiling(bool $canWrite, bool $hideDownload, bool $throughLink): Rights {
		// Built up from named rights, so a right added to WopiRight is in no session until it is placed here.
		$ceiling = Rights::of(WopiRight::Read);
		if ($canWrite) {
			$ceiling = $ceiling->with(WopiRight::Write, WopiRight::Rename);
		}
		if (!$hideDownload) {
			$ceiling = $ceiling->with(WopiRight::Download, WopiRight::Print, WopiRight::Copy, WopiRight::Export);
			// A copy saved from the document is a download too. Not through a link: where a guest's
			// copy would go is the form-submit design's to settle.
			if (!$throughLink) {
				$ceiling = $ceiling->with(WopiRight::WriteRelative);
			}
		}
		return $ceiling;
	}
}
