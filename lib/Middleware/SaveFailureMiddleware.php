<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Middleware;

use OCA\Office\Controller\WopiController;
use OCA\Office\Service\SaveFailure;
use OCA\Office\Service\SaveFailureLog;
use OCA\Office\Service\WopiProofOutcome;
use OCA\Office\Service\WopiRequestProof;
use OCA\Office\Service\WopiTokenLookup;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Response;
use OCP\AppFramework\Middleware;
use OCP\IRequest;

/**
 * Records a refused save for the admin overview. Watches the final answer to a save, whichever
 * layer gave it (the gate refuses expired tokens, lost rights and deleted files; the endpoint
 * refuses lock mismatches and broken bodies), and changes nothing about it.
 *
 * Only a request carrying a token this server issued is recorded, so callers without one can't
 * fill the overview. When the editor signs its requests, the request must also be signed, or be
 * refused for its signature (itself worth an admin's look): a token alone, as a share guest can
 * copy it out of the browser, doesn't write the record. 501 is not a refused save but an
 * operation office doesn't offer.
 */
final class SaveFailureMiddleware extends Middleware {
	public function __construct(
		private IRequest $request,
		private WopiTokenLookup $tokenLookup,
		private SaveFailureLog $log,
		private WopiRequestProof $requestProof,
	) {
	}

	#[\Override]
	public function afterController($controller, $methodName, Response $response): Response {
		if (!$controller instanceof WopiController) {
			return $response;
		}
		$status = $response->getStatus();
		if ($status < 400 || $status === Http::STATUS_NOT_IMPLEMENTED) {
			return $response;
		}
		$operation = $this->saveOperation($methodName);
		if ($operation !== null && $this->fromTheEditor() && $this->tokenLookup->foundIssuedToken()) {
			$this->log->record($operation, $status);
		}
		return $response;
	}

	private function fromTheEditor(): bool {
		return in_array($this->requestProof->outcome(), [WopiProofOutcome::NoKeys, WopiProofOutcome::Verified, WopiProofOutcome::Refused], true);
	}

	/**
	 * @return SaveFailure::PUT_FILE|SaveFailure::PUT_RELATIVE_FILE|null
	 */
	private function saveOperation(string $methodName): ?string {
		return match (true) {
			$methodName === 'putFile' => SaveFailure::PUT_FILE,
			// PutRelativeFile (Save As, convert and edit) arrives as an override of the file
			// endpoint, so it is recorded here once office answers it.
			$methodName === 'executeOperation' && $this->request->getHeader('X-WOPI-Override') === 'PUT_RELATIVE' => SaveFailure::PUT_RELATIVE_FILE,
			default => null,
		};
	}
}
