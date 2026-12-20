<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Tests\Unit\Support;

use OCA\Office\Db\Wopi;
use OCA\Office\Db\WopiMapper;
use OCA\Office\Wopi\Rights;
use OCA\Office\Wopi\WopiRight;

/**
 * A session row as the issuer stores it, for tests that stand in for the mapper.
 */
final class StoredSession {
	/**
	 * Set what the row says about who opened it and what it may do.
	 * A share token already on the row makes it a link session, opened while the share had no password.
	 */
	public static function issuedWith(Wopi $wopi, bool $canWrite = true, bool $hideDownload = false, string $token = 'tok123'): Wopi {
		$throughLink = $wopi->getShareToken() !== null;
		$wopi->setPrincipal($throughLink ? Wopi::PRINCIPAL_LINK : Wopi::PRINCIPAL_USER);
		$wopi->setLinkPasswordFp($throughLink ? Wopi::linkPasswordFingerprint(null) : null);
		$wopi->setRightsCeiling(self::ceiling($canWrite, $hideDownload)->names());
		$wopi->setTokenHash(WopiMapper::hash($token));
		return $wopi;
	}

	private static function ceiling(bool $canWrite, bool $hideDownload): Rights {
		$ceiling = Rights::all();
		if (!$canWrite) {
			$ceiling = $ceiling->without(WopiRight::Write, WopiRight::Rename);
		}
		if ($hideDownload) {
			$ceiling = $ceiling->without(WopiRight::Download, WopiRight::Print, WopiRight::Copy, WopiRight::Export);
		}
		return $ceiling;
	}
}
