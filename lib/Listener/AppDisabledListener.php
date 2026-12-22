<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Listener;

use OCA\Office\AppInfo\Application;
use OCA\Office\Service\FilesLockMirror;
use OCP\App\Events\AppDisableEvent;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use Psr\Log\LoggerInterface;

/**
 * Releases this app's Files locks when it is disabled: nothing would release them afterwards, and
 * Files keeps an app's locks until it does. The WOPI lock rows stay, as they would for any other
 * disabled app's data.
 *
 * @template-implements IEventListener<AppDisableEvent>
 */
final class AppDisabledListener implements IEventListener {
	public function __construct(
		private FilesLockMirror $filesLock,
		private LoggerInterface $logger,
	) {
	}

	#[\Override]
	public function handle(Event $event): void {
		if ($event->getAppId() !== Application::APP_ID) {
			return;
		}
		try {
			$this->filesLock->releaseAll();
		} catch (\Throwable $e) {
			// The app is disabled already; this must not make the request that disabled it fail.
			$this->logger->error('Could not release the Files locks of editing sessions', ['exception' => $e]);
		}
	}
}
