<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Tests\Unit\Service;

use OCA\Office\Db\WopiLockMapper;
use OCA\Office\Db\WriteCounts;
use OCA\Office\Service\FileVersion;
use OCA\Office\Service\LogThrottle;
use OCA\Office\Service\SessionVersions;
use OCA\Office\Service\StoredVersion;
use OCA\Office\Service\VersionList;
use OCA\Office\Tests\Unit\Support\MemoryCache;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\Storage\IStorage;
use OCP\ICacheFactory;
use OCP\IUser;
use OCP\IUserSession;
use OCP\Lock\LockedException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/** What the versions app then does with the answer is covered on a server (integration/SessionVersionsTest). */
final class SessionVersionsTest extends TestCase {
	private const int FILE_ID = 82;
	private const string LOCK = 'eo-lock';
	/** When the content that is replaced was saved. */
	private const int SAVED = 1_700_000_000;
	private const int NOW = self::SAVED + 120;

	private int $mtime = self::SAVED;
	private int $size = 100;
	private int $writes = 7;
	private ?string $lastSave = self::SAVED . '-100-7';
	/** @var list<StoredVersion> */
	private array $versions = [];
	private bool $hasUser = true;
	private bool $hasVersionsApp = true;
	/** When the storage says the file was changed, if not when Nextcloud thinks it was. */
	private int|false|null $timeOnStorage = null;
	/** @var ?string which of the calls fails */
	private ?string $broken = null;
	/** @var list<array{int, string, string}> what rememberSave() was called with */
	private array $remembered = [];

	private WopiLockMapper&MockObject $locks;
	private VersionList&MockObject $versionList;
	private LoggerInterface&MockObject $logger;
	private SessionVersions $sessionVersions;

	protected function setUp(): void {
		$this->versions = [new StoredVersion(self::SAVED - 60, author: 'alice'), new StoredVersion(self::SAVED, author: 'alice')];

		$counts = $this->createMock(WriteCounts::class);
		$counts->method('of')->willReturnCallback(fn (): int => $this->unless('count', $this->writes));
		$this->locks = $this->createMock(WopiLockMapper::class);
		$this->locks->method('lastSave')->willReturnCallback(fn (int $fileId, string $lockId): ?string => $this->unless('lastSave', [$fileId, $lockId] === [self::FILE_ID, self::LOCK] ? $this->lastSave : null));
		$this->locks->method('rememberSave')->willReturnCallback(function (int $fileId, string $lockId, string $version): void {
			$this->unless('rememberSave', null);
			$this->remembered[] = [$fileId, $lockId, $version];
		});
		$this->versionList = $this->createMock(VersionList::class);
		$this->versionList->method('isAvailable')->willReturnCallback(fn (): bool => $this->hasVersionsApp);
		$this->versionList->method('of')->willReturnCallback(fn (): array => $this->unless('versions', $this->versions));
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturnCallback(fn (): ?IUser => $this->hasUser ? $this->createMock(IUser::class) : null);
		$this->logger = $this->createMock(LoggerInterface::class);
		$caches = $this->createMock(ICacheFactory::class);
		$caches->method('createLocal')->willReturn(new MemoryCache());
		$this->sessionVersions = new SessionVersions($this->locks, new FileVersion($counts), $this->versionList, $session, $this->logger, new LogThrottle($caches));
	}

	public function testASaveThatReplacesTheSessionsOwnLastOneNeedsNoVersion(): void {
		$this->logger->expects($this->never())->method($this->anything());

		$this->assertTrue($this->save());
		$this->assertSame([[self::FILE_ID, self::LOCK, self::NOW . '-100-8']], $this->remembered);
	}

	/** @return array<string, array{\Closure(self): void}> one thing each that is different from the save above */
	public static function reasonsForAVersion(): array {
		$versions = static fn (StoredVersion ...$versions): \Closure => static function (self $test) use ($versions): void {
			$test->versions = $versions;
		};
		$before = new StoredVersion(self::SAVED - 60, author: 'alice');
		return [
			'the first save of a session' => [static function (self $test): void {
				$test->lastSave = null;
			}],
			'written since, at the same time and size' => [static function (self $test): void {
				$test->writes++;
			}],
			'written since, not counted' => [static function (self $test): void {
				$test->mtime--;
				$test->versions[] = new StoredVersion($test->mtime);
			}],
			'changed on the storage, past Nextcloud' => [static function (self $test): void {
				$test->timeOnStorage = self::SAVED + 30;
			}],
			'the storage cannot say' => [static function (self $test): void {
				$test->timeOnStorage = false;
			}],
			'the version before is an hour older' => [$versions(new StoredVersion(self::SAVED - 3600), new StoredVersion(self::SAVED))],
			'no version before' => [$versions(new StoredVersion(self::SAVED))],
			'only a newer one, from a clock that was ahead' => [$versions(new StoredVersion(self::SAVED), new StoredVersion(self::SAVED + 60))],
			'someone named the content' => [$versions($before, new StoredVersion(self::SAVED, name: 'Sent to the client'))],
			'the content is not in the list' => [$versions($before)],
			'no list, or none that can be read' => [$versions()],
			'nobody to name as the author, and someone else is' => [static function (self $test): void {
				$test->hasUser = false;
			}],
		];
	}

	/** @param \Closure(self): void $change */
	#[DataProvider('reasonsForAVersion')]
	public function testAnythingElseGetsAVersion(\Closure $change): void {
		$change($this);

		$this->assertFalse($this->save());
		$this->assertCount(1, $this->remembered, 'it is the last save of the session all the same');
	}

	/** @return array<string, array{list<StoredVersion>, bool}> */
	public static function stillNoVersion(): array {
		$current = new StoredVersion(self::SAVED);
		return [
			'the version before is just under an hour older' => [[new StoredVersion(self::SAVED - 3599), $current], true],
			'the newest of several counts, in any order' => [[new StoredVersion(self::SAVED - 90), $current, new StoredVersion(self::SAVED - 90_000)], true],
			'an older one has a name' => [[new StoredVersion(self::SAVED - 90, name: 'Draft'), $current], true],
			'nobody to name as the author, and nobody is' => [[new StoredVersion(self::SAVED - 90, author: 'alice'), $current], false],
		];
	}

	/** @param list<StoredVersion> $versions */
	#[DataProvider('stillNoVersion')]
	public function testNeedsNoVersionEither(array $versions, bool $hasUser): void {
		$this->versions = $versions;
		$this->hasUser = $hasUser;

		$this->assertTrue($this->save());
	}

	/** Before the write has the file's lock. What was uploaded would be gone. */
	public function testAnUploadJustBeforeTheWriteGetsAVersion(): void {
		$this->assertFalse($this->save(beforeTheQuestion: function (): void {
			$this->writes++;
		}));
	}

	public function testANameGivenJustBeforeTheWriteStaysOnItsContent(): void {
		$this->assertFalse($this->save(beforeTheQuestion: function (): void {
			$this->versions[1] = new StoredVersion(self::SAVED, name: 'Sent to the client');
		}));
	}

	public function testOnlyTheFileBeingSavedIsLeftWithoutAVersion(): void {
		$folder = $this->createMock(Folder::class);
		$folder->method('getId')->willReturn(self::FILE_ID);
		$this->logger->expects($this->never())->method($this->anything());

		$this->save(beforeTheQuestion: function () use ($folder): void {
			$this->assertFalse($this->sessionVersions->needsNone($this->file(83)));
			$this->assertFalse($this->sessionVersions->needsNone($folder));
		});
	}

	public function testNothingIsLeftOverForALaterWrite(): void {
		$this->sessionVersions->write($this->file(), self::LOCK, static function (): void {
		});

		$this->assertFalse($this->sessionVersions->needsNone($this->file()));
	}

	public function testAFailedWriteIsPassedOnAndLeavesNothing(): void {
		try {
			$this->sessionVersions->write($this->file(), self::LOCK, static fn () => throw new LockedException('report.docx'));
			$this->fail('the write failed');
		} catch (LockedException) {
		}

		$this->assertFalse($this->sessionVersions->needsNone($this->file()));
		$this->assertSame([], $this->remembered);
	}

	/** A session opened before the closing save is stored has the same lock ID. */
	public function testTheClosingSaveCanGoWithoutAVersionButIsNotRemembered(): void {
		$this->assertTrue($this->save(isLast: true));
		$this->assertSame([], $this->remembered);
	}

	/** Then the content isn't this session's. */
	public function testASaveThatSomeoneWroteOverIsNotRemembered(): void {
		$this->sessionVersions->write($this->file(), self::LOCK, function (): void {
			$this->writes += 2;
		});

		$this->assertSame([], $this->remembered);
	}

	/** @return array<string, array{string}> */
	public static function failures(): array {
		return ['the count of writes' => ['count'], 'the last save' => ['lastSave'], 'the version list' => ['versions']];
	}

	#[DataProvider('failures')]
	public function testAnErrorCostsAVersionAndNotTheSave(string $broken): void {
		$this->broken = $broken;
		$this->logger->expects($this->once())->method('error');

		$this->assertFalse($this->save());
		$this->assertSame(self::NOW, $this->mtime, 'written');
	}

	public function testAnErrorWhenTheVersionsAppAsksGivesAVersion(): void {
		$this->assertFalse($this->save(beforeTheQuestion: function (): void {
			$this->broken = 'count';
		}));
		$this->assertSame(self::NOW, $this->mtime, 'written');
	}

	public function testASaveThatCannotBeRememberedIsStillASave(): void {
		$this->broken = 'rememberSave';
		$this->logger->expects($this->once())->method('error');

		$this->save();

		$this->assertSame(self::NOW, $this->mtime, 'written');
	}

	/** The server changed, say. Every save then makes a version, and nobody would notice. */
	public function testSaysSoOnceADayWhenTheVersionsAppDoesNotAsk(): void {
		$this->logger->expects($this->once())->method('warning')->with($this->stringContains('did not ask'));

		for ($i = 0; $i < 2; $i++) {
			$this->sessionVersions->write($this->file(), self::LOCK, static function (): void {
			});
		}
	}

	public function testExpectsNoQuestionWithoutTheVersionsApp(): void {
		$this->hasVersionsApp = false;
		$this->logger->expects($this->never())->method('warning');

		$this->sessionVersions->write($this->file(), self::LOCK, static function (): void {
		});
	}

	/** The versions app keeps no version of one, and doesn't ask. */
	public function testExpectsNoQuestionAboutAnEmptyFile(): void {
		$this->size = 0;
		$this->lastSave = self::SAVED . '-0-7';
		$this->logger->expects($this->never())->method('warning');

		$this->sessionVersions->write($this->file(), self::LOCK, static function (): void {
		});
	}

	/** The list is read from the disk and can be written to. */
	public function testTheListIsOnlyReadForTheSessionsOwnContent(): void {
		$this->lastSave = null;
		$this->versionList->expects($this->never())->method('of');

		$this->save();
	}

	/**
	 * A save during which the versions app asks as it does on a server.
	 *
	 * @param ?\Closure(): void $beforeTheQuestion
	 * @return bool whether it was told that no version is needed
	 */
	private function save(?\Closure $beforeTheQuestion = null, bool $isLast = false): bool {
		$answer = null;
		$this->sessionVersions->write($this->file(), self::LOCK, function () use (&$answer, $beforeTheQuestion): void {
			$beforeTheQuestion?->__invoke();
			$answer = $this->sessionVersions->needsNone($this->file());
			$this->writes++;
			$this->mtime = self::NOW;
		}, $isLast);
		$this->assertIsBool($answer);
		return $answer;
	}

	private function file(int $id = self::FILE_ID): File {
		$file = $this->createMock(File::class);
		$file->method('getId')->willReturn($id);
		$file->method('getSize')->willReturnCallback(fn (): int => $this->size);
		$file->method('getMTime')->willReturnCallback(fn (): int => $this->mtime);
		$storage = $this->createMock(IStorage::class);
		$storage->method('filemtime')->with('files/report.docx')->willReturnCallback(fn (): int|false => $this->timeOnStorage ?? $this->mtime);
		$file->method('getStorage')->willReturn($storage);
		$file->method('getInternalPath')->willReturn('files/report.docx');
		return $file;
	}

	private function unless(string $broken, mixed $value): mixed {
		return $this->broken === $broken ? throw new \RuntimeException($broken . ' failed') : $value;
	}
}
