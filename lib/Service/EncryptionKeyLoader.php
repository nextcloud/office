<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Service;

use OCP\Files\File;
use OCP\IUserSession;
use OCP\Lock\LockedException;
use Psr\Log\LoggerInterface;

/**
 * Loads the server-side encryption key before a file is overwritten, by opening the file for
 * reading.
 *
 * The server loads the master key at login, or when a file is opened. A WOPI request has a user but
 * no login, so an overwrite that opens nothing first fails in the versions app, which copies the old
 * content before the write and finds no key (seen with primary object storage). The server loads
 * the key while running its key check, whose result it caches for up to 24 hours, so a save only
 * gets past this when it runs the check: the first request after a restart of the web server, or
 * after that cache expires.
 * This class can go once the server loads the key there itself, see
 * https://github.com/nextcloud/server/issues/68546.
 */
final class EncryptionKeyLoader {
	public function __construct(
		private IUserSession $userSession,
		private LoggerInterface $logger,
	) {
	}

	/**
	 * Only a lock stops the save here. After any other failure the write runs, and reports the
	 * missing key if it needed it.
	 *
	 * @throws LockedException
	 */
	public function beforeOverwrite(File $file): void {
		// With no acting user, as for a share link, the server reads the master key itself. The
		// file's own flag, not whether encryption is enabled: files stay encrypted after
		// `occ encryption:disable`, and need the key all the same.
		if (!$this->userSession->isLoggedIn() || !$file->isEncrypted()) {
			return;
		}

		try {
			$handle = $file->fopen('rb');
			if (is_resource($handle)) {
				fclose($handle);
			} else {
				$this->logger->warning('Could not open file {fileId} to load its encryption key', ['fileId' => $file->getId()]);
			}
		} catch (LockedException $e) {
			throw $e;
		} catch (\Throwable $e) {
			$this->logger->warning('Could not open file {fileId} to load its encryption key', ['fileId' => $file->getId(), 'error' => ErrorKind::of($e)]);
		}
	}
}
