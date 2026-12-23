<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Service;

use OCA\Office\Db\Wopi;
use OCA\Office\Exception\WopiRequestRefused;
use OCA\Office\Wopi\Rights;
use OCA\Office\Wopi\WopiRight;
use OCP\Files\ISetupManager;
use OCP\Files\NotFoundException;
use OCP\Files\NotPermittedException;
use OCP\Files\StorageNotAvailableException;
use OCP\User\Exceptions\UserNotFoundException;

/**
 * What a WOPI session may do right now: its editor checked, the request acting as them, its
 * file resolved, and its rights from today's permissions within what the token was issued
 * with. The gate asks before every endpoint; an endpoint that works for a while before it
 * acts, as PutFile does while the body arrives, asks again just before it acts.
 */
final class WopiSessionAccess {
	public function __construct(
		private EditingAvailability $availability,
		private WopiUserScope $userScope,
		private WopiAccessResolver $accessResolver,
		private ISetupManager $setupManager,
	) {
	}

	/**
	 * now(), for a request that has waited or is about to write: core keeps the shares and paths it
	 * read for the whole request, and this makes it read them again. The rest is still as the request
	 * first saw it: whether an account is enabled, who is in the group of a team folder and what its
	 * advanced permissions allow, a user's quota, server settings such as share links or editing being
	 * off, and the session's own token.
	 *
	 * @throws WopiRequestRefused as now()
	 */
	public function reread(Wopi $wopi, Rights $asked): WopiAccess {
		$this->setupManager->tearDown();
		return $this->now($wopi, $asked);
	}

	/**
	 * Rights not in $asked are left out of the result.
	 *
	 * @throws WopiRequestRefused if the file, share or editor is gone, or the storage is unavailable
	 */
	public function now(Wopi $wopi, Rights $asked): WopiAccess {
		try {
			$editor = $this->accessResolver->editor($wopi);
			// Before the file is resolved, so it's resolved as the editor too.
			$this->userScope->actAsEditor($wopi, $editor);
			$access = $this->accessResolver->resolve($wopi, $editor, $asked);
		} catch (NotFoundException|NotPermittedException|UserNotFoundException $e) {
			throw WopiRequestRefused::notFound($e->getMessage(), $e);
		} catch (StorageNotAvailableException $e) {
			throw WopiRequestRefused::unavailable('Storage not available', $e);
		}

		$rights = $access->rights->intersect($wopi->ceiling());
		if ($this->availability->isActive()) {
			return new WopiAccess($access->file, $rights, $access->editor);
		}
		return new WopiAccess($access->file, self::whileEditingIsOff($rights), $access->editor, $rights);
	}

	/**
	 * A session issued before editing went off (a legacy app enabled again) keeps reading, and is
	 * told it can't write, so it doesn't save over the app that edits now, nor save a copy beside
	 * it. Here rather than in the gate, so that every caller applies the same rule (within a
	 * request the answer doesn't change: see EditingAvailability).
	 */
	private static function whileEditingIsOff(Rights $rights): Rights {
		return $rights->intersect(Rights::of(...array_filter(
			WopiRight::cases(),
			static fn (WopiRight $right): bool => !in_array($right, [WopiRight::Write, WopiRight::Rename, WopiRight::WriteRelative], true),
		)));
	}
}
