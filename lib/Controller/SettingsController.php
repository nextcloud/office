<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Controller;

use OCA\Office\AppInfo\Application;
use OCA\Office\Exception\InvalidEditorSettingException;
use OCA\Office\Service\EditorSettingsWriter;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\DataResponse;
use OCP\IAppConfig;
use OCP\IRequest;

class SettingsController extends Controller {
	public function __construct(
		string $appName,
		IRequest $request,
		private IAppConfig $appConfig,
		private EditorSettingsWriter $settingsWriter,
	) {
		parent::__construct($appName, $request);
	}

	/**
	 * Return the current admin settings.
	 *
	 * Both routes are admin-only (no #[NoAdminRequired]): the URLs set here decide which
	 * server Nextcloud sends requests to and trusts as the editor.
	 */
	#[NoCSRFRequired]
	#[FrontpageRoute(verb: 'GET', url: '/settings/admin')]
	public function getAdmin(): DataResponse {
		return new DataResponse([
			'wopi_url' => $this->appConfig->getValueString(Application::APP_ID, 'wopi_url', ''),
			'public_wopi_url' => $this->appConfig->getValueString(Application::APP_ID, 'public_wopi_url', ''),
			'callback_url' => $this->appConfig->getValueString(Application::APP_ID, 'callback_url', ''),
			'disable_certificate_verification' => $this->appConfig->getValueString(Application::APP_ID, 'disable_certificate_verification', 'no'),
		]);
	}

	/**
	 * Persist admin settings.
	 */
	#[FrontpageRoute(verb: 'POST', url: '/settings/admin')]
	public function setAdmin(string $wopi_url, string $public_wopi_url = '', string $callback_url = '', string $disable_certificate_verification = 'no'): DataResponse {
		try {
			// The admin saw what they saved, so an editor that stopped signing is accepted, as before.
			$reached = $this->settingsWriter->save($wopi_url, $public_wopi_url, $callback_url, $disable_certificate_verification === 'yes', acceptUnsigned: true);
		} catch (InvalidEditorSettingException $e) {
			return new DataResponse(['error' => $e->getMessage()], Http::STATUS_BAD_REQUEST);
		}
		if (!$reached) {
			$wopiUrl = EditorSettingsWriter::normalise($wopi_url);
			return new DataResponse([
				'error' => "Settings saved, but the editor server's discovery could not be read from $wopiUrl/hosting/discovery. The Nextcloud log has the details.",
			], Http::STATUS_BAD_GATEWAY);
		}

		return new DataResponse([]);
	}
}
