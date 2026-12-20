<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Tests\Unit\Http;

use OCA\Office\Http\AccessTokenReader;
use OCP\IRequest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AccessTokenReaderTest extends TestCase {
	/** @return array<string, array{array<string, string>, array<string, mixed>, string}> */
	public static function accessTokenSources(): array {
		return [
			'request parameter' => [[], ['access_token' => 'tok123'], 'tok123'],
			'header' => [['X-Office-Access-Token' => 'tok123'], [], 'tok123'],
			'request parameter before header' => [['X-Office-Access-Token' => 'other'], ['access_token' => 'tok123'], 'tok123'],
			'"0" request parameter before header' => [['X-Office-Access-Token' => 'other'], ['access_token' => '0'], '0'],
			'header instead of an empty parameter' => [['X-Office-Access-Token' => 'tok123'], ['access_token' => ''], 'tok123'],
			'header instead of an array parameter' => [['X-Office-Access-Token' => 'tok123'], ['access_token' => ['tok123']], 'tok123'],
			'neither' => [[], [], ''],
		];
	}

	/**
	 * @param array<string, string> $headers
	 * @param array<string, mixed> $params
	 */
	#[DataProvider('accessTokenSources')]
	public function testReadsTheRequestParameterOrTheHeader(array $headers, array $params, string $expected): void {
		$request = $this->createMock(IRequest::class);
		$request->method('getHeader')->willReturnCallback(static fn (string $name): string => $headers[$name] ?? '');
		$request->method('getParam')->willReturnCallback(static fn (string $name, mixed $default = null): mixed => $params[$name] ?? $default);

		$this->assertSame($expected, (new AccessTokenReader($request))->read());
	}

	public function testTheHeaderNameIsOneEuroOfficeForwards(): void {
		// Euro-Office drops access_header names starting X-WOPI-, X-LOOL- or X-COOL-, and anything not X-.
		$this->assertMatchesRegularExpression('/^X-(?!WOPI-|LOOL-|COOL-)/i', AccessTokenReader::HEADER);
	}
}
