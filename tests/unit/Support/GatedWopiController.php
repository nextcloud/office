<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Tests\Unit\Support;

use OCA\Office\Controller\WopiController;
use OCA\Office\Middleware\WopiGateMiddleware;
use OCP\AppFramework\Http\Response;

/**
 * Calls a WopiController action the way the framework does: the gate's beforeController first, the
 * action only once the gate has let the request through, and the gate's afterException for a refusal
 * from either.
 *
 * @method Response checkFileInfo(int $fileId)
 * @method Response getFile(int $fileId)
 * @method Response putFile(int $fileId)
 * @method Response executeOperation(int $fileId)
 */
final class GatedWopiController {
	/**
	 * @param \Closure(string): void $setRouteFileId sets the request's fileId route parameter
	 */
	public function __construct(
		private WopiGateMiddleware $gate,
		private WopiController $controller,
		private \Closure $setRouteFileId,
	) {
	}

	/**
	 * @param array{0: int} $args
	 */
	public function __call(string $method, array $args): Response {
		($this->setRouteFileId)((string)$args[0]);
		try {
			$this->gate->beforeController($this->controller, $method);
			return $this->controller->$method(...$args);
		} catch (\Exception $e) {
			return $this->gate->afterException($this->controller, $method, $e);
		}
	}
}
