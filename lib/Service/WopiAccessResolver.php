<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Service;

use OCA\Office\Db\Wopi;
use OCA\Office\Wopi\Rights;
use OCA\Office\Wopi\WopiRight;
use OCP\Constants;
use OCP\Files\DavUtil;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\Mount\IMovableMount;
use OCP\Files\Node;
use OCP\Files\NotFoundException;
use OCP\Files\Storage\ISharedStorage;
use OCP\IUser;
use OCP\IUserManager;
use OCP\Share\Exceptions\ShareNotFound;
use OCP\Share\IManager as IShareManager;
use OCP\Share\IShare;
use OCP\User\Exceptions\UserNotFoundException;

/**
 * Resolve a WOPI token to its file and the rights it has now, on every request.
 *
 * The token says who opened which file; what they may do is worked out from today's
 * permissions. User tokens reach the file through the editor's own folder. Share-link tokens
 * go through the live share, so deleting it, letting it expire or narrowing it takes effect
 * on the next request instead of when the token expires.
 */
final class WopiAccessResolver {
	public function __construct(
		private IRootFolder $rootFolder,
		private IShareManager $shareManager,
		private IUserManager $userManager,
	) {
	}

	/**
	 * Rights not in $asked are left out of the result; Rename costs a parent lookup, so it is
	 * worked out only when asked for.
	 *
	 * @param ?IUser $editor the token's editor, as editor() returned it
	 * @throws NotFoundException if the file or the share it was opened through is gone
	 */
	public function resolve(Wopi $wopi, ?IUser $editor, Rights $asked): WopiAccess {
		$access = $wopi->isShareSession()
			? $this->resolveThroughShare($wopi, $editor)
			: $this->resolveForUser($wopi, $editor, $asked);

		return new WopiAccess($access->file, $access->rights->intersect($asked->with(WopiRight::Read)), $editor);
	}

	/**
	 * The editor's account, checked for every kind of session before anything acts as them;
	 * null for an anonymous link guest.
	 *
	 * @throws NotFoundException if the account is gone or disabled
	 */
	public function editor(Wopi $wopi): ?IUser {
		$editorUid = $wopi->getEditorUid();
		if ($editorUid === null) {
			return null;
		}

		$editor = $this->userManager->get($editorUid);
		if ($editor === null) {
			throw new NotFoundException('The editor of this WOPI token no longer exists');
		}
		if (!$editor->isEnabled()) {
			throw new NotFoundException('The editor of this WOPI token is disabled');
		}
		return $editor;
	}

	/**
	 * @throws NotFoundException
	 */
	private function resolveForUser(Wopi $wopi, ?IUser $editor, Rights $asked): WopiAccess {
		if ($editor === null) {
			// Share-link token from before tokens were bound to their share.
			throw new NotFoundException('WOPI token has neither a user nor a share');
		}

		try {
			$nodes = $this->rootFolder->getUserFolder($editor->getUID())->getById($wopi->getFileid());
		} catch (UserNotFoundException $e) {
			throw new NotFoundException('The editor of this WOPI token has no files', 0, $e);
		}

		// The path the token was issued through, by the same rule as when the file was opened.
		$file = PreferredFileNode::among($nodes);
		if ($file === null) {
			throw new NotFoundException('File not found for WOPI token');
		}

		if (!$this->sharesAllow($file, static fn (IShare $share): bool => $share->canSeeContent())) {
			return new WopiAccess($file, Rights::of(), $editor);
		}

		$rights = Rights::of(WopiRight::Read);
		if ($file->isUpdateable()) {
			$rights = $rights->with(WopiRight::Write);
			if ($asked->has(WopiRight::Rename) && $this->canRenameInPlace($file)) {
				$rights = $rights->with(WopiRight::Rename);
			}
		}
		// The same file can reach a user along several paths; a share on any of them that
		// forbids downloading is enough.
		$canDownload = array_reduce(
			$nodes,
			fn (bool $carry, Node $node): bool => $carry && $this->sharesAllow($node, static fn (IShare $share): bool => $share->canDownload()),
			true,
		);
		if ($canDownload) {
			// WriteRelative needs no write on the file: the copy goes beside it, or to the user's own
			// folder where they can't create files beside it.
			$rights = $rights->with(WopiRight::Download, WopiRight::Print, WopiRight::Copy, WopiRight::Export, WopiRight::WriteRelative);
		}

		return new WopiAccess($file, $rights, $editor);
	}

	/**
	 * A rename in place, as Node::move() allows it, except for the root of a movable mount: a
	 * file shared directly to the user is one, and renaming it would rename only the
	 * recipient's mount point, not the file.
	 */
	private function canRenameInPlace(File $file): bool {
		if ($file->getInternalPath() === '' && $file->getMountPoint() instanceof IMovableMount) {
			return false;
		}

		try {
			$parent = $file->getParent();
		} catch (NotFoundException) {
			return false;
		}
		$parentTakesNewNames = $parent->isCreatable()
			|| ($parent->getInternalPath() === '' && $parent->getMountPoint() instanceof IMovableMount);

		return $parentTakesNewNames && DavUtil::canRename($file, $parent);
	}

	/**
	 * Whether the share a node is reached through, if any, passes $check.
	 *
	 * @param \Closure(IShare): bool $check
	 */
	private function sharesAllow(Node $node, \Closure $check): bool {
		try {
			$storage = $node->getStorage();
		} catch (NotFoundException) {
			return true;
		}
		if (!$storage->instanceOfStorage(ISharedStorage::class)) {
			return true;
		}
		/** @var ISharedStorage $storage */
		return $check($storage->getShare());
	}

	/**
	 * @throws NotFoundException
	 */
	private function resolveThroughShare(Wopi $wopi, ?IUser $editor): WopiAccess {
		try {
			$share = $this->shareManager->getShareByToken((string)$wopi->getShareToken());
		} catch (ShareNotFound) {
			throw new NotFoundException('The share of this WOPI token no longer exists');
		}
		if (!$wopi->wasOpenedWithLinkPassword($share->getPassword())) {
			throw new NotFoundException('The share of this WOPI token has another password now');
		}

		$permissions = $share->getPermissions();
		if (($permissions & Constants::PERMISSION_READ) === 0) {
			throw new NotFoundException('The share of this WOPI token is no longer readable');
		}

		// The share's node carries the owner's permissions; the share's own permissions decide.
		$node = $share->getNode();
		if ($node instanceof Folder) {
			// Scoped to the shared folder: a token can't reach files outside it.
			$node = $node->getFirstNodeById($wopi->getFileid());
		}
		if (!$node instanceof File || $node->getId() !== $wopi->getFileid()) {
			throw new NotFoundException('The share of this WOPI token no longer contains its file');
		}

		if (!$share->canSeeContent()) {
			return new WopiAccess($node, Rights::of(), $editor);
		}

		$rights = Rights::of(WopiRight::Read);
		// Owner-side permissions too: read-only storage or a group folder ACL can forbid what the share allows.
		if (($permissions & Constants::PERMISSION_UPDATE) !== 0 && $node->isUpdateable()) {
			$rights = $rights->with(WopiRight::Write);
		}
		// canDownload() reads the share's download attribute only; a link's "hide download" is its own flag.
		if ($share->canDownload() && !$share->getHideDownload()) {
			$rights = $rights->with(WopiRight::Download, WopiRight::Print, WopiRight::Copy, WopiRight::Export);
		}

		return new WopiAccess($node, $rights, $editor);
	}
}
