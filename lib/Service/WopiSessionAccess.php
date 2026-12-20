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
		private WopiUserScope $userScope,
		private WopiAccessResolver $accessResolver,
	) {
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

		return new WopiAccess($access->file, $access->rights->intersect($this->ceiling($wopi)), $access->editor);
	}

	/**
	 * A token never allows more than it was issued with. Until tokens store their own ceiling,
	 * the rights recorded at issue are the ceiling.
	 */
	private function ceiling(Wopi $wopi): Rights {
		$ceiling = Rights::all();
		if (!$wopi->getCanwrite()) {
			$ceiling = $ceiling->without(WopiRight::Write, WopiRight::Rename);
		}
		if ($wopi->getHideDownload()) {
			$ceiling = $ceiling->without(WopiRight::Download, WopiRight::Print, WopiRight::Copy, WopiRight::Export);
		}
		return $ceiling;
	}
}
