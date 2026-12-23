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
use OCP\Files\Cache\ICache;
use OCP\Files\Folder;
use OCP\Files\Storage\IStorage;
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
	/** @var array<int, int> by folder ID, how many tries find it held by another request */
	private array $refusals = [];

	protected function setUp(): void {
		$this->locks = $this->createMock(ILockingProvider::class);
		$this->locks->method('acquireLock')->willReturnCallback(function (string $key, int $type): void {
			$folder = $this->folderOf($key, $type);
			if (($this->refusals[$folder] ?? 0) > 0) {
				$this->refusals[$folder]--;
				throw new LockedException($key);
			}
			$this->events[] = 'held ' . $folder;
		});
		$this->locks->method('releaseLock')->willReturnCallback(function (string $key, int $type): void {
			$this->events[] = 'released ' . $this->folderOf($key, $type);
		});
		$sleeper = $this->createMock(Sleeper::class);
		$sleeper->method('sleep')->willReturnCallback(function (int $microseconds): void {
			$this->events[] = 'slept ' . $microseconds;
		});
		$this->folder = $this->folder(7);
		$this->folderLock = new FolderLock($this->locks, $sleeper);
	}

	/** @param ?int $given the ID core gives it, if another */
	private function folder(int $id, ?int $given = null): Folder&MockObject {
		$cache = $this->createMock(ICache::class);
		$cache->method('getId')->willReturnCallback(static fn (string $path): int => $path === 'files' ? $id : -1);
		$storage = $this->createMock(IStorage::class);
		$storage->method('getCache')->willReturn($cache);
		$folder = $this->createMock(Folder::class);
		$folder->method('getId')->willReturn($given ?? $id);
		$folder->method('getInternalPath')->willReturn('files');
		$folder->method('getStorage')->willReturn($storage);
		return $folder;
	}

	private function folderOf(string $key, int $type): int {
		$this->assertSame(ILockingProvider::LOCK_EXCLUSIVE, $type);
		$this->assertStringStartsWith('office/put-relative/', $key);
		return (int)substr($key, strlen('office/put-relative/'));
	}

	private function workIn(Folder $folder): string {
		$this->events[] = 'worked in ' . $folder->getId();
		return 'done';
	}

	private function work(): string {
		$this->events[] = 'worked';
		return 'done';
	}

	public function testHoldsTheFolderDuringTheWorkAndGivesBackWhatItReturned(): void {
		$this->refusals = [7 => 1];

		$this->assertSame('done', $this->folderLock->whileHeld($this->folder, $this->work(...)));
		$this->assertSame(['slept 250000', 'held 7', 'worked', 'released 7'], $this->events);
	}

	/** As the folder of a file that is shared by itself, which core gives the ID of the owner's folder. */
	public function testHoldsTheFolderByItsOwnId(): void {
		$this->folderLock->whileHeld($this->folder(7, given: 3), $this->work(...));

		$this->assertSame(['held 7', 'worked', 'released 7'], $this->events);
	}

	/** Its path can lead to another folder by the end of the wait: the one the work was given stays held. */
	public function testKeepsTheFolderItWaitedFor(): void {
		$cache = $this->createMock(ICache::class);
		$cache->method('getId')->willReturnOnConsecutiveCalls(7, 8, 8);
		$storage = $this->createMock(IStorage::class);
		$storage->method('getCache')->willReturn($cache);
		$folder = $this->createMock(Folder::class);
		$folder->method('getInternalPath')->willReturn('files');
		$folder->method('getStorage')->willReturn($storage);

		$this->folderLock->whileHeld($folder, $this->work(...));

		$this->assertSame(['held 7', 'worked', 'released 7'], $this->events);
	}

	/** On a storage the file cache hasn't read yet. */
	public function testHoldsAFolderTheFileCacheDoesNotKnowByTheIdItGives(): void {
		$this->folderLock->whileHeld($this->folder(-1, given: 3), $this->work(...));

		$this->assertSame(['held 3', 'worked', 'released 3'], $this->events);
	}

	public function testLetsTheFolderGoWhenTheWorkFails(): void {
		try {
			$this->folderLock->whileHeld($this->folder, static fn (): never => throw new \DomainException('failed'));
			$this->fail('the failure is passed on');
		} catch (\DomainException) {
			$this->assertSame(['held 7', 'released 7'], $this->events);
		}
	}

	public function testChoosesTheFolderOnceItIsHeld(): void {
		$this->refusals = [7 => 1];
		$choose = function (): Folder {
			$this->events[] = 'chose';
			return $this->folder(7);
		};

		$this->assertSame('done', $this->folderLock->whileHeldAsChosen($this->folder, $choose, $this->workIn(...)));
		$this->assertSame(['slept 250000', 'held 7', 'chose', 'worked in 7', 'released 7'], $this->events);
	}

	public function testHoldsTheFolderThatIsChosenInsteadAndLetsGoOfTheFirst(): void {
		$this->assertSame('done', $this->folderLock->whileHeldAsChosen($this->folder, fn (): Folder => $this->folder(8), $this->workIn(...)));
		$this->assertSame(['held 7', 'released 7', 'held 8', 'worked in 8', 'released 8'], $this->events);
	}

	public function testLetsTheFolderGoWhenNoneCanBeChosen(): void {
		try {
			$this->folderLock->whileHeldAsChosen($this->folder, static fn (): never => throw new \DomainException('refused'), $this->workIn(...));
			$this->fail('the refusal is passed on');
		} catch (\DomainException) {
			$this->assertSame(['held 7', 'released 7'], $this->events);
		}
	}

	/** 60 waits for the first folder leave 59 for the second: 119, as for one folder. */
	public function testTheTimeIsSharedByTheFolders(): void {
		$this->refusals = [7 => 60, 8 => PHP_INT_MAX];

		$this->assertUnavailable(fn () => $this->folderLock->whileHeldAsChosen($this->folder, fn (): Folder => $this->folder(8), $this->workIn(...)));
		$this->assertSame([...array_fill(0, 60, 'slept 250000'), 'held 7', 'released 7', ...array_fill(0, 59, 'slept 250000')], $this->events);
	}

	public function testGivesUpOnAFolderThatKeepsChanging(): void {
		$id = 7;
		$next = function () use (&$id): Folder {
			return $this->folder(++$id);
		};

		$this->assertUnavailable(fn () => $this->folderLock->whileHeldAsChosen($this->folder, $next, $this->workIn(...)));
		$this->assertSame(['held 7', 'released 7', 'held 8', 'released 8', 'held 9', 'released 9', 'held 10', 'released 10', 'held 11', 'released 11'], $this->events);
	}

	/** @param \Closure(): mixed $hold */
	private function assertUnavailable(\Closure $hold): void {
		try {
			$hold();
			$this->fail('the request is refused');
		} catch (WopiRequestRefused $e) {
			$this->assertSame(Http::STATUS_SERVICE_UNAVAILABLE, $e->status);
		}
	}

	/** @return array<string, array{list<int>, int}> the seconds given, if any, and the waits between the tries */
	public static function waits(): array {
		return ['30 s unless told otherwise' => [[], 119], '10 s' => [[10], 39]];
	}

	/** @param list<int> $seconds */
	#[DataProvider('waits')]
	public function testGivesUpAfterItsTimeWithoutDoingTheWork(array $seconds, int $waits): void {
		$this->refusals = [7 => PHP_INT_MAX];

		$this->assertUnavailable(fn () => $this->folderLock->whileHeld($this->folder, $this->work(...), ...$seconds));
		$this->assertSame(array_fill(0, $waits, 'slept 250000'), $this->events, 'nothing held, nothing released');
	}
}
