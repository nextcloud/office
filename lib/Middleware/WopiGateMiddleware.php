<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Middleware;

use OCA\Office\Controller\WopiController;
use OCA\Office\Exception\ExpiredTokenException;
use OCA\Office\Exception\UnknownTokenException;
use OCA\Office\Exception\WopiRequestRefused;
use OCA\Office\Http\AccessTokenReader;
use OCA\Office\Middleware\Attribute\WopiEndpoint;
use OCA\Office\Middleware\Attribute\WopiOverrideEndpoint;
use OCA\Office\Service\EditingAvailability;
use OCA\Office\Service\LogThrottle;
use OCA\Office\Service\WopiSessionAccess;
use OCA\Office\Service\WopiTokenLookup;
use OCA\Office\Wopi\Rights;
use OCA\Office\Wopi\WopiOverride;
use OCA\Office\Wopi\WopiRequestContext;
use OCA\Office\Wopi\WopiRight;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\Response;
use OCP\AppFramework\Middleware;
use OCP\IRequest;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;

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
		private WopiSessionAccess $sessionAccess,
		private LoggerInterface $logger,
		private LogThrottle $logThrottle,
		private EditingAvailability $availability,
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
			throw WopiRequestRefused::anotherFilesToken('Token issued for another file', $wopi->getFileid());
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

		$access = $this->sessionAccess->now($wopi, $asked);
		$rights = $access->rights;
		if (!$this->availability->isActive()) {
			// A session issued before editing went off (a legacy app enabled again) keeps reading,
			// and is told it can't write, so it doesn't save over the app that edits now, nor save
			// a copy beside it.
			$rights = $rights->intersect(Rights::of(...array_filter(
				WopiRight::cases(),
				static fn (WopiRight $right): bool => !in_array($right, [WopiRight::Write, WopiRight::Rename, WopiRight::WriteRelative], true),
			)));
		}

		if ($endpoint instanceof WopiOverrideEndpoint && $override === null) {
			throw WopiRequestRefused::notImplemented('Unsupported WOPI operation');
		}

		if (!$rights->has($required)) {
			// CheckFileInfo reports a missing WriteRelative as UserCanNotWriteRelative, which the spec
			// pairs with 501 for PutRelativeFile.
			if ($required === WopiRight::WriteRelative) {
				throw WopiRequestRefused::notImplemented('The session may not save a copy');
			}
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

	#[\Override]
	public function afterException($controller, $methodName, \Exception $exception): Response {
		if (!$exception instanceof WopiRequestRefused) {
			throw $exception;
		}

		// The route's fileId is the caller's text; only its number is logged.
		$context = ['fileId' => (int)$this->request->getParam('fileId'), 'status' => $exception->status, 'reason' => $exception->getMessage()];
		if ($exception->status >= 500) {
			$context['exception'] = $exception->getPrevious();
		}
		if ($exception->tokenFileId !== null) {
			$context['tokenFileId'] = $exception->tokenFileId;
		}
		// A warning the caller can repeat on every request (an outage under autosave) is one line per file in five
		// minutes, so another file's outage is still a warning. A token sent for another file is counted by the
		// token's own file: the file a request names is the caller's choice, and would make every request a line.
		$about = $exception->tokenFileId ?? $context['fileId'];
		$level = $exception->level === LogLevel::WARNING && !$this->logThrottle->allows('wopi-gate-refused-' . $exception->status . '-' . $about, 300)
			? LogLevel::DEBUG
			: $exception->level;
		$this->logger->log($level, 'Refused WOPI request for file {fileId} with {status}: {reason}', $context);
		return new JSONResponse([], $exception->status);
	}
}
