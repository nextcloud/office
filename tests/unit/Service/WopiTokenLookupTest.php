<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Tests\Unit\Service;

use OCA\Office\Db\Wopi;
use OCA\Office\Db\WopiMapper;
use OCA\Office\Exception\ExpiredTokenException;
use OCA\Office\Exception\UnknownTokenException;
use OCA\Office\Http\AccessTokenReader;
use OCA\Office\Service\WopiTokenLookup;
use OCP\IRequest;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

final class WopiTokenLookupTest extends TestCase {
	/** @var array<string, mixed> */
	private array $params = ['access_token' => 'tok123'];
	private WopiMapper&MockObject $wopiMapper;
	private WopiTokenLookup $lookup;

	protected function setUp(): void {
		$request = $this->createMock(IRequest::class);
		$request->method('getHeader')->willReturn('');
		$request->method('getParam')->willReturnCallback(fn (string $name, mixed $default = null): mixed => $this->params[$name] ?? $default);
		$this->wopiMapper = $this->createMock(WopiMapper::class);
		$this->lookup = new WopiTokenLookup(new AccessTokenReader($request), $this->wopiMapper);
	}

	public function testLooksTheRowUpOnceForRepeatedCalls(): void {
		$row = new Wopi();
		$this->wopiMapper->expects($this->once())->method('getWopiForToken')->with('tok123')->willReturn($row);

		$this->assertSame($row, $this->lookup->find());
		$this->assertSame($row, $this->lookup->find());
	}

	public function testRepeatsAnUnknownTokenWithoutAskingAgain(): void {
		$this->wopiMapper->expects($this->once())->method('getWopiForToken')->willThrowException(new UnknownTokenException('unknown'));

		foreach ([1, 2] as $attempt) {
			try {
				$this->lookup->find();
				$this->fail('attempt ' . $attempt . ' found a row');
			} catch (UnknownTokenException) {
				$this->addToAssertionCount(1);
			}
		}
	}

	public function testRepeatsAnExpiredTokenWithoutAskingAgain(): void {
		$this->wopiMapper->expects($this->once())->method('getWopiForToken')->willThrowException(new ExpiredTokenException('expired'));

		foreach ([1, 2] as $attempt) {
			try {
				$this->lookup->find();
				$this->fail('attempt ' . $attempt . ' found a row');
			} catch (ExpiredTokenException) {
				$this->addToAssertionCount(1);
			}
		}
	}

	public function testAnotherTokenIsLookedUpAfresh(): void {
		$first = new Wopi();
		$second = new Wopi();
		$this->wopiMapper->expects($this->exactly(2))->method('getWopiForToken')
			->willReturnCallback(static fn (string $token): Wopi => $token === 'tok123' ? $first : $second);

		$this->assertSame($first, $this->lookup->find());
		$this->params['access_token'] = 'other';
		$this->assertSame($second, $this->lookup->find());
	}

	public function testFoundIssuedTokenIsFalseBeforeAnyLookupAndNeverQueries(): void {
		$this->wopiMapper->expects($this->never())->method('getWopiForToken');

		$this->assertFalse($this->lookup->foundIssuedToken());
	}

	public function testFoundIssuedTokenIsTrueForALiveToken(): void {
		$this->wopiMapper->method('getWopiForToken')->willReturn(new Wopi());
		$this->lookup->find();

		$this->assertTrue($this->lookup->foundIssuedToken());
	}

	public function testFoundIssuedTokenIsTrueForAnExpiredToken(): void {
		$this->wopiMapper->method('getWopiForToken')->willThrowException(new ExpiredTokenException('expired'));
		try {
			$this->lookup->find();
		} catch (ExpiredTokenException) {
		}

		$this->assertTrue($this->lookup->foundIssuedToken());
	}

	public function testFoundIssuedTokenIsFalseForAnUnknownToken(): void {
		$this->wopiMapper->method('getWopiForToken')->willThrowException(new UnknownTokenException('unknown'));
		try {
			$this->lookup->find();
		} catch (UnknownTokenException) {
		}

		$this->assertFalse($this->lookup->foundIssuedToken());
	}

	public function testFoundIssuedTokenIsFalseOnceTheRequestCarriesAnotherToken(): void {
		$this->wopiMapper->method('getWopiForToken')->willReturn(new Wopi());
		$this->lookup->find();
		$this->params['access_token'] = 'other';

		$this->assertFalse($this->lookup->foundIssuedToken());
	}
}
