<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Service;

use OCA\Office\Db\Wopi;
use OCP\Encryption\IManager as IEncryptionManager;
use OCP\Files\NotFoundException;
use OCP\IAppConfig;
use OCP\IUserManager;
use OCP\IUserSession;

/**
 * Makes a WOPI token's editor the acting user before the token's file is resolved.
 *
 * WOPI requests come from the editor server, with no login session. The versions app
 * computes the path it versions relative to the acting user's folder, falling back to
 * the owner's, and records the acting user as the version's author. With no acting
 * user, a save by someone the file is shared with resolves the file in their own
 * folder, outside the owner's: the owner's previous content is overwritten without
 * a version, and no save names an author. Group folders treat a request with no
 * acting user as a share access and require the share permission to read, so reads
 * need the editor too.
 */
final class WopiUserScope {
	public function __construct(
		private IUserSession $userSession,
		private IUserManager $userManager,
		private IEncryptionManager $encryptionManager,
		private IAppConfig $appConfig,
	) {
	}

	/**
	 * @throws NotFoundException if the editor's account no longer exists
	 */
	public function actAsEditor(Wopi $wopi): void {
		$editorUid = $wopi->getEditorUid();

		// Share-link sessions reach the file through the owner's folder, so versions are
		// kept without an acting user. A logged-in link visitor can't be named either: the
		// versions app looks the file up in the visitor's own folder, where it isn't, and
		// logs an error instead of setting the author.
		if ($wopi->isShareSession() || $editorUid === null) {
			return;
		}

		// With per-user encryption keys and no logged-in user, the encryption module uses
		// the public share key. With the editor as acting user it would need the editor's
		// private key, which only a login session holds.
		if ($this->usesPerUserEncryptionKeys()) {
			return;
		}

		$editor = $this->userManager->get($editorUid);
		if ($editor === null) {
			throw new NotFoundException('The editor of this WOPI token no longer exists');
		}
		$this->userSession->setVolatileActiveUser($editor);
	}

	private function usesPerUserEncryptionKeys(): bool {
		// The encryption app's own setting and default, read the way that app reads it.
		return $this->encryptionManager->isEnabled()
			&& !$this->appConfig->getValueBool('encryption', 'useMasterKey', true);
	}
}
