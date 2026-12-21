<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Service;

use OCA\Office\Db\Wopi;
use OCP\Files\File;
use OCP\Files\IRootFolder;
use OCP\Files\NotFoundException;
use OCP\Files\NotPermittedException;
use OCP\IURLGenerator;
use OCP\User\Exceptions\UserNotFoundException;

/**
 * Where a WOPI session's file lives, as the CheckFileInfo breadcrumb keys an editor uses for
 * "Open file location": a link to the file's folder in Files and that folder's name, both from
 * the path the session reaches the file by.
 */
final class WopiFileLocation {
	/** @psalm-suppress PossiblyUnusedMethod Constructed by the DI container */
	public function __construct(
		private IURLGenerator $urlGenerator,
		private IRootFolder $rootFolder,
	) {
	}

	/**
	 * Only for a user's own session. A share-link visitor has no Files to go back to, and the
	 * folder name would tell them where the owner keeps the file.
	 *
	 * @param File $file the session's file, reached through the editor's own folder
	 * @return array{BreadcrumbFolderUrl?: string, BreadcrumbFolderName?: string}
	 */
	public function breadcrumb(Wopi $token, File $file): array {
		$uid = $token->getEditorUid();
		$serverHost = $token->getServerHost();
		if ($token->isShareSession() || $uid === null || $uid === '' || preg_match('#^https?://#i', $serverHost) !== 1) {
			return [];
		}

		try {
			$parent = $file->getParent();
			$folder = $this->rootFolder->getUserFolder($uid)->getRelativePath($parent->getPath());
		} catch (NotFoundException|NotPermittedException|UserNotFoundException) {
			return [];
		}
		if ($folder === null) {
			return [];
		}

		// The folder of the path the session uses, which a file reached along several paths
		// needs: Files' /f/{fileid} would pick its own. openfile=false shows the file there
		// instead of opening it in the editor again; these are the parameters /f/ sends on.
		$path = $this->urlGenerator->linkToRoute('files.view.indexViewFileid', [
			'view' => 'files',
			'fileid' => $file->getId(),
			'dir' => $folder,
			'openfile' => 'false',
		]);
		// The router answers '' for a route it can't find, such as with Files disabled.
		if ($path === '') {
			return [];
		}
		$fields = ['BreadcrumbFolderUrl' => $this->onBrowserFacingHost($serverHost, $path)];
		// The home folder itself has no name of its own to show.
		if ($folder !== '/') {
			$fields['BreadcrumbFolderName'] = $parent->getName();
		}

		return $fields;
	}

	/**
	 * The user's browser opens the link, but CheckFileInfo comes from the editor server, which
	 * may reach Nextcloud by another address (callback_url). The token keeps the address the
	 * browser opened the editor from, with the web root, as the base for the link.
	 */
	private function onBrowserFacingHost(string $serverHost, string $path): string {
		$webroot = $this->urlGenerator->getWebroot();
		if ($webroot !== '' && str_starts_with($path, $webroot)) {
			$path = substr($path, strlen($webroot));
		}
		// Whether Nextcloud's links carry /index.php depends on the web server of the request at
		// hand, and the editor server's may rewrite to the front controller where the browser's
		// doesn't. A link through /index.php works on both.
		if (!str_starts_with($path, '/index.php/')) {
			$path = '/index.php' . $path;
		}
		return rtrim($serverHost, '/') . $path;
	}
}
