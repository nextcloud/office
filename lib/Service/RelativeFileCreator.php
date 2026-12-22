<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Service;

use OCA\Office\Db\Wopi;
use OCA\Office\Exception\RelativeTargetExistsException;
use OCA\Office\Exception\RelativeTargetNotAllowedException;
use OCA\Office\Wopi\BrowserFacingUrl;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IFilenameValidator;
use OCP\Files\InvalidPathException;
use OCP\Files\IRootFolder;
use OCP\Files\Node;
use OCP\Files\NotFoundException;
use OCP\Files\NotPermittedException;
use OCP\IURLGenerator;
use OCP\Lock\ILockingProvider;
use OCP\Lock\LockedException;

/**
 * The new file of a PutRelativeFile (Save As, export, convert): where it goes, creating it under a free
 * name without overwriting anything, and how the editor is told about it.
 */
final class RelativeFileCreator {
	/**
	 * The folder is held while the name is picked and the file is written. The body is spooled
	 * before that, so the hold is the write from the spool to storage, long only on slow or remote
	 * storage. Requests into one folder queue behind each other: 30 s (120 tries, 250 ms apart) is
	 * a request's whole wait, not a wait per holder. Then 503, which Euro-Office reports as a
	 * failed save without retrying.
	 */
	private const LOCK_ATTEMPTS = 120;
	private const LOCK_RETRY_MICROSECONDS = 250_000;

	public function __construct(
		private IRootFolder $rootFolder,
		private ILockingProvider $lockingProvider,
		private WopiTokenIssuer $tokenIssuer,
		private IURLGenerator $urlGenerator,
		private DiscoveryService $discoveryService,
		private IFilenameValidator $filenameValidator,
		private Sleeper $sleeper,
	) {
	}

	/**
	 * The folder a copy of $source goes to: beside it when the user may create files there, else
	 * the user's own folder, as when the file reached them through a read-only share.
	 *
	 * @throws NotPermittedException if the user may create files in neither
	 */
	public function folderFor(File $source, string $editorUid): Folder {
		try {
			$parent = $source->getParent();
			if ($parent->isCreatable()) {
				return $parent;
			}
		} catch (NotFoundException) {
			// No folder above it in the user's view: their own folder takes the copy.
		}

		$home = $this->rootFolder->getUserFolder($editorUid);
		if (!$home->isCreatable()) {
			throw new NotPermittedException('Neither the folder of the file nor the user\'s own folder takes new files');
		}
		return $home;
	}

	/**
	 * Create $name in $folder with $content. With $exactName, a name already taken is refused;
	 * otherwise the file gets the next free name, "name (2).ext". Choosing the name and writing the
	 * file hold a lock on the folder, as Folder::newFile() would write over a file that exists. The
	 * content is written in the same newFile(), which for a name not yet taken needs only Create on
	 * the folder.
	 *
	 * @param resource $content
	 * @throws RelativeTargetExistsException if $exactName and the name is taken
	 * @throws RelativeTargetNotAllowedException if the free name is not allowed, e.g. " (2)" takes it past the length limit
	 * @throws LockedException if another request holds the folder for too long
	 * @throws NotPermittedException
	 */
	public function create(Folder $folder, string $name, bool $exactName, $content): File {
		$key = 'office/put-relative/' . $folder->getId();
		$this->acquire($key);
		try {
			$taken = $exactName ? $this->nodeAt($folder, $name) : null;
			if ($taken !== null) {
				throw new RelativeTargetExistsException($taken->getId());
			}
			$target = $exactName ? $name : $this->freeName($folder, $name);
			$file = $folder->newFile($target, $content);
		} finally {
			$this->lockingProvider->releaseLock($key, ILockingProvider::LOCK_EXCLUSIVE);
		}
		return $file;
	}

	/** The node named $name in $folder, or null: one lookup, so nothing removes it between two. */
	private function nodeAt(Folder $folder, string $name): ?Node {
		try {
			return $folder->get($name);
		} catch (NotFoundException) {
			return null;
		}
	}

	/**
	 * The next free name in $folder. The requested name was checked; the free one can be longer,
	 * and core would only refuse it while writing.
	 *
	 * @throws RelativeTargetNotAllowedException
	 */
	private function freeName(Folder $folder, string $name): string {
		$free = $folder->getNonExistingName($name);
		try {
			$this->filenameValidator->validateFilename($free);
		} catch (InvalidPathException $e) {
			throw new RelativeTargetNotAllowedException('The free name for the copy is not allowed', 0, $e);
		}
		return $free;
	}

	/**
	 * PutRelativeFile's answer for $copy: its name, its WOPISrc with a new token for $creator's editor,
	 * and the pages that open it. The token has the editor's rights on the copy and ends no later than
	 * $creator's.
	 *
	 * @return array{Name: string, Url: string, HostEditUrl: string, HostViewUrl: string}
	 * @throws NotPermittedException if the editor can't reach the new file
	 */
	public function describe(File $copy, Wopi $creator): array {
		$issued = $this->tokenIssuer->forCopy($creator, $copy);
		$wopiSrc = $this->discoveryService->editorReachableUrl(
			$this->urlGenerator->linkToRouteAbsolute('office.wopi.checkFileInfo', ['fileId' => $copy->getId()]),
		);
		// The user's browser opens the page; the request at hand is the editor server's.
		$page = BrowserFacingUrl::build(
			$creator->getServerHost(),
			$this->urlGenerator->getWebroot(),
			$this->urlGenerator->linkToRoute('office.editor.open', ['fileId' => $copy->getId()]),
		) ?? $this->urlGenerator->linkToRouteAbsolute('office.editor.open', ['fileId' => $copy->getId()]);

		return [
			'Name' => $copy->getName(),
			'Url' => $wopiSrc . '?access_token=' . urlencode($issued->token()),
			'HostEditUrl' => $page,
			'HostViewUrl' => $page,
		];
	}

	/** @throws LockedException */
	private function acquire(string $key): void {
		for ($attempt = 1; ; $attempt++) {
			try {
				$this->lockingProvider->acquireLock($key, ILockingProvider::LOCK_EXCLUSIVE);
				return;
			} catch (LockedException $e) {
				if ($attempt >= self::LOCK_ATTEMPTS) {
					throw $e;
				}
				$this->sleeper->sleep(self::LOCK_RETRY_MICROSECONDS);
			}
		}
	}
}
