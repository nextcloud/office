<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Service;

use OCA\Office\Wopi\Rights;
use OCA\Office\Wopi\WopiRight;
use OCP\IRequest;

/**
 * Which of the editor's discovery actions a session opens: view for a session that can't write,
 * the mobile editor on a phone.
 */
final class EditorActionChooser {
	// Core names the Nextcloud apps but no phone browsers. A phone's Android browser says
	// "Mobile" where a tablet's doesn't; iPadOS says it is macOS, so tablets get the desktop editor.
	private const array PHONES = [
		IRequest::USER_AGENT_CLIENT_ANDROID,
		IRequest::USER_AGENT_CLIENT_IOS,
		'/\bAndroid\b.*\bMobile\b/',
		'/\b(?:iPhone|iPod)\b/',
	];

	/** @psalm-suppress PossiblyUnusedMethod Constructed by the DI container */
	public function __construct(
		private IRequest $request,
		private DiscoveryService $discoveryService,
	) {
	}

	/**
	 * The urlsrc of the first action discovery offers for the extension, in the order that fits
	 * the session. Each order ends with the other mode, so a session gets an editor whenever
	 * discovery offers one: an editor opened for edit without write falls back to view itself.
	 *
	 * @param Rights $rights what the session was issued with
	 */
	public function urlSrc(string $extension, Rights $rights): ?string {
		$phone = $this->request->isUserAgent(self::PHONES);
		$actions = match ([$rights->has(WopiRight::Write), $phone]) {
			[true, false] => ['edit', 'view'],
			[false, false] => ['view', 'edit'],
			[true, true] => ['mobileEdit', 'edit', 'mobileView', 'view'],
			[false, true] => ['mobileView', 'view', 'mobileEdit', 'edit'],
		};
		foreach ($actions as $action) {
			$urlsrc = $this->discoveryService->getUrlSrc($extension, $action);
			if ($urlsrc !== null) {
				return $urlsrc;
			}
		}
		return null;
	}
}
