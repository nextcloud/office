<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Tests\Unit\Service;

use OCA\Office\Service\ReaderWait;
use OCA\Office\Service\Sleeper;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\NotFoundException;
use OCP\Files\Storage\ISharedStorage;
use OCP\Files\Storage\IStorage;
use OCP\Lock\ILockingProvider;
use OCP\Lock\LockedException;
use OCP\Share\IShare;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

final class ReaderWaitTest extends TestCase {
	/** @var list<string> what the wait did, in order */
	private array $events = [];

	private function waitFor(): ReaderWait {
		$sleeper = $this->createStub(Sleeper::class);
		$sleeper->method('sleep')->willReturnCallback(function (int $microseconds): void {
			$this->events[] = 'sleep ' . $microseconds;
		});
		return new ReaderWait($sleeper);
	}

	/** A file that can't be locked for writing for the first $busyFor tries. */
	private function file(int $busyFor = 0, ?IStorage $storage = null, string $internalPath = 'files/report.docx', string $name = 'file'): File&MockObject {
		$file = $this->createMock(File::class);
		$file->method('getStorage')->willReturn($storage ?? $this->createStub(IStorage::class));
		$file->method('getInternalPath')->willReturn($internalPath);
		$file->method('lock')->willReturnCallback(function (int $type) use (&$busyFor, $name): void {
			$this->assertSame(ILockingProvider::LOCK_EXCLUSIVE, $type);
			if ($busyFor-- > 0) {
				throw new LockedException('files/report.docx');
			}
			$this->events[] = "lock $name";
		});
		$file->method('unlock')->willReturnCallback(function (int $type) use ($name): void {
			$this->assertSame(ILockingProvider::LOCK_EXCLUSIVE, $type);
			$this->events[] = "unlock $name";
		});
		return $file;
	}

	private function sharedStorage(\Closure $getNode): IStorage {
		$share = $this->createStub(IShare::class);
		$share->method('getNode')->willReturnCallback($getNode);
		$storage = $this->createStub(ISharedStorage::class);
		$storage->method('instanceOfStorage')->willReturnCallback(static fn (string $class): bool => $class === ISharedStorage::class);
		$storage->method('getShare')->willReturn($share);
		return $storage;
	}

	public function testAFileNobodyUsesIsNotWaitedFor(): void {
		$this->assertFalse($this->waited($this->file()));

		$this->assertSame(['lock file', 'unlock file'], $this->events);
	}

	public function testAFileInUseIsTriedAgainUntilItIsFree(): void {
		$this->assertTrue($this->waited($this->file(busyFor: 2)));

		$this->assertSame(['sleep 250000', 'sleep 250000', 'lock file', 'unlock file'], $this->events);
	}

	public function testAFileInUseForTooLongIsReportedAsLocked(): void {
		try {
			$this->waited($this->file(busyFor: PHP_INT_MAX));
			$this->fail('no LockedException');
		} catch (LockedException) {
			$this->assertSame(array_fill(0, 20, 'sleep 250000'), $this->events);
		}
	}

	public function testAFileSharedByItselfIsLockedThroughItsOwner(): void {
		$storage = $this->sharedStorage(fn (): File => $this->file(name: 'owner'));

		$this->waited($this->file(storage: $storage, internalPath: ''));

		$this->assertSame(['lock owner', 'unlock owner'], $this->events);
	}

	public function testAFileInASharedFolderIsLockedAsItIs(): void {
		$storage = $this->sharedStorage(fn (): Folder => $this->fail('the share was asked for its folder'));

		$this->waited($this->file(storage: $storage, internalPath: 'report.docx'));

		$this->assertSame(['lock file', 'unlock file'], $this->events);
	}

	public function testAShareWhoseOwnerHasNoFileIsLockedAsItIs(): void {
		$storage = $this->sharedStorage(static fn (): never => throw new NotFoundException());

		$this->waited($this->file(storage: $storage, internalPath: ''));

		$this->assertSame(['lock file', 'unlock file'], $this->events);
	}

	/** Core stores a version on each write it refuses, so there is one second try and no third. */
	public function testAWriteThatIsLockedOutIsTriedOnceMore(): void {
		$tries = [];
		$write = function (bool $waited) use (&$tries): string {
			$tries[] = $waited;
			return count($tries) < 2 ? throw new LockedException('files/report.docx') : 'written';
		};

		$this->assertSame('written', $this->waitFor()->whenWritable($this->file(), $write));
		$this->assertSame([false, true], $tries, 'the second try knows that it waited');
		$this->assertSame(['lock file', 'unlock file', 'sleep 250000', 'lock file', 'unlock file'], $this->events);
	}

	public function testAWriteLockedOutTwiceIsReportedAsLocked(): void {
		$tries = 0;
		try {
			$this->waitFor()->whenWritable($this->file(), function () use (&$tries): never {
				$tries++;
				throw new LockedException('files/report.docx');
			});
			$this->fail('no LockedException');
		} catch (LockedException) {
			$this->assertSame(2, $tries);
		}
	}

	/** @return array<string, array{int, int}> how long the file is in use at first, and how often the write is tried */
	public static function firstWaits(): array {
		return ['one try left' => [19, 2], 'none left' => [20, 1]];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('firstWaits')]
	public function testBothRoundsShareTheFiveSeconds(int $busyFor, int $writes): void {
		$tries = 0;
		try {
			$this->waitFor()->whenWritable($this->file($busyFor), function () use (&$tries): never {
				$tries++;
				throw new LockedException('files/report.docx');
			});
			$this->fail('no LockedException');
		} catch (LockedException) {
			$this->assertSame($writes, $tries);
			$this->assertCount(20, array_keys($this->events, 'sleep 250000', true));
		}
	}

	/** Whether the write was told that it had to wait. */
	private function waited(File $file): bool {
		return $this->waitFor()->whenWritable($file, static fn (bool $waited): bool => $waited);
	}
}
