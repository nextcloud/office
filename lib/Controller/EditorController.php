<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Controller;

use OCA\Office\AppInfo\Application;
use OCA\Office\Http\AccessTokenReader;
use OCA\Office\Http\EditingOffResponder;
use OCA\Office\Http\EditorPagePolicy;
use OCA\Office\Http\EditWarningResponder;
use OCA\Office\Service\DiscoveryService;
use OCA\Office\Service\EditingAvailability;
use OCA\Office\Service\EditorActionChooser;
use OCA\Office\Service\EditorLaunchSettingsResolver;
use OCA\Office\Service\EditWarning;
use OCA\Office\Service\PreferredFileNode;
use OCA\Office\Service\WopiAddress;
use OCA\Office\Service\WopiTokenIssuer;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\RedirectResponse;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\AppFramework\Services\IInitialState;
use OCP\Files\File;
use OCP\Files\IRootFolder;
use OCP\Files\NotFoundException;
use OCP\Files\NotPermittedException;
use OCP\IConfig;
use OCP\IRequest;
use Psr\Log\LoggerInterface;

final class EditorController extends Controller {
	public function __construct(
		string $appName,
		IRequest $request,
		private IRootFolder $rootFolder,
		private WopiTokenIssuer $tokenIssuer,
		private DiscoveryService $discoveryService,
		private EditorLaunchSettingsResolver $launchSettings,
		private WopiAddress $address,
		private LoggerInterface $logger,
		private IInitialState $initialState,
		private EditingAvailability $availability,
		private EditingOffResponder $editingOff,
		private ?string $userId,
		private EditorActionChooser $actionChooser,
		private IConfig $config,
		private EditWarningResponder $editWarning,
	) {
		parent::__construct($appName, $request);
	}

	/**
	 * Open a file in the WOPI editor.
	 *
	 * Returns an HTML page that embeds the editor in a full-screen iframe.
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[FrontpageRoute(verb: 'GET', url: '/open')]
	public function open(int $fileId, ?string $mode = null): TemplateResponse|JSONResponse|RedirectResponse {
		if (!$this->availability->isActive()) {
			return $this->editingOff->forFile($fileId);
		}

		try {
			$userFolder = $this->rootFolder->getUserFolder((string)$this->userId);

			if (!$userFolder->getFirstNodeById($fileId) instanceof File) {
				return new JSONResponse(['error' => 'File not found'], \OCP\AppFramework\Http::STATUS_NOT_FOUND);
			}

			// The path the session is issued through: its name and permissions are the ones that count. Looked
			// up once, so the warning below is decided on the paths the session is issued from.
			$nodes = $this->tokenIssuer->nodesForUser($fileId);
			$file = PreferredFileNode::among($nodes) ?? throw new NotPermittedException();

			if (!$this->discoveryService->ensureAvailable()) {
				return new JSONResponse(['error' => 'Editor server unavailable'], \OCP\AppFramework\Http::STATUS_SERVICE_UNAVAILABLE);
			}

			$extension = pathinfo($file->getName(), PATHINFO_EXTENSION);
			// Whether the editor opens this type at all: the action is chosen once the session is issued.
			$urlsrcs = $this->discoveryService->getUrlSrcs($extension);
			if (!EditorActionChooser::opens($urlsrcs)) {
				return new JSONResponse(
					['error' => 'File type not supported by the editor'],
					\OCP\AppFramework\Http::STATUS_UNSUPPORTED_MEDIA_TYPE
				);
			}

			$warning = $this->editWarning->ifDue($file->getName(), $urlsrcs, $file->isUpdateable(), $mode);
			if ($warning !== null) {
				return $warning;
			}

			$issued = $this->tokenIssuer->forUser($fileId, EditWarning::asksForReadOnly($mode), $nodes);
			$urlsrc = $this->actionChooser->choose($urlsrcs, $issued->session->ceiling());

			$wopiSrc = $this->address->url($fileId);

			$editorUrl = $this->discoveryService->buildEditorUrl($urlsrc, $wopiSrc, $issued->token(), $this->launchSettings->forCurrentRequest());
			$policy = EditorPagePolicy::forEditorUrl($editorUrl);

		} catch (NotFoundException|NotPermittedException $e) {
			$this->logger->warning($e->getMessage(), ['exception' => $e]);
			return new JSONResponse(['error' => 'File not accessible'], \OCP\AppFramework\Http::STATUS_FORBIDDEN);
		} catch (\Throwable $e) {
			$this->logger->error($e->getMessage(), ['exception' => $e]);
			return new JSONResponse(['error' => 'Internal error'], \OCP\AppFramework\Http::STATUS_INTERNAL_SERVER_ERROR);
		}

		$this->initialState->provideInitialState('editor', [
			'editorUrl' => $editorUrl,
			// WOPI access_token_ttl: absolute expiry in milliseconds since the epoch.
			'accessTokenTtl' => $issued->session->getExpiry() * 1000,
			// The header the editor sends the token in instead of WOPI URLs, or null for URL tokens.
			'accessTokenHeader' => $this->discoveryService->supportsAccessHeader() ? AccessTokenReader::HEADER : null,
			'fileName' => $file->getName(),
			// The page's base layout puts no user in its head, so the page can't tell from core whether anyone
			// is logged in. auto_logout goes with it as stored, for the page to read the way core does.
			'loggedIn' => $this->userId !== null,
			'autoLogout' => $this->config->getSystemValue('auto_logout', false),
		]);
		$response = new TemplateResponse(Application::APP_ID, 'editor', [], 'base');
		$response->setContentSecurityPolicy($policy);
		return $response;
	}
}
