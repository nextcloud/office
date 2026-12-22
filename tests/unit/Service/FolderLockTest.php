<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Tests\Unit\Service;

use OCA\Office\Exception\WopiRequestRefused;
use OCA\Office\Service\FolderLock;
use OCA\Office\Service\Sleeper;
use OCP\AppFramework\Http;
use OCP\Files\Folder;
use OCP\Lock\ILockingProvider;
use OCP\Lock\LockedException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

final class FolderLockTest extends TestCase {
	private ILockingProvider&MockObject $locks;
	private Folder&MockObject $folder;
	private FolderLock $folderLock;
	/** @var list<string> */
	private array $events = [];
	private int $refusals = 0;

	protected function setUp(): void {
		$this->locks = $this->createMock(ILockingProvider::class);
		$this->locks->method('acquireLock')->willReturnCallback(function (string $key, int $type): void {
			$this->assertSame(['office/put-relative/7', ILockingProvider::LOCK_EXCLUSIVE], [$key, $type]);
			if ($this->refusals-- > 0) {
				throw new LockedException($key);
			}
			$this->events[] = 'held';
		});
		$this->locks->method('releaseLock')->willReturnCallback(function (string $key, int $type): void {
			$this->assertSame(['office/put-relative/7', ILockingProvider::LOCK_EXCLUSIVE], [$key, $type]);
			$this->events[] = 'released';
		});
		$sleeper = $this->createMock(Sleeper::class);
		$sleeper->method('sleep')->willReturnCallback(function (int $microseconds): void {
			$this->events[] = 'slept ' . $microseconds;
		});
		$this->folder = $this->createMock(Folder::class);
		$this->folder->method('getId')->willReturn(7);
		$this->folderLock = new FolderLock($this->locks, $sleeper);
	}

	private function work(): string {
		$this->events[] = 'worked';
		return 'done';
	}

	public function testHoldsTheFolderDuringTheWorkAndGivesBackWhatItReturned(): void {
		$this->refusals = 1;

		$this->assertSame('done', $this->folderLock->whileHeld($this->folder, $this->work(...)));
		$this->assertSame(['slept 250000', 'held', 'worked', 'released'], $this->events);
	}

	public function testLetsTheFolderGoWhenTheWorkFails(): void {
		try {
			$this->folderLock->whileHeld($this->folder, static fn (): never => throw new \DomainException('failed'));
			$this->fail('the failure is passed on');
		} catch (\DomainException) {
			$this->assertSame(['held', 'released'], $this->events);
		}
	}

	/** @return array<string, array{list<int>, int}> the seconds given, if any, and the waits between the tries */
	public static function waits(): array {
		return ['30 s unless told otherwise' => [[], 119], '10 s' => [[10], 39]];
	}

	/** @param list<int> $seconds */
	#[DataProvider('waits')]
	public function testGivesUpAfterItsTimeWithoutDoingTheWork(array $seconds, int $waits): void {
		$this->refusals = PHP_INT_MAX;

		try {
			$this->folderLock->whileHeld($this->folder, $this->work(...), ...$seconds);
			$this->fail('a folder held too long refuses the request');
		} catch (WopiRequestRefused $e) {
			$this->assertSame(Http::STATUS_SERVICE_UNAVAILABLE, $e->status);
		}
		$this->assertSame(array_fill(0, $waits, 'slept 250000'), $this->events, 'nothing held, nothing released');
	}
}
