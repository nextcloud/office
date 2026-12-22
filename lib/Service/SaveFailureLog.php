<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Service;

use OCA\Office\AppInfo\Application;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IAppConfig;

/**
 * The last save from the editor that office refused, kept in app config for the setup check.
 * Editors such as Euro-Office tell nobody when a save is refused, so this is where an admin
 * learns of it. Only the operation, the status and the time are kept: no file, path or user.
 */
final class SaveFailureLog {
	// Not lazy: a few dozen bytes, and the WOPI request that records a failure then reads and
	// writes it without loading every app's lazy values.
	private const string CONFIG = 'last_save_failure';
	// No failure is written within this time of the last one, whatever its status: a session can
	// make its saves fail with one status or another, and every app config write makes each web
	// server reload app config. An outage, or a session doing that, costs one write a minute.
	private const int REWRITE_AFTER = 60;

	/** @psalm-suppress PossiblyUnusedMethod Constructed by the DI container */
	public function __construct(
		private IAppConfig $appConfig,
		private ITimeFactory $timeFactory,
	) {
	}

	/**
	 * Remember a refused save as the last one, unless one was recorded within the last minute.
	 * Never throws: recording must not change the answer the editor gets.
	 *
	 * @param SaveFailure::PUT_FILE|SaveFailure::PUT_RELATIVE_FILE $operation
	 */
	public function record(string $operation, int $status): void {
		try {
			$now = $this->timeFactory->getTime();
			$last = $this->last();
			if ($last !== null && $last->at > $now - self::REWRITE_AFTER && $last->at <= $now) {
				return;
			}
			$this->appConfig->setValueArray(Application::APP_ID, self::CONFIG, (new SaveFailure($operation, $status, $now))->toArray());
		} catch (\Throwable) {
			// Nothing to do: the save's own answer stands, and a log line here would carry the
			// request URL with its access token.
		}
	}

	public function last(): ?SaveFailure {
		return SaveFailure::fromArray($this->appConfig->getValueArray(Application::APP_ID, self::CONFIG));
	}
}
