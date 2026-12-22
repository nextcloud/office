<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\OfficeValidator\Middleware;

use OCA\Office\Controller\WopiController;
use OCA\Office\Db\WopiLockMapper;
use OCA\Office\Service\WopiSessionAccess;
use OCA\Office\Service\WopiTokenLookup;
use OCA\Office\Wopi\Rights;
use OCA\Office\Wopi\WopiRight;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\Response;
use OCP\AppFramework\Middleware;
use OCP\IRequest;

/**
 * DeleteFile for Microsoft's WOPI validator only: its PutRelativeFile and RenameFile groups need
 * it, to set up cases and to clean up. Office doesn't offer it, so nothing this class does says
 * anything about office.
 */
final class DeleteFileStandIn extends Middleware {
	public function __construct(
		private IRequest $request,
		private WopiTokenLookup $tokenLookup,
		private WopiSessionAccess $sessionAccess,
		private WopiLockMapper $lockMapper,
	) {
	}

	#[\Override]
	public function afterController($controller, $methodName, Response $response): Response {
		if (!$controller instanceof WopiController) {
			return $response;
		}

		if ($methodName === 'checkFileInfo' && $response instanceof JSONResponse && $response->getStatus() === Http::STATUS_OK) {
			$response->setData(['SupportsDeleteFile' => true] + $response->getData());
			return $response;
		}

		// Office answers 501 to an operation it doesn't know only once the request's proof,
		// token and file have passed.
		if ($response->getStatus() !== Http::STATUS_NOT_IMPLEMENTED || $this->request->getHeader('X-WOPI-Override') !== 'DELETE') {
			return $response;
		}

		return $this->delete();
	}

	private function delete(): Response {
		$access = $this->sessionAccess->now($this->tokenLookup->find(), Rights::of(WopiRight::Write));
		if (!$access->rights->has(WopiRight::Write)) {
			return new JSONResponse([], Http::STATUS_FORBIDDEN);
		}

		$lock = $this->lockMapper->findByFileId($access->file->getId());
		$held = $lock !== null && !$lock->isExpired() ? $lock->getLockId() : '';
		if ($this->request->getHeader('X-WOPI-Lock') !== $held) {
			$response = new JSONResponse([], Http::STATUS_CONFLICT);
			$response->addHeader('X-WOPI-Lock', $held);
			return $response;
		}

		$access->file->delete();
		return new JSONResponse([]);
	}
}
