<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Middleware;

use OCA\Office\Controller\WopiController;
use OCA\Office\Db\Wopi;
use OCA\Office\Exception\ExpiredTokenException;
use OCA\Office\Exception\UnknownTokenException;
use OCA\Office\Exception\WopiRequestRefused;
use OCA\Office\Http\AccessTokenReader;
use OCA\Office\Middleware\Attribute\WopiEndpoint;
use OCA\Office\Middleware\Attribute\WopiOverrideEndpoint;
use OCA\Office\Service\WopiAccessResolver;
use OCA\Office\Service\WopiTokenLookup;
use OCA\Office\Service\WopiUserScope;
use OCA\Office\Wopi\Rights;
use OCA\Office\Wopi\WopiOverride;
use OCA\Office\Wopi\WopiRequestContext;
use OCA\Office\Wopi\WopiRight;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\Response;
use OCP\AppFramework\Middleware;
use OCP\Files\NotFoundException;
use OCP\Files\NotPermittedException;
use OCP\Files\StorageNotAvailableException;
use OCP\IRequest;
use OCP\User\Exceptions\UserNotFoundException;
use Psr\Log\LoggerInterface;

/**
 * One gate for every WOPI endpoint, after the allowlist and the proof check. It finds the
 * token's row, checks it is for the requested file, works out what the request may do from
 * today's permissions, and refuses a request without the right its endpoint needs. The
 * endpoints get the result as a WopiRequestContext and look up no tokens or rights themselves.
 *
 * Fails closed: a WopiController method without an endpoint attribute is refused.
 */
final class WopiGateMiddleware extends Middleware {
	public function __construct(
		private IRequest $request,
		private AccessTokenReader $accessToken,
		private WopiTokenLookup $tokenLookup,
		private WopiUserScope $userScope,
		private WopiAccessResolver $accessResolver,
		private LoggerInterface $logger,
	) {
	}

	#[\Override]
	public function beforeController($controller, $methodName): void {
		if (!$controller instanceof WopiController) {
			return;
		}

		try {
			$context = $this->admit($controller, $methodName);
		} catch (WopiRequestRefused $e) {
			throw $e;
		} catch (\Throwable $e) {
			throw WopiRequestRefused::failed($e);
		}
		$controller->setRequestContext($context);
	}

	/**
	 * @throws WopiRequestRefused
	 */
	private function admit(WopiController $controller, string $methodName): WopiRequestContext {
		$endpoint = $this->endpoint($controller, $methodName);

		if ($this->accessToken->read() === '') {
			throw WopiRequestRefused::unauthorized('No access token');
		}
		try {
			$wopi = $this->tokenLookup->find();
		} catch (UnknownTokenException|ExpiredTokenException $e) {
			throw WopiRequestRefused::unauthorized($e->getMessage());
		}

		// As strings, so a route id the framework would cast to the token's (082, 82abc) doesn't match.
		if ((string)$wopi->getFileid() !== (string)$this->request->getParam('fileId')) {
			throw WopiRequestRefused::notFound('Token issued for another file');
		}

		$override = null;
		if ($endpoint instanceof WopiOverrideEndpoint) {
			$override = WopiOverride::tryFrom($this->request->getHeader('X-WOPI-Override'));
			$required = $override?->requiredRight() ?? WopiRight::Read;
			$asked = Rights::of($required);
		} else {
			$required = $endpoint->requires;
			$asked = Rights::of($required, ...$endpoint->reports);
		}

		try {
			$editor = $this->accessResolver->editor($wopi);
			// Before the file is resolved, so it's resolved as the editor too.
			$this->userScope->actAsEditor($wopi, $editor);
			$access = $this->accessResolver->resolve($wopi, $editor, $asked);
		} catch (NotFoundException|NotPermittedException|UserNotFoundException $e) {
			throw WopiRequestRefused::notFound($e->getMessage(), $e);
		} catch (StorageNotAvailableException $e) {
			throw WopiRequestRefused::unavailable('Storage not available', $e);
		}

		if ($endpoint instanceof WopiOverrideEndpoint && $override === null) {
			throw WopiRequestRefused::notImplemented('Unsupported WOPI operation');
		}

		$rights = $access->rights->intersect($this->ceiling($wopi));
		if (!$rights->has($required)) {
			throw WopiRequestRefused::forbidden('The session lacks the ' . $required->name . ' right');
		}

		return new WopiRequestContext($wopi, $access->file, $rights, $access->editor, $override);
	}

	/**
	 * @throws WopiRequestRefused
	 */
	private function endpoint(WopiController $controller, string $methodName): WopiEndpoint|WopiOverrideEndpoint {
		$method = new \ReflectionMethod($controller, $methodName);
		$attributes = [
			...$method->getAttributes(WopiEndpoint::class),
			...$method->getAttributes(WopiOverrideEndpoint::class),
		];
		if (count($attributes) !== 1) {
			$this->logger->error('WOPI method {method} needs exactly one endpoint attribute; refusing the request', ['method' => $methodName]);
			throw WopiRequestRefused::forbidden('No endpoint attribute');
		}
		return $attributes[0]->newInstance();
	}

	/**
	 * A token never allows more than it was issued with. Until tokens store their own ceiling,
	 * the rights recorded at issue are the ceiling.
	 */
	private function ceiling(Wopi $wopi): Rights {
		$ceiling = Rights::all();
		if (!$wopi->getCanwrite()) {
			$ceiling = $ceiling->without(WopiRight::Write, WopiRight::Rename);
		}
		if ($wopi->getHideDownload()) {
			$ceiling = $ceiling->without(WopiRight::Download, WopiRight::Print, WopiRight::Copy, WopiRight::Export);
		}
		return $ceiling;
	}

	#[\Override]
	public function afterException($controller, $methodName, \Exception $exception): Response {
		if (!$exception instanceof WopiRequestRefused) {
			throw $exception;
		}

		$context = ['fileId' => $this->request->getParam('fileId'), 'status' => $exception->status, 'reason' => $exception->getMessage()];
		if ($exception->status >= 500) {
			$this->logger->error('WOPI request for file {fileId} failed in the gate', $context + ['exception' => $exception->getPrevious()]);
		} else {
			$this->logger->debug('Refused WOPI request for file {fileId} with {status}: {reason}', $context);
		}
		return new JSONResponse([], $exception->status);
	}
}
