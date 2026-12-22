<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Tests\Unit\Service;

use OCA\Office\Db\WopiLockMapper;
use OCA\Office\Service\SaveLock;
use OCA\Office\Service\Sleeper;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

final class SaveLockTest extends TestCase {
	private WopiLockMapper&MockObject $locks;
	private Sleeper&MockObject $sleeper;
	private LoggerInterface&MockObject $logger;
	private SaveLock $saveLock;

	protected function setUp(): void {
		$this->locks = $this->createMock(WopiLockMapper::class);
		$this->sleeper = $this->createMock(Sleeper::class);
		$this->logger = $this->createMock(LoggerInterface::class);
		$this->saveLock = new SaveLock($this->locks, $this->sleeper, $this->logger);
	}

	public function testAnEditorGetsTheLockOnceTheSaveIsDoneAndItsAccessIsCheckedBeforeEachTry(): void {
		$answers = [$this->savesOwnId(), $this->savesOwnId(), null];
		$events = [];
		$this->locks->method('lock')->willReturnCallback(static function () use (&$answers, &$events): ?string {
			$events[] = 'try';
			return array_shift($answers);
		});
		$this->sleeper->method('sleep')->willReturnCallback(static function () use (&$events): void {
			$events[] = 'wait';
		});

		$this->assertNull($this->saveLock->lockAfterSave(7, 'editor', static function () use (&$events): void {
			$events[] = 'check';
		}));
		$this->assertSame(['try', 'wait', 'check', 'try', 'wait', 'check', 'try'], $events);
	}

	/** The lock can be another session's with the same ID by then, so it is neither taken nor given back. */
	public function testAnEditorWhoLostAccessDuringTheWaitLeavesTheLockAlone(): void {
		$this->locks->expects($this->once())->method('lock')->willReturn($this->savesOwnId());
		$this->locks->expects($this->never())->method('expire');

		$this->expectExceptionMessage('no access');
		$this->saveLock->lockAfterSave(7, 'editor', static fn () => throw new \RuntimeException('no access'));
	}

	public function testAnEditorWhoDidNotWaitIsNotCheckedAgain(): void {
		$this->locks->method('lock')->willReturn(null);

		$this->assertNull($this->saveLock->lockAfterSave(7, 'editor', $this->notAsked(...)));
	}

	/** '' is what lock() answers when the holder let go between its queries. */
	public function testAnEditorGetsTheLockWhenItWasLetGoInTheMiddleOfTheTry(): void {
		$this->locks->method('lock')->willReturnOnConsecutiveCalls('', null);

		$this->assertNull($this->saveLock->lockAfterSave(7, 'editor', static function (): void {
		}));
	}

	public function testAnEditorIsRefusedAtOnceWhenAnotherHoldsTheLock(): void {
		$this->locks->method('lock')->willReturn('another editor');
		$this->sleeper->expects($this->never())->method('sleep');

		$this->assertSame('another editor', $this->saveLock->lockAfterSave(7, 'editor', $this->notAsked(...)));
	}

	public function testAnEditorWaitsFiveSecondsAtMost(): void {
		$id = $this->savesOwnId();
		$this->locks->method('lock')->willReturn($id);
		$waited = 0;
		$this->sleeper->method('sleep')->willReturnCallback(static function (int $microseconds) use (&$waited): void {
			$waited += $microseconds;
		});

		$this->assertSame($id, $this->saveLock->lockAfterSave(7, 'editor', static function (): void {
		}));
		$this->assertSame(5_000_000, $waited);
	}

	public function testOnlyOfficesOwnLockIsHidden(): void {
		$this->assertSame('', SaveLock::shown($this->savesOwnId()));
		$this->assertSame('editor', SaveLock::shown('editor'));
	}

	public function testASaveThatOutlastedItsLockIsLogged(): void {
		$this->locks->method('expire')->willReturn('');
		$this->logger->expects($this->once())->method('warning')->with($this->stringContains('ended before the save did'));

		$this->saveLock->release(7, 'id');
	}

	public function testAReleaseInTimeIsNotLogged(): void {
		$this->locks->method('expire')->willReturn(null);
		$this->logger->expects($this->never())->method('warning');

		$this->saveLock->release(7, 'id');
	}

	public function testAReleaseThatFailsIsLogged(): void {
		$this->locks->method('expire')->willThrowException(new \RuntimeException('no database'));
		$this->logger->expects($this->once())->method('warning');

		$this->saveLock->release(7, 'id');
	}

	private function notAsked(): void {
		$this->fail('the access was checked again');
	}

	private function savesOwnId(): string {
		$locks = $this->createMock(WopiLockMapper::class);
		$locks->method('lock')->willReturn(null);
		return (string)(new SaveLock($locks, $this->sleeper, $this->logger))->take(7);
	}
}
