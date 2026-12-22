<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Service;

use OCA\Office\Db\Wopi;
use OCA\Office\Exception\FreeNameNotAllowedException;
use OCA\Office\Exception\RelativeTargetExistsException;
use OCA\Office\Exception\WopiRequestRefused;
use OCA\Office\Wopi\BrowserFacingUrl;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IFilenameValidator;
use OCP\Files\IRootFolder;
use OCP\Files\Node;
use OCP\Files\NotFoundException;
use OCP\Files\NotPermittedException;
use OCP\IURLGenerator;
use OCP\Lock\LockedException;

/**
 * The new file of a PutRelativeFile (Save As, export, convert): where it goes, creating it under a free
 * name without overwriting anything, and how the editor is told about it.
 */
final class RelativeFileCreator {
	public function __construct(
		private IRootFolder $rootFolder,
		private FolderLock $folderLock,
		private IFilenameValidator $filenameValidator,
		private WopiTokenIssuer $tokenIssuer,
		private IURLGenerator $urlGenerator,
		private DiscoveryService $discoveryService,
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
	 * Create $name with $content in the folder $choose gives. With $exactName, a name already taken is refused;
	 * otherwise the file gets the next free name, "name (2).ext". Choosing the name and writing the
	 * file hold a lock on the folder, as Folder::newFile() would write over a file that exists. The
	 * content is written in the same newFile(), which for a name not yet taken needs only Create on
	 * the folder. Waiting for that lock can take a while, so $choose runs once it is held.
	 *
	 * @param Folder $first the folder to hold first: what $choose is expected to give
	 * @param \Closure(): Folder $choose checks what the session may do now; what it throws ends the save
	 * @param resource $content
	 * @throws RelativeTargetExistsException if $exactName and the name is taken
	 * @throws WopiRequestRefused if another request holds the folder for too long
	 * @throws FreeNameNotAllowedException if the name is taken and the next free one isn't allowed
	 * @throws LockedException if the new file is locked
	 * @throws NotPermittedException
	 */
	public function create(Folder $first, \Closure $choose, string $name, bool $exactName, $content): File {
		return $this->folderLock->whileHeldAsChosen($first, $choose, function (Folder $folder) use ($name, $exactName, $content): File {
			$taken = $exactName ? $this->nodeAt($folder, $name) : null;
			if ($taken !== null) {
				throw new RelativeTargetExistsException($taken->getId());
			}
			return $folder->newFile($exactName ? $name : FreeName::in($this->filenameValidator, $folder, $name), $content);
		});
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
}
