<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Service;

use OCA\Office\AppInfo\Application;
use OCP\Http\Client\IClientService;
use OCP\IAppConfig;

/**
 * Fetches a capped document from the configured editor server. The one place the
 * connection options are set: timeouts, certificate verification and local addresses.
 */
final class EditorServerClient {
	/** @psalm-suppress PossiblyUnusedMethod Constructed by the DI container */
	public function __construct(
		private IClientService $clientService,
		private IAppConfig $appConfig,
	) {
	}

	/**
	 * @param string $editorUrl the configured editor server URL, without a trailing slash
	 * @param string $path the document's path on the editor server, e.g. '/hosting/discovery'
	 * @param int $maxBytes the largest answer accepted
	 * @throws \Exception if the request fails or the answer is larger than $maxBytes
	 */
	public function fetch(string $editorUrl, string $path, int $maxBytes): string {
		$client = $this->clientService->newClient();
		$response = $client->get($editorUrl . $path, $this->requestOptions($path, $maxBytes));
		$body = $response->getBody();
		if (!is_resource($body)) {
			throw new \UnexpectedValueException("The answer from $path is not a stream");
		}
		try {
			$document = stream_get_contents($body, $maxBytes + 1);
		} finally {
			fclose($body);
		}
		if ($document === false || strlen($document) > $maxBytes) {
			throw new \LengthException("The answer from $path is larger than $maxBytes bytes");
		}
		return $document;
	}

	private function requestOptions(string $path, int $maxBytes): array {
		$options = [
			'connect_timeout' => 5,
			'timeout' => 15,
			// Nextcloud's client receives the whole body into php://temp, `stream` or not; this
			// stops the transfer once it is too large. It counts the bytes on the wire, so a
			// compressed answer is capped again when fetch() reads it.
			'progress' => static function (int $downloadTotal, int $downloaded) use ($path, $maxBytes): void {
				if ($downloadTotal > $maxBytes || $downloaded > $maxBytes) {
					throw new \LengthException("The answer from $path is larger than $maxBytes bytes");
				}
			},
			// The received body as a resource, so fetch() reads at most $maxBytes of it.
			'stream' => true,
			'nextcloud' => ['allow_local_address' => true],
		];

		if ($this->appConfig->getValueString(Application::APP_ID, 'disable_certificate_verification') === 'yes') {
			$options['verify'] = false;
		}

		return $options;
	}
}
