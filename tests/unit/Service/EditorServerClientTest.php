<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Tests\Unit\Service;

use OCA\Office\Service\EditorServerClient;
use OCP\Http\Client\IClient;
use OCP\Http\Client\IClientService;
use OCP\Http\Client\IResponse;
use OCP\IAppConfig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\UriInterface;
use Psr\Log\LoggerInterface;

/**
 * The request options EditorServerClient hands Nextcloud's HTTP client, and the redirect rule
 * it enforces through them. That the client applies them is the integration tests' subject.
 */
final class EditorServerClientTest extends TestCase {
	private LoggerInterface&MockObject $logger;

	/** @return array<string, mixed> the options of one fetch from $editorUrl */
	private function options(string $editorUrl = 'http://eo.example.com', int $maxBytes = 1024): array {
		$captured = [];
		$body = fopen('php://memory', 'r+');
		fwrite($body, '<wopi-discovery/>');
		rewind($body);
		$response = $this->createMock(IResponse::class);
		$response->method('getBody')->willReturn($body);
		$client = $this->createMock(IClient::class);
		$client->method('get')->willReturnCallback(static function (string $uri, array $options) use (&$captured, $response): IResponse {
			$captured = $options;
			return $response;
		});
		$clientService = $this->createMock(IClientService::class);
		$clientService->method('newClient')->willReturn($client);
		$this->logger = $this->createMock(LoggerInterface::class);

		(new EditorServerClient($clientService, $this->createMock(IAppConfig::class), $this->logger))
			->fetch($editorUrl, '/hosting/discovery', $maxBytes);

		return $captured;
	}

	/**
	 * @param ?int $port null for the scheme's default port, as Guzzle's Uri reports it
	 * @param string $fromScheme the scheme of the hop being redirected
	 */
	private function redirectTo(array $options, string $scheme, string $host, ?int $port, string $fromScheme = 'http'): void {
		$target = $this->createMock(UriInterface::class);
		$target->method('getScheme')->willReturn($scheme);
		$target->method('getHost')->willReturn($host);
		$target->method('getPort')->willReturn($port);
		$from = $this->createMock(UriInterface::class);
		$from->method('getScheme')->willReturn($fromScheme);
		$request = $this->createMock(RequestInterface::class);
		$request->method('getUri')->willReturn($from);
		$options['allow_redirects']['on_redirect'](
			$request,
			$this->createMock(ResponseInterface::class),
			$target,
		);
	}

	public function testAsksNextcloudsClientToCapTheInflatedBody(): void {
		$this->assertSame(4096, $this->options(maxBytes: 4096)['nextcloud']['max_body_size']);
	}

	public function testPassesAWireByteCallbackThatThrowsPastTheCap(): void {
		$progress = $this->options(maxBytes: 4096)['progress'];
		$this->assertIsCallable($progress);
		$progress(4096, 4096);
		$progress(0, 4096);
		foreach ([[4097, 0], [0, 4097]] as [$total, $downloaded]) {
			try {
				$progress($total, $downloaded);
				$this->fail("$total/$downloaded bytes went on");
			} catch (\LengthException) {
			}
		}
	}

	/** @return array<string, array{string, string, string, ?int}> */
	public static function redirectsFollowed(): array {
		return [
			'same scheme, host and port' => ['http://eo.example.com', 'http', 'eo.example.com', null],
			'host in another case' => ['http://eo.example.com', 'http', 'EO.example.com', null],
			'http to https, default ports' => ['http://eo.example.com', 'https', 'eo.example.com', null],
			'http to https, the editor configured with :80' => ['http://eo.example.com:80', 'https', 'eo.example.com', null],
			'http to https, same explicit port' => ['http://eo.example.com:8080', 'https', 'eo.example.com', 8080],
		];
	}

	#[DataProvider('redirectsFollowed')]
	public function testFollowsRedirectsThatStayWithTheEditor(string $editorUrl, string $scheme, string $host, ?int $port): void {
		$options = $this->options($editorUrl);
		$this->logger->expects($this->never())->method('warning');

		$this->redirectTo($options, $scheme, $host, $port);
		$this->addToAssertionCount(1);
	}

	/** @return array<string, array{string, string, string, ?int}> */
	public static function redirectsRefused(): array {
		return [
			'another host' => ['http://eo.example.com', 'http', 'metadata.internal', null],
			'a link-local address' => ['http://eo.example.com', 'http', '169.254.169.254', null],
			'another port' => ['http://eo.example.com', 'http', 'eo.example.com', 8080],
			'https to http' => ['https://eo.example.com', 'http', 'eo.example.com', null],
			'https to http on the same port' => ['https://eo.example.com:8443', 'http', 'eo.example.com', 8443],
			'http to https on another port' => ['http://eo.example.com:8080', 'https', 'eo.example.com', 8443],
			'another scheme' => ['http://eo.example.com', 'ftp', 'eo.example.com', null],
		];
	}

	#[DataProvider('redirectsRefused')]
	public function testRefusesRedirectsThatLeaveTheEditor(string $editorUrl, string $scheme, string $host, ?int $port): void {
		$options = $this->options($editorUrl);
		$this->logger->expects($this->once())->method('warning')
			->with($this->anything(), ['host' => $host]);
		$this->expectException(\RuntimeException::class);

		$this->redirectTo($options, $scheme, $host, $port);
	}

	public function testRefusesAHopBackToHttpAfterAnEarlierHopReachedHttps(): void {
		// http://eo → https://eo → http://eo: each target is allowed for an http editor, but the
		// last hop drops https.
		$options = $this->options('http://eo.example.com');
		$this->logger->expects($this->once())->method('warning');
		$this->expectException(\RuntimeException::class);

		$this->redirectTo($options, 'http', 'eo.example.com', null, fromScheme: 'https');
	}
}
