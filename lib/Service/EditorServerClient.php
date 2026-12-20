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
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\UriInterface;
use Psr\Log\LoggerInterface;

/**
 * Fetches a capped document from the configured editor server. The one place the
 * connection options are set: timeouts, certificate verification, local addresses, the
 * size limit and which redirects are followed.
 */
final class EditorServerClient {
	/** @psalm-suppress PossiblyUnusedMethod Constructed by the DI container */
	public function __construct(
		private IClientService $clientService,
		private IAppConfig $appConfig,
		private LoggerInterface $logger,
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
		$response = $client->get($editorUrl . $path, $this->requestOptions($editorUrl, $maxBytes));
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

	private function requestOptions(string $editorUrl, int $maxBytes): array {
		$options = [
			'connect_timeout' => 5,
			'timeout' => 15,
			// The received body as a resource, so fetch() reads at most $maxBytes of it.
			'stream' => true,
			'nextcloud' => [
				'allow_local_address' => true,
				// Counted after decompression, and the transfer stops once it is passed: a small
				// compressed answer can't fill the disk with what it inflates to.
				'max_body_size' => $maxBytes,
			],
			// Counted on the wire, before decompression: an answer that inflates to almost nothing
			// (empty deflate blocks) would otherwise stream on until the timeout. Compression only
			// adds a few bytes of framing to an answer it can't shrink, so the same cap refuses a
			// real answer only within those bytes of it.
			'progress' => static function (int $downloadTotal, int $downloaded) use ($maxBytes): void {
				if ($downloadTotal > $maxBytes || $downloaded > $maxBytes) {
					throw new \LengthException("The answer is larger than $maxBytes bytes on the wire");
				}
			},
			// Nextcloud checks where a redirect leads only for requests that may not reach local
			// addresses, and the editor server often is one; so this checks it instead.
			'allow_redirects' => [
				'max' => 3,
				'strict' => true,
				'protocols' => ['http', 'https'],
				'on_redirect' => function (RequestInterface $request, ResponseInterface $response, UriInterface $target) use ($editorUrl): void {
					if (!self::staysWithEditor($editorUrl, $target) || self::dropsHttps($request->getUri(), $target)) {
						$this->logger->warning('Refused a redirect from the editor server to {host}', ['host' => $target->getHost()]);
						throw new \RuntimeException('The editor server redirected to another server');
					}
				},
			],
		];

		if ($this->appConfig->getValueString(Application::APP_ID, 'disable_certificate_verification') === 'yes') {
			$options['verify'] = false;
		}

		return $options;
	}

	/**
	 * Whether a redirect target is still the configured editor server: the same host and port,
	 * with the same scheme or upgraded from http to https. With that upgrade the port may change
	 * from 80 to 443. Never a downgrade, never another host or port.
	 */
	private static function staysWithEditor(string $editorUrl, UriInterface $target): bool {
		$editor = parse_url($editorUrl);
		if (!is_array($editor) || !isset($editor['scheme'], $editor['host'])) {
			return false;
		}
		$editorScheme = strtolower($editor['scheme']);
		$editorPort = $editor['port'] ?? self::defaultPort($editorScheme);
		$targetScheme = strtolower($target->getScheme());
		$targetPort = $target->getPort() ?? self::defaultPort($targetScheme);

		if (strtolower($target->getHost()) !== strtolower($editor['host'])) {
			return false;
		}
		if ($targetScheme === $editorScheme) {
			return $targetPort === $editorPort;
		}
		return $editorScheme === 'http' && $targetScheme === 'https'
			&& ($targetPort === $editorPort || ($editorPort === 80 && $targetPort === 443));
	}

	/**
	 * Whether a hop goes from https back to http. Each hop is checked against the configured
	 * editor, which allows http when the editor is configured with http; this also keeps a chain
	 * from dropping https once an earlier hop reached it.
	 */
	private static function dropsHttps(UriInterface $from, UriInterface $target): bool {
		return strtolower($from->getScheme()) === 'https' && strtolower($target->getScheme()) !== 'https';
	}

	private static function defaultPort(string $scheme): ?int {
		return match ($scheme) {
			'http' => 80,
			'https' => 443,
			default => null,
		};
	}
}
