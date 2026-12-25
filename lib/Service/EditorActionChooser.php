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
 * the mobile editor on a phone and in the Nextcloud mobile apps.
 */
final class EditorActionChooser {
	// Phones, and the Nextcloud mobile apps on any device, a tablet too: core names the apps but no
	// phone browsers. A phone's Android browser says "Mobile" where a tablet's doesn't, and iPadOS
	// says it is macOS, so tablet browsers get the desktop editor.
	private const array PHONES = [
		IRequest::USER_AGENT_CLIENT_ANDROID,
		IRequest::USER_AGENT_CLIENT_IOS,
		'/\bAndroid\b.*\bMobile\b/',
		'/\b(?:iPhone|iPod)\b/',
	];

	/** @psalm-suppress PossiblyUnusedMethod Constructed by the DI container */
	public function __construct(
		private IRequest $request,
	) {
	}

	/**
	 * Whether the editor opens a file with these actions, for any session: every order below ends
	 * with edit, view and view_comment.
	 *
	 * @param array<string, string> $urlsrcs discovery's urlsrc by action, for the file's extension
	 */
	public static function opens(array $urlsrcs): bool {
		return isset($urlsrcs['edit']) || isset($urlsrcs['view']) || isset($urlsrcs['view_comment']);
	}

	/**
	 * Whether a session that may write edits the file with these actions; a phone takes mobileEdit.
	 *
	 * @param array<string, string> $urlsrcs discovery's urlsrc by action, for the file's extension
	 */
	public static function edits(array $urlsrcs): bool {
		return isset($urlsrcs['edit']) || isset($urlsrcs['mobileEdit']);
	}

	/**
	 * The urlsrc of the first offered action in the order that fits the session. Each order has
	 * both modes, so a session gets an editor whenever discovery offers one: an editor opened for
	 * edit without write falls back to view itself. view_comment comes last in every order, used
	 * only when neither mode is offered: Collabora offers a PDF with nothing else.
	 *
	 * @param array<string, string> $urlsrcs discovery's urlsrc by action, for the file's extension
	 * @param Rights $rights what the session was issued with
	 * @throws \LogicException for actions the editor doesn't open the file with; check opens() first
	 */
	public function choose(array $urlsrcs, Rights $rights): string {
		$phone = $this->request->isUserAgent(self::PHONES);
		$actions = match ([$rights->has(WopiRight::Write), $phone]) {
			[true, false] => ['edit', 'view', 'view_comment'],
			[false, false] => ['view', 'edit', 'view_comment'],
			[true, true] => ['mobileEdit', 'edit', 'mobileView', 'view', 'view_comment'],
			[false, true] => ['mobileView', 'view', 'mobileEdit', 'edit', 'view_comment'],
		};
		foreach ($actions as $action) {
			if (isset($urlsrcs[$action])) {
				return $urlsrcs[$action];
			}
		}
		throw new \LogicException('The editor offers neither edit, view nor view_comment for this file');
	}
}
