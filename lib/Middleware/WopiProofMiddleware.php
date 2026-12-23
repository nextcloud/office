<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Middleware;

use OCA\Office\Controller\WopiController;
use OCA\Office\Exception\ExpiredTokenException;
use OCA\Office\Exception\UnknownEditorException;
use OCA\Office\Exception\UnknownTokenException;
use OCA\Office\Exception\WopiProofException;
use OCA\Office\Http\AccessTokenReader;
use OCA\Office\Service\DiscoveryService;
use OCA\Office\Service\LogThrottle;
use OCA\Office\Service\WopiProofKeys;
use OCA\Office\Service\WopiProofOutcome;
use OCA\Office\Service\WopiProofVerifier;
use OCA\Office\Service\WopiRequestProof;
use OCA\Office\Service\WopiTokenLookup;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\Response;
use OCP\AppFramework\Middleware;
use OCP\IRequest;
use OCP\IURLGenerator;
use Psr\Log\LoggerInterface;

/**
 * WOPI endpoints are public and authorised by the access token alone. When the editor
 * publishes proof keys, also require its signature, so a token copied out of a browser
 * (e.g. on a "hide download" share) can't be used to fetch or overwrite the file directly.
 * Editors that don't sign are let through; the admin page warns about it. While nothing stored is
 * about the configured editor, whether it signs isn't known and every request is refused.
 */
final class WopiProofMiddleware extends Middleware {
	private ?bool $hasValidToken = null;

	public function __construct(
		private IRequest $request,
		private DiscoveryService $discoveryService,
		private WopiProofVerifier $verifier,
		private IURLGenerator $urlGenerator,
		private LoggerInterface $logger,
		private LogThrottle $logThrottle,
		private AccessTokenReader $accessToken,
		private WopiTokenLookup $tokenLookup,
		private WopiRequestProof $requestProof,
	) {
	}

	#[\Override]
	public function beforeController($controller, $methodName): void {
		if (!$controller instanceof WopiController) {
			return;
		}

		$editor = $this->discoveryService->knownEditor();
		if ($editor === null) {
			if (!$this->hasValidToken()) {
				// The gate answers 401.
				$this->requestProof->record(WopiProofOutcome::Unverified);
				return;
			}
			// Rate limited. Rather than waiting for the background job.
			$editor = $this->discoveryService->refreshKnownEditor() ?? $this->refuseUnknownEditor();
		}

		$keys = $editor->proofKeys;
		if ($keys === null && $this->request->getHeader('X-WOPI-Proof') !== '' && $this->hasValidToken()) {
			// The editor may have started signing since the keys were last read.
			$keys = ($this->discoveryService->refreshKnownEditor() ?? $this->refuseUnknownEditor())->proofKeys;
		}
		if ($keys === null) {
			$this->requestProof->record(WopiProofOutcome::NoKeys);
			return;
		}

		$fresh = $this->verifier->isFresh($this->request->getHeader('X-WOPI-TimeStamp'));
		if ($fresh && $this->isSignedWith($keys)) {
			$this->requestProof->record(WopiProofOutcome::Verified);
			return;
		}

		// The gate refuses a missing, unknown or expired token with 401 before anything is read,
		// so the proof only decides for a token it would let through. An unsigned caller can thus
		// tell a live token (500 here) from a dead one (401). That is accepted: tokens can't be
		// guessed, the same split exists whenever the editor publishes no keys, and WOPI asks for
		// 401 for an invalid token.
		if (!$this->hasValidToken()) {
			$this->requestProof->record(WopiProofOutcome::Unverified);
			return;
		}

		$this->requestProof->record(WopiProofOutcome::Refused);
		if (!$fresh) {
			throw new WopiProofException('Missing or expired X-WOPI-TimeStamp');
		}

		// Keys regenerated on the editor (e.g. a recreated container) aren't known yet.
		$current = $this->discoveryService->refreshKnownEditor()?->proofKeys;
		if ($current !== null && $current != $keys && $this->isSignedWith($current)) {
			$this->requestProof->record(WopiProofOutcome::Verified);
			return;
		}

		throw new WopiProofException('Invalid X-WOPI-Proof');
	}

	/**
	 * @throws UnknownEditorException
	 */
	private function refuseUnknownEditor(): never {
		$this->requestProof->record(WopiProofOutcome::Refused);
		throw new UnknownEditorException();
	}

	/**
	 * Whether the request's access token is one this server issued and that hasn't expired.
	 * Only such a request is refused for its proof, and only for one are the proof keys read
	 * again from the editor. Looked up only when needed, so a correctly signed request costs
	 * nothing extra.
	 */
	private function hasValidToken(): bool {
		if ($this->hasValidToken === null) {
			try {
				$this->tokenLookup->find();
				$this->hasValidToken = true;
			} catch (UnknownTokenException|ExpiredTokenException) {
				$this->hasValidToken = false;
			}
		}

		return $this->hasValidToken;
	}

	private function isSignedWith(WopiProofKeys $keys): bool {
		// The editor signs the URL it called: Nextcloud's own absolute URL, or the
		// callback_url form of it when the editor reaches Nextcloud by another address.
		$url = $this->urlGenerator->getAbsoluteURL($this->request->getRequestUri());
		$accessToken = $this->accessToken->read();
		foreach (array_unique([$url, $this->discoveryService->editorReachableUrl($url)]) as $signedUrl) {
			if ($this->verifier->isValid(
				$keys,
				$accessToken,
				$signedUrl,
				$this->request->getHeader('X-WOPI-TimeStamp'),
				$this->request->getHeader('X-WOPI-Proof'),
				$this->request->getHeader('X-WOPI-ProofOld'),
			)) {
				return true;
			}
		}

		return false;
	}

	#[\Override]
	public function afterException($controller, $methodName, \Exception $exception): Response {
		[$status, $throttleKey] = match (true) {
			// WOPI's answer for a failed proof, not 403.
			$exception instanceof WopiProofException => [Http::STATUS_INTERNAL_SERVER_ERROR, 'wopi-proof-rejected'],
			// Try again later: neither editor takes it for a deleted file or an ended session.
			$exception instanceof UnknownEditorException => [Http::STATUS_SERVICE_UNAVAILABLE, 'wopi-editor-unknown'],
			default => throw $exception,
		};

		$context = [
			// The route's fileId is the caller's text; only its number is logged.
			'fileId' => (int)$this->request->getParam('fileId'),
			'reason' => $exception->getMessage(),
			'remoteAddress' => $this->request->getRemoteAddress(),
		];
		if ($this->logThrottle->allows($throttleKey, 300)) {
			$this->logger->warning('Rejected WOPI request for file {fileId} from {remoteAddress}: {reason} (repeats within 5 minutes are logged at debug level)', $context);
		} else {
			$this->logger->debug('Rejected WOPI request for file {fileId} from {remoteAddress}: {reason}', $context);
		}
		return new JSONResponse([], $status);
	}
}
