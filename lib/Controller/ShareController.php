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
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\AnonRateLimit;
use OCP\AppFramework\Http\Attribute\BruteForceProtection;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\PublicPage;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\RedirectResponse;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\AppFramework\PublicShareController;
use OCP\AppFramework\Services\IInitialState;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\Node;
use OCP\Files\NotFoundException;
use OCP\Files\NotPermittedException;
use OCP\IConfig;
use OCP\IRequest;
use OCP\ISession;
use OCP\IURLGenerator;
use OCP\IUserSession;
use OCP\Share\Exceptions\ShareNotFound;
use OCP\Share\IManager as IShareManager;
use OCP\Share\IShare;
use Psr\Log\LoggerInterface;

final class ShareController extends Controller {
	public function __construct(
		string $appName,
		IRequest $request,
		private IShareManager $shareManager,
		private ISession $session,
		private IUserSession $userSession,
		private WopiTokenIssuer $tokenIssuer,
		private DiscoveryService $discoveryService,
		private EditorLaunchSettingsResolver $launchSettings,
		private IURLGenerator $urlGenerator,
		private WopiAddress $address,
		private LoggerInterface $logger,
		private IInitialState $initialState,
		private EditorActionChooser $actionChooser,
		private IConfig $config,
		private EditingAvailability $availability,
		private EditingOffResponder $editingOff,
		private EditWarningResponder $editWarning,
	) {
		parent::__construct($appName, $request);
	}

	/**
	 * Open a file in the WOPI editor via a public share link.
	 *
	 * For folder shares, pass either $fileId or $path to identify the target file
	 * within the shared folder.
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[PublicPage]
	// Every successful call stores a 10 h WOPI token, and the route takes a guessable-length
	// share token: limit anonymous callers and throttle guessing like core's share pages do.
	#[AnonRateLimit(limit: 30, period: 60)]
	#[BruteForceProtection(action: 'officeOpenShare')]
	#[FrontpageRoute(verb: 'GET', url: '/open/share/{shareToken}')]
	public function openShare(
		string $shareToken,
		?int $fileId = null,
		?string $path = null,
		?string $guestName = null,
		?string $mode = null,
	): TemplateResponse|JSONResponse|RedirectResponse {
		// Before the share is looked up: says nothing about the token, issues no session.
		if (!$this->availability->isActive()) {
			return $this->editingOff->forShare($shareToken);
		}

		try {
			$share = $this->shareManager->getShareByToken($shareToken);
		} catch (ShareNotFound $e) {
			$this->logger->debug('Share token not found: ' . $e->getMessage());
			$response = new JSONResponse(['error' => 'Share not found'], Http::STATUS_NOT_FOUND);
			$response->throttle(['action' => 'officeOpenShare']);
			return $response;
		}

		// getPassword() is null, not '', for a share with no password; both mean "no password".
		$passwordHash = $share->getPassword();
		$passwordPending = $passwordHash !== null && $passwordHash !== ''
			&& !$this->enteredCurrentLinkPassword($shareToken, $passwordHash);

		// Logged-in users who can reach the file through their own folder skip the password below;
		// everyone whose only access is this link has to pass it.
		if ($passwordPending && !$this->userSession->isLoggedIn()) {
			return $this->passwordChallenge($shareToken);
		}

		// Below, a logged-in user may still be pending the password: until it's entered, every
		// failure leads to the challenge, so probing ?path= or ?fileId= reveals nothing.
		if (($share->getPermissions() & \OCP\Constants::PERMISSION_READ) === 0) {
			return $this->refuse($passwordPending, $shareToken, new JSONResponse(['error' => 'Share is not readable'], Http::STATUS_FORBIDDEN));
		}

		try {
			$file = $this->resolveFile($share, $fileId, $path);
		} catch (NotFoundException $e) {
			return $this->refuse($passwordPending, $shareToken, new JSONResponse(['error' => 'File not found'], Http::STATUS_NOT_FOUND));
		} catch (NotPermittedException $e) {
			return $this->refuse($passwordPending, $shareToken, new JSONResponse(['error' => 'Access denied'], Http::STATUS_FORBIDDEN));
		}

		// A logged-in visitor who has the file too gets a session through their own path, so the name and
		// type that count are that path's: it can differ from the name in the link.
		$user = $this->userSession->getUser();
		try {
			$ownNodes = $user === null ? [] : $this->ownNodes($file->getId());
			$ownFile = PreferredFileNode::among($ownNodes);
		} catch (\Throwable $e) {
			// Not a reason to fall back to the link's access instead of their own.
			$this->logger->error($e->getMessage(), ['exception' => $e]);
			return $this->refuse($passwordPending, $shareToken, new JSONResponse(['error' => 'Internal error'], Http::STATUS_INTERNAL_SERVER_ERROR));
		}
		$opened = $ownFile ?? $file;

		if (!$this->discoveryService->ensureAvailable()) {
			return $this->refuse($passwordPending, $shareToken, new JSONResponse(['error' => 'Editor server unavailable'], Http::STATUS_SERVICE_UNAVAILABLE));
		}

		$extension = pathinfo($opened->getName(), PATHINFO_EXTENSION);
		// Whether the editor opens this type at all: the action is chosen once the session is issued.
		$urlsrcs = $this->discoveryService->getUrlSrcs($extension);
		if (!EditorActionChooser::opens($urlsrcs)) {
			return $this->refuse($passwordPending, $shareToken, new JSONResponse(
				['error' => 'File type not supported by the editor'],
				Http::STATUS_UNSUPPORTED_MEDIA_TYPE,
			));
		}

		$canWrite = (bool)($share->getPermissions() & \OCP\Constants::PERMISSION_UPDATE);
		$ownerUid = $share->getShareOwner();

		try {
			if ($ownFile === null && $passwordPending) {
				return $this->passwordChallenge($shareToken);
			}

			// Whether the session issued below could ever write: a link session goes by the share's permission,
			// whatever the file allows at this moment.
			$mayWrite = $ownFile === null ? $canWrite : $ownFile->isUpdateable();
			$warning = $this->editWarning->ifDue($opened->getName(), $urlsrcs, $mayWrite, $mode);
			if ($warning !== null) {
				return $warning;
			}
			$readOnly = EditWarning::asksForReadOnly($mode);

			if ($ownFile !== null) {
				// Authenticated user visiting a share link: issue a full user token via their
				// own folder. hideDownload is intentionally not applied — the share's download
				// restriction targets unauthenticated third parties, not collaborators with
				// direct NC access.
				$issued = $this->tokenIssuer->forUser($file->getId(), $readOnly, $ownNodes);
			} else {
				// The link is their only access: a guest, or a logged-in visitor under their own
				// name, gets a share-scoped token.
				$hideDownload = $share->getHideDownload();

				// Sanitize guestName: strip control chars, cap at 64 chars, default to 'Guest'.
				// Authenticated user's display name overrides guestName param to prevent spoofing.
				$guestName = trim((string)preg_replace('/[\x00-\x1f\x7f]/u', '', $guestName ?? ''));
				$guestName = mb_substr($guestName, 0, 64);
				$displayName = $user?->getDisplayName() ?? ($guestName !== '' ? $guestName : 'Guest');

				$issued = $this->tokenIssuer->forShareLink(
					fileId: $file->getId(),
					ownerUid: $ownerUid,
					shareToken: $share->getToken(),
					editorUid: $user?->getUID(),
					guestName: $displayName,
					canWrite: $canWrite && !$readOnly,
					hideDownload: $hideDownload,
					sharePassword: $share->getPassword(),
				);
			}

			$wopiSrc = $this->address->url($file->getId());
		} catch (NotPermittedException $e) {
			$this->logger->warning($e->getMessage(), ['exception' => $e]);
			return new JSONResponse(['error' => 'File not accessible'], Http::STATUS_FORBIDDEN);
		} catch (\Throwable $e) {
			$this->logger->error($e->getMessage(), ['exception' => $e]);
			return new JSONResponse(['error' => 'Internal error'], Http::STATUS_INTERNAL_SERVER_ERROR);
		}

		$urlsrc = $this->actionChooser->choose($urlsrcs, $issued->session->ceiling());
		$editorUrl = $this->discoveryService->buildEditorUrl($urlsrc, $wopiSrc, $issued->token(), $this->launchSettings->forCurrentRequest());

		try {
			$policy = EditorPagePolicy::forEditorUrl($editorUrl);
		} catch (\InvalidArgumentException $e) {
			$this->logger->error($e->getMessage(), ['exception' => $e]);
			return new JSONResponse(['error' => 'Internal error'], Http::STATUS_INTERNAL_SERVER_ERROR);
		}

		$this->initialState->provideInitialState('editor', [
			'editorUrl' => $editorUrl,
			// WOPI access_token_ttl: absolute expiry in milliseconds since the epoch.
			'accessTokenTtl' => $issued->session->getExpiry() * 1000,
			// The header the editor sends the token in instead of WOPI URLs, or null for URL tokens.
			'accessTokenHeader' => $this->discoveryService->supportsAccessHeader() ? AccessTokenReader::HEADER : null,
			'fileName' => $opened->getName(),
			// The page's base layout puts no user in its head, so the page can't tell from core whether anyone
			// is logged in. auto_logout goes with it as stored, for the page to read the way core does.
			'loggedIn' => $this->userSession->getUser() !== null,
			'autoLogout' => $this->config->getSystemValue('auto_logout', false),
		]);
		$response = new TemplateResponse(Application::APP_ID, 'editor', [], 'base');
		$response->setContentSecurityPolicy($policy);
		return $response;
	}

	/** @return Node[] the logged-in visitor's own paths to the file, none where the link is their only access */
	private function ownNodes(int $fileId): array {
		try {
			return $this->tokenIssuer->nodesForUser($fileId);
		} catch (NotPermittedException) {
			return [];
		}
	}

	/**
	 * Send the visitor to the share page to enter the password. After authenticating
	 * there, they reopen the file action.
	 */
	private function passwordChallenge(string $shareToken): RedirectResponse {
		return new RedirectResponse($this->urlGenerator->linkToRoute(
			'files_sharing.sharecontroller.showShare',
			['token' => $shareToken],
		));
	}

	/**
	 * Whether this browser entered the link's current password at /s/{token}. NC core records, per link token,
	 * the hash of the password that was entered, so changing the password sends the visitor back to the prompt.
	 * The list of share IDs it also keeps for older callers outlives a password change, so it isn't used here.
	 */
	private function enteredCurrentLinkPassword(string $shareToken, string $passwordHash): bool {
		/** @var mixed $entered */
		$entered = json_decode((string)$this->session->get(PublicShareController::DAV_AUTHENTICATED_FRONTEND), true);
		if (!is_array($entered)) {
			return false;
		}
		/** @var mixed $enteredHash */
		$enteredHash = $entered[$shareToken] ?? null;
		return is_string($enteredHash) && hash_equals($passwordHash, $enteredHash);
	}

	private function refuse(bool $passwordPending, string $shareToken, JSONResponse $error): JSONResponse|RedirectResponse {
		return $passwordPending ? $this->passwordChallenge($shareToken) : $error;
	}

	/**
	 * Resolve the target file from a share.
	 *
	 * For file shares: returns the shared node directly.
	 * For folder shares: resolves by $fileId or $path within the shared folder.
	 * NC throws NotFoundException on path traversal attempts — no extra guard needed.
	 *
	 * @throws NotFoundException
	 * @throws NotPermittedException
	 */
	private function resolveFile(IShare $share, ?int $fileId, ?string $path): File {
		$node = $share->getNode();

		if ($node instanceof File) {
			return $node;
		}

		if (!$node instanceof Folder) {
			throw new NotFoundException('Share points to an unsupported node type');
		}

		if ($path !== null) {
			$resolved = $node->get($path);
		} elseif ($fileId !== null) {
			// getFirstNodeById scoped to $node — cannot escape the shared folder boundary.
			$resolved = $node->getFirstNodeById($fileId);
		} else {
			throw new NotFoundException('Folder share requires fileId or path parameter');
		}

		if (!$resolved instanceof File) {
			throw new NotFoundException('Resolved node is not a file');
		}

		return $resolved;
	}
}
