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

	private function redirectTo(array $options, string $scheme, string $host, ?int $port): void {
		$target = $this->createMock(UriInterface::class);
		$target->method('getScheme')->willReturn($scheme);
		$target->method('getHost')->willReturn($host);
		$target->method('getPort')->willReturn($port);
		$options['allow_redirects']['on_redirect'](
			$this->createMock(RequestInterface::class),
			$this->createMock(ResponseInterface::class),
			$target,
		);
	}

	public function testLimitsTheDecodedBodyToTheCap(): void {
		$this->assertSame(4096, $this->options(maxBytes: 4096)['nextcloud']['max_body_size']);
	}

	/** @return array<string, array{string, string, string, ?int}> */
	public static function redirectsFollowed(): array {
		return [
			'same scheme, host and port' => ['http://eo.example.com', 'http', 'eo.example.com', null],
			'host in another case' => ['http://eo.example.com', 'http', 'EO.example.com', null],
			'http to https, default ports' => ['http://eo.example.com', 'https', 'eo.example.com', null],
			'http to https, 80 to 443 written out' => ['http://eo.example.com:80', 'https', 'eo.example.com', 443],
			'http to https, same explicit port' => ['http://eo.example.com:8080', 'https', 'eo.example.com', 8080],
		];
	}

	#[DataProvider('redirectsFollowed')]
	public function testFollowsHttpToHttpsOnTheSameHost(string $editorUrl, string $scheme, string $host, ?int $port): void {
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
	public function testRefusesARedirectToAnotherHost(string $editorUrl, string $scheme, string $host, ?int $port): void {
		$options = $this->options($editorUrl);
		$this->logger->expects($this->once())->method('warning')
			->with($this->anything(), ['host' => $host]);
		$this->expectException(\RuntimeException::class);

		$this->redirectTo($options, $scheme, $host, $port);
	}
}
