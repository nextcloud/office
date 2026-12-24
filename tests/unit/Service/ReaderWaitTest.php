<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Tests\Unit\Service;

use OCA\Office\Exception\WopiRequestRefused;
use OCA\Office\Service\ReaderWait;
use OCA\Office\Service\Sleeper;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\Lock\ILock;
use OCP\Files\Lock\OwnerLockedException;
use OCP\Files\NotFoundException;
use OCP\Files\Storage\ISharedStorage;
use OCP\Files\Storage\IStorage;
use OCP\Lock\ILockingProvider;
use OCP\Lock\LockedException;
use OCP\Lock\ManuallyLockedException;
use OCP\Share\IShare;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

final class ReaderWaitTest extends TestCase {
	/** What a try leaves behind when the file is in use. */
	private const array FAILED_TRY = ['take office/saving/7', 'give back office/saving/7'];

	/** @var list<string> what the wait did, in order */
	private array $events = [];

	/** @var list<string> places another save of the file has taken */
	private array $taken = [];

	private bool $releaseFails = false;

	/** How many sleeps until another save of the file has been written; 0 for never. */
	private int $freeAfterSleeps = 0;

	private float $now = 1_700_000_000.0;

	/** What a try takes on top of the sleep, on a slow database say. */
	private float $secondsPerTry = 0.0;

	private ?LoggerInterface $logger = null;

	private function waitFor(): ReaderWait {
		$locks = $this->createStub(ILockingProvider::class);
		$locks->method('acquireLock')->willReturnCallback(function (string $key, int $type): void {
			$this->assertSame(ILockingProvider::LOCK_EXCLUSIVE, $type);
			if (in_array($key, $this->taken, true)) {
				throw new LockedException($key);
			}
			$this->taken[] = $key;
			$this->events[] = 'take ' . $key;
		});
		$locks->method('releaseLock')->willReturnCallback(function (string $key, int $type): void {
			$this->assertSame(ILockingProvider::LOCK_EXCLUSIVE, $type);
			$this->assertContains($key, $this->taken, 'gives back only what it took');
			if ($this->releaseFails) {
				throw new \RuntimeException('database has gone away');
			}
			// One only: a test can have given the same key to another save.
			array_splice($this->taken, (int)array_search($key, $this->taken, true), 1);
			$this->events[] = 'give back ' . $key;
		});
		$sleeper = $this->createStub(Sleeper::class);
		$sleeper->method('sleep')->willReturnCallback(function (int $microseconds): void {
			$this->events[] = 'sleep ' . $microseconds;
			$this->now += $microseconds / 1_000_000 + $this->secondsPerTry;
			if (--$this->freeAfterSleeps === 0) {
				$this->taken = array_values(array_diff($this->taken, ['office/saving/7']));
			}
		});
		$time = $this->createStub(ITimeFactory::class);
		$time->method('getTime')->willReturnCallback(fn (): int => (int)$this->now);
		$time->method('now')->willReturnCallback(fn (): \DateTimeImmutable => new \DateTimeImmutable(sprintf('@%.6F', $this->now)));
		return new ReaderWait($locks, $sleeper, $time, $this->logger ?? $this->createStub(LoggerInterface::class));
	}

	/** A file that can't be locked for writing for the first $busyFor tries. */
	private function file(int $busyFor = 0, ?IStorage $storage = null, string $internalPath = 'files/report.docx', string $name = 'file'): File&MockObject {
		$file = $this->createMock(File::class);
		$file->method('getStorage')->willReturn($storage ?? $this->createStub(IStorage::class));
		$file->method('getInternalPath')->willReturn($internalPath);
		$file->method('getId')->willReturn(7);
		$file->method('lock')->willReturnCallback(function (int $type) use (&$busyFor, $name): void {
			$this->assertSame(ILockingProvider::LOCK_EXCLUSIVE, $type);
			if ($busyFor-- > 0) {
				throw new LockedException('files/report.docx');
			}
			$this->events[] = "lock $name";
		});
		$file->method('changeLock')->willReturnCallback(function (int $type) use ($name): void {
			$this->assertSame(ILockingProvider::LOCK_SHARED, $type);
			$this->events[] = "share $name";
		});
		$file->method('unlock')->willReturnCallback(function (int $type) use ($name): void {
			$this->assertSame(ILockingProvider::LOCK_SHARED, $type);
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

		$this->assertSame(['take office/saving/7', 'lock file', 'share file', 'unlock file', 'give back office/saving/7'], $this->events);
	}

	public function testAFileInUseIsTriedAgainUntilItIsFree(): void {
		$this->assertTrue($this->waited($this->file(busyFor: 2)));

		$this->assertSame([...self::FAILED_TRY, 'take office/waiting-save/7', 'sleep 250000', ...self::FAILED_TRY, 'sleep 250000', 'take office/saving/7', 'lock file', 'share file', 'unlock file', 'give back office/waiting-save/7', 'give back office/saving/7'], $this->events);
	}

	public function testAFileInUseForTooLongIsReportedAsBusy(): void {
		try {
			$this->waited($this->file(busyFor: PHP_INT_MAX));
			$this->fail('not refused');
		} catch (WopiRequestRefused $e) {
			$this->assertSame(503, $e->status);
			$this->assertSame([...self::FAILED_TRY, 'take office/waiting-save/7', ...array_merge(...array_fill(0, 20, ['sleep 250000', ...self::FAILED_TRY])), 'give back office/waiting-save/7'], $this->events);
		}
	}

	public function testAFileSharedByItselfIsLockedThroughItsOwner(): void {
		$storage = $this->sharedStorage(fn (): File => $this->file(name: 'owner'));

		$this->waited($this->file(storage: $storage, internalPath: ''));

		$this->assertSame(['take office/saving/7', 'lock owner', 'share owner', 'unlock owner', 'give back office/saving/7'], $this->events);
	}

	public function testAFileInASharedFolderIsLockedAsItIs(): void {
		$storage = $this->sharedStorage(fn (): Folder => $this->fail('the share was asked for its folder'));

		$this->waited($this->file(storage: $storage, internalPath: 'report.docx'));

		$this->assertSame(['take office/saving/7', 'lock file', 'share file', 'unlock file', 'give back office/saving/7'], $this->events);
	}

	public function testAShareWhoseOwnerHasNoFileIsLockedAsItIs(): void {
		$storage = $this->sharedStorage(static fn (): never => throw new NotFoundException());

		$this->waited($this->file(storage: $storage, internalPath: ''));

		$this->assertSame(['take office/saving/7', 'lock file', 'share file', 'unlock file', 'give back office/saving/7'], $this->events);
	}

	/** The lock can be lost between two steps. That is no lock set in Files, which would be passed on at once. */
	public function testALockLostDuringTheCheckIsWaitedFor(): void {
		$file = $this->createMock(File::class);
		$file->method('getStorage')->willReturn($this->createStub(IStorage::class));
		$file->method('getInternalPath')->willReturn('files/report.docx');
		$file->method('getId')->willReturn(7);
		$changes = 0;
		$file->method('changeLock')->willReturnCallback(static function () use (&$changes): void {
			if (++$changes === 1) {
				throw new LockedException('files/report.docx');
			}
		});

		$this->assertTrue($this->waited($file));
	}

	/** Core stores a version on each write it refuses, so there is one second try and no third. */
	public function testAWriteThatIsLockedOutIsTriedOnceMore(): void {
		$tries = 0;
		$write = static function () use (&$tries): string {
			return ++$tries < 2 ? throw new LockedException('files/report.docx') : 'written';
		};

		$this->assertSame('written', $this->save($this->file(), $write));
		$this->assertSame(2, $tries);
		$this->assertSame(['take office/saving/7', 'lock file', 'share file', 'unlock file', 'give back office/saving/7', 'take office/waiting-save/7', 'sleep 250000', 'take office/saving/7', 'lock file', 'share file', 'unlock file', 'give back office/waiting-save/7', 'give back office/saving/7'], $this->events);
	}

	/** Under its old name nobody uses the file any more, and the wait would end too early. */
	public function testTheSecondWaitIsForTheFileAsItIsCalledThen(): void {
		$tries = 0;
		$this->waitFor()->whenWritable($this->file(), false, fn (): File => $this->file(name: 'renamed'), static function () use (&$tries): void {
			if (++$tries < 2) {
				throw new LockedException('files/report.docx');
			}
		});

		$this->assertSame(['lock file', 'lock renamed'], array_values(preg_grep('/^lock /', $this->events) ?: []));
	}

	public function testAWriteLockedOutTwiceIsReportedAsBusy(): void {
		$tries = 0;
		try {
			$this->save($this->file(), function () use (&$tries): never {
				$tries++;
				throw new LockedException('files/report.docx');
			});
			$this->fail('not refused');
		} catch (WopiRequestRefused $e) {
			$this->assertSame(503, $e->status);
			$this->assertSame(2, $tries);
		}
	}

	/** @return array<string, array{int, int}> how long the file is in use at first, and how often the write is tried */
	public static function firstWaits(): array {
		return ['one try left' => [19, 2], 'none left' => [20, 1]];
	}

	#[DataProvider('firstWaits')]
	public function testBothRoundsShareTheFiveSeconds(int $busyFor, int $writes): void {
		$tries = 0;
		try {
			$this->save($this->file($busyFor), function () use (&$tries): never {
				$tries++;
				throw new LockedException('files/report.docx');
			});
			$this->fail('not refused');
		} catch (WopiRequestRefused $e) {
			$this->assertSame(503, $e->status);
			$this->assertSame($writes, $tries);
			$this->assertCount(20, array_keys($this->events, 'sleep 250000', true));
		}
	}

	/** @return array<string, array{bool, string, bool}> whether it is the closing save, the place that is taken, and whether it may wait */
	public static function takenPlaces(): array {
		return [
			'a save, while another waits' => [false, 'office/waiting-save/7', false],
			'the closing save, while another waits' => [true, 'office/waiting-save/7', true],
			'the closing save, while a closing save waits' => [true, 'office/waiting-save/7/closing', false],
			'a save, while another file is waited for' => [false, 'office/waiting-save/70', true],
		];
	}

	#[DataProvider('takenPlaces')]
	public function testOneSaveWaitsForAFileAtATimeAndAClosingSaveBesideIt(bool $closing, string $taken, bool $waits): void {
		$this->taken = [$taken];
		try {
			$this->waited($this->file(busyFor: 1), $closing);
			$this->assertTrue($waits, 'it did not wait');
		} catch (WopiRequestRefused $e) {
			$this->assertFalse($waits, 'it was refused');
			$this->assertSame(503, $e->status);
			$this->assertSame(self::FAILED_TRY, $this->events, 'refused at once');
		}
		$this->assertSame([$taken], $this->taken, 'the place of the other save is left alone, its own given back');
	}

	/** A closing save that arrives during a long write must be able to wait for it, but not write meanwhile. */
	public function testWhileASaveIsWrittenAnotherCanWaitButNotWrite(): void {
		$this->save($this->file(busyFor: 1), function (): void {
			$this->assertSame(['office/saving/7'], $this->taken);
		});
		$this->assertSame([], $this->taken);
	}

	public function testASaveWaitsWhileAnotherIsWritten(): void {
		$this->taken = ['office/saving/7'];
		try {
			$this->waited($this->file());
			$this->fail('not refused');
		} catch (WopiRequestRefused $e) {
			$this->assertSame(503, $e->status);
			$this->assertCount(20, array_keys($this->events, 'sleep 250000', true));
			$this->assertNotContains('lock file', $this->events);
		}
	}

	/** A crashed save can leave its lock behind. */
	public function testTheClosingSaveWaitsLongerForAnotherSaveButAnswersWithinAMinute(): void {
		$this->taken = ['office/saving/7'];
		$started = $this->now;
		try {
			$this->waited($this->file(), closing: true);
			$this->fail('not refused');
		} catch (WopiRequestRefused $e) {
			$this->assertSame(503, $e->status);
			$this->assertEqualsWithDelta(45, $this->now - $started, 1);
			$this->assertSame(['office/saving/7'], $this->taken);
		}
	}

	public function testASlowDatabaseDoesNotMakeItsWaitLonger(): void {
		$this->taken = ['office/saving/7'];
		$this->secondsPerTry = 1.0;
		$started = $this->now;
		try {
			$this->waited($this->file(), closing: true);
			$this->fail('not refused');
		} catch (WopiRequestRefused) {
			$this->assertLessThan(48, $this->now - $started);
		}
	}

	/** @return array<string, array{float, int}> what each try takes on top of the sleep, and what the wait stays under */
	public static function slowTries(): array {
		return ['a quarter of a second' => [0.25, 7], 'a second' => [1.0, 8], 'three seconds' => [3.0, 10]];
	}

	#[DataProvider('slowTries')]
	public function testASlowDatabaseDoesNotMakeAnyOtherSaveWaitLonger(float $secondsPerTry, int $longest): void {
		$this->secondsPerTry = $secondsPerTry;
		$started = $this->now;
		try {
			$this->waited($this->file(busyFor: PHP_INT_MAX));
			$this->fail('not refused');
		} catch (WopiRequestRefused) {
			$this->assertLessThan($longest, $this->now - $started);
		}
	}

	/** The clock has whole seconds: started late in one, a save would otherwise lose most of the first. */
	public function testASaveThatStartsLateInASecondStillWaitsForFive(): void {
		$this->now += 0.9;

		$this->assertTrue($this->waited($this->file(busyFor: 20)));
		$this->assertCount(20, array_keys($this->events, 'sleep 250000', true));
	}

	public function testTheClosingSaveWaitsNoLongerThanOthersForAReader(): void {
		try {
			$this->waited($this->file(busyFor: PHP_INT_MAX), closing: true);
			$this->fail('not refused');
		} catch (WopiRequestRefused) {
			$this->assertCount(20, array_keys($this->events, 'sleep 250000', true));
		}
	}

	/** The time spent behind the other save doesn't count towards the reader's five seconds. */
	public function testAfterAnotherSaveTheClosingOneStillWaitsForAReader(): void {
		$this->taken = ['office/saving/7'];
		$this->freeAfterSleeps = 100;

		$this->assertTrue($this->waited($this->file(busyFor: 19), closing: true));
		$this->assertCount(99 + 20, array_keys($this->events, 'sleep 250000', true));
	}

	/** Locked out after 25 s behind another save, and behind the next one again: not another 40 s. */
	public function testBothRoundsShareTheLongerWait(): void {
		$this->taken = ['office/saving/7'];
		$this->freeAfterSleeps = 100;
		$started = $this->now;
		try {
			$this->save($this->file(), function (): never {
				$this->taken[] = 'office/saving/7';
				throw new LockedException('files/report.docx');
			}, closing: true);
			$this->fail('not refused');
		} catch (WopiRequestRefused) {
			$this->assertLessThan(47, $this->now - $started);
		}
	}

	public function testTheFileIsLetGoWhenTheWriteFails(): void {
		try {
			$this->save($this->file(), static fn (): never => throw new \RuntimeException('storage gone'));
			$this->fail('no exception');
		} catch (\RuntimeException) {
			$this->assertSame([], $this->taken);
		}
	}

	/** An error would have the editor take a stored save for a failed one. */
	public function testAStoredSaveStaysOneWhenTheFileCannotBeLetGo(): void {
		$this->releaseFails = true;
		$this->logger = $this->createMock(LoggerInterface::class);
		$this->logger->expects($this->once())->method('error')->with($this->anything(), $this->callback(static fn (array $context): bool => $context['fileId'] === 7));

		$this->assertSame('written', $this->save($this->file(), static fn (): string => 'written'));
	}

	public function testThePlaceIsGivenBackWhenTheWaitFails(): void {
		$file = $this->createStub(File::class);
		$file->method('getStorage')->willReturn($this->createStub(IStorage::class));
		$file->method('getInternalPath')->willReturn('files/report.docx');
		$file->method('getId')->willReturn(7);
		$tries = 0;
		$file->method('lock')->willReturnCallback(static function () use (&$tries): never {
			throw ++$tries === 1 ? new LockedException('files/report.docx') : new \RuntimeException('storage gone');
		});
		try {
			$this->waited($file);
			$this->fail('no exception');
		} catch (\RuntimeException $e) {
			$this->assertSame('storage gone', $e->getMessage());
		}
		$this->assertSame([], $this->taken);
	}

	/** @return array<string, array{LockedException}> */
	public static function locksSetInFiles(): array {
		$owned = new OwnerLockedException(self::createStub(ILock::class));
		return [
			'files_lock, on the storage' => [new ManuallyLockedException('files/report.docx', null, 'token', 'bob', 60)],
			'the lock manager' => [$owned],
			'the lock manager, by way of the controller' => [new LockedException('files/report.docx', $owned)],
		];
	}

	/** It can last for days. */
	#[DataProvider('locksSetInFiles')]
	public function testALockSetInFilesIsPassedOnAtOnce(LockedException $locked): void {
		$tries = 0;
		try {
			$this->save($this->file(), static function () use (&$tries, $locked): never {
				$tries++;
				throw $locked;
			});
			$this->fail('no exception');
		} catch (LockedException $e) {
			$this->assertSame($locked, $e);
		}
		$this->assertSame(1, $tries);
		$this->assertSame(['take office/saving/7', 'lock file', 'share file', 'unlock file', 'give back office/saving/7'], $this->events);
	}

	private function save(File $file, \Closure $write, bool $closing = false): mixed {
		return $this->waitFor()->whenWritable($file, $closing, static fn (): File => $file, $write);
	}

	/** @return array<string, array{float, int, ?int}> the time now and the file's, both counted from the same second, and the wait in microseconds */
	public static function timesOfTheLastChange(): array {
		return [
			'just now' => [0.3, 0, 710_000],
			'at the very start of this second' => [0.0, 0, 1_010_000],
			'at the end of the last second' => [1.25, 0, null],
			'in a second that has only just ended' => [1.004, 0, 6_000],
			'a while ago' => [0.3, -3600, null],
			'one second ahead' => [0.3, 1, null],
			'an hour ahead, as a client can set it' => [0.3, 3600, null],
		];
	}

	/** The versions app would otherwise take what the save replaces for the current version. */
	#[DataProvider('timesOfTheLastChange')]
	public function testAFileChangedInThisSecondIsLeftAloneUntilTheNext(float $now, int $changed, ?int $wait): void {
		$file = $this->createStub(File::class);
		$file->method('getMTime')->willReturn((int)$this->now + $changed);
		$this->now += $now;

		$this->assertSame($wait !== null, $this->waitFor()->untilItsSecondIsOver($file));

		$this->assertSame($wait === null ? [] : ['sleep ' . $wait], $this->events);
	}

	/** @return array<string, array{float, int}> what a try takes on top of the sleep, and the most tries the reader can last */
	public static function databases(): array {
		return ['fast' => [0.0, 18], 'slow' => [0.2, 12]];
	}

	/** Behind another save, then behind a reader, each for as long as it goes, and then locked out once, with the file changed just before either write. */
	#[DataProvider('databases')]
	public function testTheLongestWaitOfAllStaysWellUnderAMinute(float $secondsPerTry, int $busyFor): void {
		$this->secondsPerTry = $secondsPerTry;
		$this->taken = ['office/saving/7'];
		$this->freeAfterSleeps = (int)ceil(40 / (0.25 + $secondsPerTry));
		$started = $this->now;
		$writes = 0;
		$wait = $this->waitFor();
		$file = $this->file(busyFor: $busyFor);
		$file->method('getMTime')->willReturnCallback(fn (): int => (int)$this->now);

		$wait->whenWritable($file, true, static fn (): File => $file, function () use ($wait, $file, &$writes): void {
			$this->assertTrue($wait->untilItsSecondIsOver($file));
			$this->assertContains('office/saving/7', $this->taken, 'other saves wait for their turn meanwhile');
			if (++$writes === 1) {
				throw new LockedException('files/report.docx');
			}
		});

		$this->assertSame(2, $writes);
		$this->assertGreaterThan(46, $this->now - $started);
		$this->assertLessThan(50, $this->now - $started);
	}

	/** Whether the write had to wait. */
	private function waited(File $file, bool $closing = false): bool {
		$this->save($file, static fn (): string => 'written', $closing);
		return in_array('sleep 250000', $this->events, true);
	}
}
