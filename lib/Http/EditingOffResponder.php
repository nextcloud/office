<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Http;

use OCA\Office\Service\EditingAvailability;
use OCA\Office\Service\LegacyAppNames;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\RedirectResponse;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\IGroupManager;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\IUserSession;

/**
 * What an open route answers while editing in Nextcloud Office is off, instead of issuing a token.
 *
 * Users and link visitors are sent where core opens the file with whatever editor is active. Only
 * an admin can act on the reason, so only an admin is shown it, on core's own error page.
 */
final class EditingOffResponder {
	public function __construct(
		private EditingAvailability $availability,
		private LegacyAppNames $names,
		private IUserSession $userSession,
		private IGroupManager $groupManager,
		private IURLGenerator $urlGenerator,
		private IL10N $l10n,
	) {
	}

	public function forFile(int $fileId): TemplateResponse|RedirectResponse {
		$user = $this->userSession->getUser();
		if ($user === null || !$this->groupManager->isAdmin($user->getUID())) {
			return new RedirectResponse($this->urlGenerator->linkToRoute('files.view.showFile', ['fileid' => $fileId]));
		}

		// Core's page prints the message as text, so the way to the file is its address.
		$message = $this->reason() . ' ' . $this->l10n->t('The file in Files: %s', [
			$this->urlGenerator->linkToRouteAbsolute('files.view.showFile', ['fileid' => $fileId]),
		]);
		$response = new TemplateResponse('core', '403', ['message' => $message], TemplateResponse::RENDER_AS_GUEST);
		$response->setStatus(Http::STATUS_FORBIDDEN);
		return $response;
	}

	public function forShare(string $shareToken): RedirectResponse {
		return new RedirectResponse($this->urlGenerator->linkToRoute('files_sharing.sharecontroller.showShare', ['token' => $shareToken]));
	}

	private function reason(): string {
		if (!$this->availability->isConnectionConfigured()) {
			return $this->l10n->t('Editing in Nextcloud Office is off: no editor server is set up. Set one up in Administration settings > Connected accounts > Nextcloud Office.');
		}
		$apps = $this->availability->enabledLegacyApps();
		if ($apps !== [] && !$this->availability->allowsAlongsideLegacyApps()) {
			$ids = $this->names->list($apps);
			if ($this->availability->isActivated()) {
				// Enabled again after the switch: the rollback.
				return $this->l10n->n(
					'Editing in Nextcloud Office is off while the app %s is enabled. Disable it to use Nextcloud Office again.',
					'Editing in Nextcloud Office is off while the apps %s are enabled. Disable them to use Nextcloud Office again.',
					count($apps),
					[$ids],
				);
			}
			return $this->l10n->n(
				'Editing in Nextcloud Office is off while the app %s is enabled. "occ office:switch --confirm" disables it and turns editing on.',
				'Editing in Nextcloud Office is off while the apps %s are enabled. "occ office:switch --confirm" disables them and turns editing on.',
				count($apps),
				[$ids],
			);
		}
		return $this->l10n->t('Editing in Nextcloud Office is off until "occ office:switch --confirm" turns it on.');
	}
}
