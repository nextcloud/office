<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Tests\Unit\Listener;

use OCA\Office\Db\WopiMapper;
use OCA\Office\Listener\ShareDeletedListener;
use OCP\EventDispatcher\Event;
use OCP\Share\Events\ShareDeletedEvent;
use OCP\Share\IShare;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

final class ShareDeletedListenerTest extends TestCase {
	private WopiMapper&MockObject $wopiMapper;
	private LoggerInterface&MockObject $logger;
	private ShareDeletedListener $listener;

	protected function setUp(): void {
		$this->wopiMapper = $this->createMock(WopiMapper::class);
		$this->logger = $this->createMock(LoggerInterface::class);
		$this->listener = new ShareDeletedListener($this->wopiMapper, $this->logger);
	}

	public function testADeletedLinkShareLosesTheTokensOpenedThroughIt(): void {
		$this->wopiMapper->expects($this->once())->method('deleteByShareToken')->with('linkToken123');

		$this->listener->handle(new ShareDeletedEvent($this->shareWithToken('linkToken123')));
	}

	/** @return array<string, array{?string}> */
	public static function noToken(): array {
		return ['null' => [null], 'empty' => ['']];
	}

	#[DataProvider('noToken')]
	public function testAShareWithoutALinkTokenTouchesNothing(?string $token): void {
		$this->wopiMapper->expects($this->never())->method('deleteByShareToken');

		$this->listener->handle(new ShareDeletedEvent($this->shareWithToken($token)));
	}

	public function testADatabaseFailureIsLoggedWithoutTheToken(): void {
		$this->wopiMapper->method('deleteByShareToken')->willThrowException(new \RuntimeException('database gone'));
		$this->logger->expects($this->once())->method('error')
			->with(
				$this->logicalNot($this->stringContains('linkToken123')),
				$this->callback(static fn (array $context): bool => $context['shareId'] === '17' && $context['exception'] instanceof \RuntimeException && !in_array('linkToken123', $context, true)),
			);

		$this->listener->handle(new ShareDeletedEvent($this->shareWithToken('linkToken123')));
	}

	public function testAnErrorIsLoggedAndDoesNotFailTheDelete(): void {
		$this->wopiMapper->method('deleteByShareToken')->willThrowException(new \TypeError('bad type'));
		$this->logger->expects($this->once())->method('error');

		$this->listener->handle(new ShareDeletedEvent($this->shareWithToken('linkToken123')));
	}

	public function testOtherEventsAreIgnored(): void {
		$this->wopiMapper->expects($this->never())->method('deleteByShareToken');

		$this->listener->handle(new Event());
	}

	private function shareWithToken(?string $token): IShare {
		$share = $this->createMock(IShare::class);
		$share->method('getToken')->willReturn($token);
		$share->method('getId')->willReturn('17');
		return $share;
	}
}
