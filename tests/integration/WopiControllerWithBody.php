<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Tests\Integration;

use OCA\Office\Controller\WopiController;
use OCP\IRequest;

/** The controller answering $request in the test's own process, where php://input is empty. */
final class WopiControllerWithBody extends WopiController {
	/** @var \Closure(): string */
	private \Closure $body;

	/** @param \Closure(): string $body gives the body when the controller starts to read it */
	public function receive(IRequest $request, \Closure $body): void {
		$this->request = $request;
		$this->body = $body;
	}

	#[\Override]
	protected function openRequestBody() {
		$stream = fopen('php://temp', 'r+b');
		fwrite($stream, ($this->body)());
		rewind($stream);
		return $stream;
	}
}
