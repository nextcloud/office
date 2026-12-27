<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Tests\Integration;

use OC\Files\Node\HookConnector;
use OCA\Files_Versions\Events\CreateVersionEvent;
use OCA\Office\Controller\WopiController;
use OCA\Office\Db\WopiLockMapper;
use OCA\Office\Db\WopiMapper;
use OCA\Office\Exception\WopiRequestRefused;
use OCA\Office\Http\AccessTokenReader;
use OCA\Office\Listener\CreateVersionListener;
use OCA\Office\Middleware\WopiGateMiddleware;
use OCA\Office\Service\EncryptionKeyLoader;
use OCA\Office\Service\ExpiredLocks;
use OCA\Office\Service\FilesLockMirror;
use OCA\Office\Service\FileVersion;
use OCA\Office\Service\FolderLock;
use OCA\Office\Service\LogThrottle;
use OCA\Office\Service\ReaderWait;
use OCA\Office\Service\RelativeFileCreator;
use OCA\Office\Service\SaveLock;
use OCA\Office\Service\SessionVersions;
use OCA\Office\Service\Sleeper;
use OCA\Office\Service\VersionList;
use OCA\Office\Service\WopiAddress;
use OCA\Office\Service\WopiFileLocation;
use OCA\Office\Service\WopiSessionAccess;
use OCA\Office\Service\WopiTokenLookup;
use OCA\Office\Tests\Unit\Support\RoutedRequest;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Response;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Files\Cache\IFileAccess;
use OCP\Files\IFilenameValidator;
use OCP\Files\IRootFolder;
use OCP\Files\Lock\ILock;
use OCP\Files\Lock\ILockManager;
use OCP\IAppConfig;
use OCP\IDBConnection;
use OCP\ITempManager;
use OCP\IUserSession;
use OCP\Lock\ILockingProvider;
use OCP\Server;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\LoggerInterface;

/**
 * Two lock requests for one file arriving at the same moment, each at its own web server, with
 * one shared database. Reproduced on one server and without timing: request B runs whole, on a
 * second database connection, right after one of request A's queries on the lock table, and then
 * A carries on. The outcome must be one a single server could give with the requests one after
 * the other.
 */
final class WopiLockRaceTest extends IntegrationTestCase {
	use ConnectionInterleaving;

	/** @var list<int> */
	private array $fileIds = [];

	/** The controller's, if not the server's. */
	private ?LoggerInterface $logger = null;

	protected function tearDown(): void {
		\OC_Hook::clear();
		$this->closeConnections();
		$qb = Server::get(IDBConnection::class)->getQueryBuilder();
		$qb->delete('office_wopi_locks')
			->where($qb->expr()->in('fileid', $qb->createNamedParameter($this->fileIds, IQueryBuilder::PARAM_INT_ARRAY)))
			->executeStatement();
		parent::tearDown();
	}

	/**
	 * The starting lock row, and after how many of A's queries B runs.
	 *
	 * @return array<string, array{bool, int}>
	 */
	public static function startingStates(): array {
		return [
			'no lock on the file' => [false, 1],
			'an expired lock on the file' => [true, 1],
			'no lock on the file, B after two of A\'s queries' => [false, 2],
		];
	}

	#[DataProvider('startingStates')]
	public function testTwoEditorsLockingAtOnceHaveOneWinner(bool $expiredLock, int $afterQueries): void {
		$fileId = $this->newFile();
		if ($expiredLock) {
			$this->insertLock($fileId, 'abandoned-lock', time() - 60);
		}

		[$responseA, $responseB] = $this->interleave(
			$fileId,
			['X-WOPI-Override' => 'LOCK', 'X-WOPI-Lock' => 'lock-a'],
			['X-WOPI-Override' => 'LOCK', 'X-WOPI-Lock' => 'lock-b'],
			$afterQueries,
		);

		$statuses = [$responseA->getStatus(), $responseB->getStatus()];
		sort($statuses);
		$this->assertSame([Http::STATUS_OK, Http::STATUS_CONFLICT], $statuses, 'exactly one editor gets the lock');
		[$winner, $loser] = $responseA->getStatus() === Http::STATUS_OK ? ['lock-a', $responseB] : ['lock-b', $responseA];
		$this->assertSame($winner, $loser->getHeaders()['X-WOPI-Lock'] ?? null, 'the other editor is told who holds the lock');
		$this->assertSame($winner, $this->lockOfRecord($fileId), "the stored lock is the winner's");
	}

	/** @return array<string, array{string}> */
	public static function refreshes(): array {
		return [
			'REFRESH_LOCK' => ['REFRESH_LOCK'],
			'LOCK with the lock already held' => ['LOCK'],
		];
	}

	/**
	 * An editor closing the document unlocks while its periodic refresh is still in flight on
	 * another server: both succeed, and the file must end up unlocked.
	 */
	#[DataProvider('refreshes')]
	public function testUnlockDuringARefreshLeavesTheFileUnlocked(string $refresh): void {
		$fileId = $this->newFile();
		$this->insertLock($fileId, 'lock-a', time() + 600);

		[$responseA, $responseB] = $this->interleave(
			$fileId,
			['X-WOPI-Override' => $refresh, 'X-WOPI-Lock' => 'lock-a'],
			['X-WOPI-Override' => 'UNLOCK', 'X-WOPI-Lock' => 'lock-a'],
		);

		$this->assertSame(Http::STATUS_OK, $responseA->getStatus(), $refresh);
		$this->assertSame(Http::STATUS_OK, $responseB->getStatus(), 'UNLOCK');
		$this->assertNull($this->lockOfRecord($fileId), 'the unlock came last, so no lock is left');
		$this->assertSame(0, $this->officeLocksInFiles($fileId), 'nor in Files');
	}

	/** @return array<string, array{int, bool}> after how many of the save's queries on the lock table the other request runs, and whether that one wins */
	public static function moments(): array {
		return [
			'after the first check' => [1, true],
			'when no lock was found to take over' => [2, true],
			'just before the save locks the file' => [3, true],
			'once the save has locked it' => [4, false],
		];
	}

	/** An empty file may be saved without a lock: whoever gets a lock at that moment keeps the content they locked. */
	#[DataProvider('moments')]
	public function testAnUnlockedSaveNeverWritesUnderALockTakenMeanwhile(int $afterQueries, bool $lockWins): void {
		$fileId = $this->newFile('');
		$contentWhenLocked = null;

		[$save, $lock] = $this->interleave(
			$fileId,
			['X-WOPI-Override' => 'PUT', 'Content-Length' => '5'],
			['X-WOPI-Override' => 'LOCK', 'X-WOPI-Lock' => 'lock-b'],
			$afterQueries,
			function () use (&$contentWhenLocked, $fileId): void {
				$contentWhenLocked = $this->contentOf($fileId);
			},
		);

		if ($lockWins) {
			$this->assertSame(Http::STATUS_OK, $lock->getStatus());
			$this->assertSame($contentWhenLocked, $this->contentOf($fileId), 'nothing is written under the lock');
			$this->assertSame(Http::STATUS_CONFLICT, $save->getStatus());
			$this->assertSame('lock-b', $this->lockOfRecord($fileId));
		} else {
			$this->assertSame([Http::STATUS_CONFLICT, Http::STATUS_OK], [$lock->getStatus(), $save->getStatus()]);
			$this->assertSame('', $lock->getHeaders()['X-WOPI-Lock'] ?? null, "office's own lock is nobody's to use");
			$this->assertSame('saved', $this->contentOf($fileId));
			$this->assertFalse($this->isLocked($fileId), 'the save let go');
		}
	}

	/** @return array<string, array{int, int, int}> after how many of the first save's queries on the lock table the second one runs, and their answers */
	public static function momentsForASecondSave(): array {
		return [
			// The first one finds a document that isn't empty any more.
			'after the first check' => [1, Http::STATUS_CONFLICT, Http::STATUS_OK],
			// The second one is kept out for as long as it tries.
			'when no lock was found to take over' => [2, Http::STATUS_OK, Http::STATUS_SERVICE_UNAVAILABLE],
			'just before the save locks the file' => [3, Http::STATUS_OK, Http::STATUS_SERVICE_UNAVAILABLE],
			'once the save has locked it' => [4, Http::STATUS_OK, Http::STATUS_CONFLICT],
		];
	}

	#[DataProvider('momentsForASecondSave')]
	public function testOfTwoUnlockedSavesAtOnceOneIsWritten(int $afterQueries, int $firstStatus, int $secondStatus): void {
		$fileId = $this->newFile('');
		$headers = ['X-WOPI-Override' => 'PUT', 'Content-Length' => '5'];

		[$first, $second] = $this->interleave($fileId, $headers, $headers, $afterQueries);

		$this->assertSame([$firstStatus, $secondStatus], [$first->getStatus(), $second->getStatus()]);
		$this->assertFalse($this->isLocked($fileId));
	}

	/** Its first query is the lock check, its second takes the lock: what it knows of the file has to be newer than that. */
	public function testASaveSeesWhatWasUploadedJustBeforeItTookTheFile(): void {
		$fileId = $this->newFile('');
		$connection = $this->appConnectionWith([], before: [2 => fn () => $this->fileById($fileId)->putContent('uploaded')]);

		$save = $this->send($connection, $fileId, $this->tokenFor($fileId), ['X-WOPI-Override' => 'PUT', 'Content-Length' => '5']);

		$this->assertSame(Http::STATUS_CONFLICT, $save->getStatus(), 'the file is no longer empty');
		$this->assertSame('uploaded', $this->contentOf($fileId));
	}

	/** @return array<string, array{int}> after how many of the earlier save's queries on the lock table the closing one arrives */
	public static function momentsInASave(): array {
		return [
			'before it looks at the file again' => [1],
			'between its last check and its write' => [2],
			'after it has read what the session saved last' => [3],
		];
	}

	/** Euro-Office sends the closing save without waiting for the answer to an earlier one. */
	#[DataProvider('momentsInASave')]
	public function testAnEarlierSaveIsNeverWrittenOverTheClosingOne(int $afterQueries): void {
		$fileId = $this->newFile();
		$this->insertLock($fileId, 'lock-a', time() + 600);

		[$earlier, $closing] = $this->interleave($fileId, $this->save($fileId, 'earlier'), $this->save($fileId, 'closing', SaveKind::Closing), $afterQueries);

		if ($closing->getStatus() === Http::STATUS_OK) {
			$this->assertSame(Http::STATUS_CONFLICT, $earlier->getStatus());
			$this->assertSame('closing', $this->contentOf($fileId));
		} else {
			// Kept out until the earlier one is done, which here is after all its tries.
			$this->assertSame(Http::STATUS_SERVICE_UNAVAILABLE, $closing->getStatus());
			$this->assertSame(Http::STATUS_OK, $earlier->getStatus());
			$this->assertSame('earlier', $this->contentOf($fileId));
		}
	}

	/** @return array<string, array{?int, bool}> after how many of the save's queries on the lock table the upload ends, and whether what the save replaces is kept */
	public static function momentsForAnUpload(): array {
		return [
			// Control: the save replaces only the session's own content.
			'no upload' => [null, false],
			'after it has read what the session saved last, and before the versions app asks' => [3, true],
		];
	}

	/** Too late for the save to be refused, and nothing keeps an upload out before the write has the file's lock. */
	#[DataProvider('momentsForAnUpload')]
	public function testAnUploadThatASaveReplacesStaysAsAVersion(?int $afterQueries, bool $kept): void {
		$this->skipIfVersionsBecomeUnreadable();
		// The bootstrap clears the server's hooks, without which no write in this process leaves a version.
		Server::get(HookConnector::class)->viewToNode();
		$fileId = $this->newFile();
		$this->fileById($fileId)->touch(time() - 1800);
		$this->insertLock($fileId, 'lock-a', time() + 600);
		$connection = Server::get(IDBConnection::class);
		$this->assertSame(Http::STATUS_OK, $this->send($connection, $fileId, $this->tokenFor($fileId), $this->save($fileId, 'first'))->getStatus());
		$this->assertSame(['a document'], $this->versionsOf($fileId));
		if ($afterQueries !== null) {
			$connection = $this->appConnectionThen(fn () => $this->fileById($fileId)->putContent('uploaded'), $afterQueries);
		}

		$save = $this->send($connection, $fileId, $this->tokenFor($fileId), $this->save($fileId, 'second'));

		$this->assertSame(Http::STATUS_OK, $save->getStatus());
		$this->assertSame('second', $this->contentOf($fileId));
		$this->assertSame($kept, in_array('uploaded', $this->versionsOf($fileId), true));
		$this->assertNotContains('second', $this->versionsOf($fileId));
		if ($afterQueries === null) {
			$this->assertSame(['a document'], $this->versionsOf($fileId));
		}
	}

	/** @return array<string, array{bool, string}> whether someone uploads the file after the timed save, and the warning */
	public static function whatTheClosingSaveDoesNotKnowAbout(): array {
		return [
			'the timed save' => [false, 'Save of file {fileId} replaces another save from the editor that it did not know about'],
			'an upload after it' => [true, 'Save of file {fileId} overwrites a change made outside the editing session'],
		];
	}

	/** Euro-Office sent the closing save before it had the answer to the timed one, so with an old timestamp. */
	#[DataProvider('whatTheClosingSaveDoesNotKnowAbout')]
	public function testTheLogSaysWhatTheClosingSaveReplaced(bool $upload, string $warning): void {
		$this->skipIfVersionsBecomeUnreadable();
		Server::get(HookConnector::class)->viewToNode();
		$fileId = $this->newFile();
		$this->fileById($fileId)->touch(time() - 1800);
		$this->insertLock($fileId, 'lock-a', time() + 600);
		$closing = $this->save($fileId, 'closing', SaveKind::Closing);
		$this->assertSame(Http::STATUS_OK, $this->send(Server::get(IDBConnection::class), $fileId, $this->tokenFor($fileId), $this->save($fileId, 'timed'))->getStatus());
		if ($upload) {
			$this->fileById($fileId)->putContent('uploaded');
		}
		$this->logger = $this->createMock(LoggerInterface::class);
		// Compared afterwards: a mock that complains during the save only turns it into a 500.
		$warnings = [];
		$this->logger->method('warning')->willReturnCallback(static function (string $message) use (&$warnings): void {
			$warnings[] = $message;
		});

		$save = $this->send(Server::get(IDBConnection::class), $fileId, $this->tokenFor($fileId), $closing, Server::get(Sleeper::class));

		$this->assertSame(Http::STATUS_OK, $save->getStatus());
		$this->assertSame([$warning], $warnings);
		$this->assertSame('closing', $this->contentOf($fileId));
		$this->assertContains($upload ? 'uploaded' : 'timed', $this->versionsOf($fileId), 'what it replaced stays as a version');
	}

	/** The newer save has the same lock ID, and the closing one arrived first. */
	#[DataProvider('momentsInASave')]
	public function testANewerSessionsSaveDuringAClosingSaveIsNeverLost(int $afterQueries): void {
		$this->skipIfVersionsBecomeUnreadable();
		Server::get(HookConnector::class)->viewToNode();
		$fileId = $this->newFile();
		$this->fileById($fileId)->touch(time() - 1800);
		$this->insertLock($fileId, 'lock-a', time() + 600);
		$this->assertSame(Http::STATUS_OK, $this->send(Server::get(IDBConnection::class), $fileId, $this->tokenFor($fileId), $this->save($fileId, 'first'))->getStatus());

		$newerSave = $this->save($fileId, 'newer');
		[$closing, $newer] = $this->interleave($fileId, $this->save($fileId, 'first', SaveKind::ClosingUnchanged), $newerSave, $afterQueries, sleeper: Server::get(Sleeper::class));

		$this->assertSame(Http::STATUS_OK, $closing->getStatus());
		$this->assertNotSame(Server::get(FileVersion::class)->of($this->fileById($fileId)), Server::get(WopiLockMapper::class)->lastSave($fileId, 'lock-a'), "the closing save doesn't pass for the newer session's own");
		if ($newer->getStatus() === Http::STATUS_OK) {
			$this->assertContains('newer', $this->versionsOf($fileId));
		} else {
			// Kept out until the closing one is done. The editor sends it again, with the time it knew.
			$this->assertSame(Http::STATUS_SERVICE_UNAVAILABLE, $newer->getStatus());
			$this->assertGreaterThan(1, $afterQueries, 'before that, nothing keeps it out');
			$this->assertSame('first', $this->contentOf($fileId));
			$again = $this->send(Server::get(IDBConnection::class), $fileId, $this->tokenFor($fileId), $newerSave, Server::get(Sleeper::class));
			$this->assertSame(Http::STATUS_OK, $again->getStatus());
			$this->assertSame('newer', $this->contentOf($fileId));
			$this->assertSame(['a document', 'first'], $this->versionsOf($fileId));
		}
	}

	/** @return list<string> what the stored versions hold, oldest first */
	private function versionsOf(int $fileId): array {
		$name = $this->fileById($fileId)->getName() . '.v';
		$versions = [];
		foreach (static::$userFolder->getParent()->get('files_versions')->getDirectoryListing() as $version) {
			if (str_starts_with($version->getName(), $name)) {
				$versions[(int)substr($version->getName(), strlen($name))] = $version->getContent();
			}
		}
		ksort($versions);
		return array_values($versions);
	}

	/** @return array<string, array{int}> during which of the earlier save's pauses the closing one is written */
	public static function pauses(): array {
		return ['the first' => [1], 'the second' => [2], 'the tenth' => [10], 'the last' => [20]];
	}

	#[DataProvider('pauses')]
	public function testAnEarlierSaveGivesUpWhenTheClosingOneIsWrittenDuringItsWait(int $pause): void {
		$fileId = $this->newFile();
		$this->insertLock($fileId, 'lock-a', time() + 600);
		$file = $this->fileById($fileId);
		$file->lock(ILockingProvider::LOCK_SHARED);
		$closing = null;
		$pauses = 0;
		$sleeper = $this->createMock(Sleeper::class);
		$sleeper->method('sleep')->willReturnCallback(function () use (&$pauses, &$closing, $pause, $file, $fileId): void {
			if (++$pauses === $pause) {
				$file->unlock(ILockingProvider::LOCK_SHARED);
				$closing = $this->send($this->newConnection(), $fileId, $this->tokenFor($fileId), $this->save($fileId, 'closing', SaveKind::Closing));
			}
		});

		$earlier = $this->send(Server::get(IDBConnection::class), $fileId, $this->tokenFor($fileId), $this->save($fileId, 'earlier'), $sleeper);

		$this->assertSame(Http::STATUS_OK, $closing?->getStatus());
		$this->assertSame(Http::STATUS_CONFLICT, $earlier->getStatus());
		$this->assertSame('closing', $this->contentOf($fileId));
	}

	/** Between the end of the download and the save's next try: core doesn't rename a file that is being read. */
	public function testAFileRenamedDuringTheWaitIsSavedUnderItsNewName(): void {
		$fileId = $this->newFile();
		$this->insertLock($fileId, 'lock-a', time() + 600);
		$file = $this->fileById($fileId);
		$file->lock(ILockingProvider::LOCK_SHARED);
		$newPath = static::$userFolder->getPath() . '/renamed-' . bin2hex(random_bytes(4)) . '.odt';
		$oldPath = $file->getPath();
		$sleeper = $this->createMock(Sleeper::class);
		$renamed = false;
		// It can be called once more, right before the write: the file is brand new.
		$sleeper->method('sleep')->willReturnCallback(static function () use ($file, $newPath, &$renamed): void {
			if (!$renamed) {
				$renamed = true;
				$file->unlock(ILockingProvider::LOCK_SHARED);
				$file->move($newPath);
			}
		});

		$save = $this->send(Server::get(IDBConnection::class), $fileId, $this->tokenFor($fileId), $this->save($fileId, 'saved'), $sleeper);

		$this->assertSame(Http::STATUS_OK, $save->getStatus());
		$this->assertSame($newPath, $this->fileById($fileId)->getPath());
		$this->assertSame('saved', $this->contentOf($fileId));
		$this->assertFalse(static::$userFolder->nodeExists(basename($oldPath)), 'nothing is written under the old name');
	}

	/** @return array<string, string> the headers of a save from Euro-Office that knows the file as it is now */
	private function save(int $fileId, string $body, SaveKind $kind = SaveKind::Timed): array {
		$editor = EditorProfile::euroOffice();
		return [
			'X-WOPI-Override' => 'PUT',
			'X-WOPI-Lock' => 'lock-a',
			$editor->timestampHeader => gmdate('Y-m-d\TH:i:s.000\Z', $this->fileById($fileId)->getMTime()),
			'Content-Length' => (string)strlen($body),
			'X-Test-Body' => $body,
		] + $editor->saveHeaders($kind);
	}

	/** An editor refused the lock would open the document read-only. */
	public function testALockWaitsForASaveToFinish(): void {
		$fileId = $this->newFile('');
		$saves = $this->saveLock();
		$own = $saves->take($fileId);
		$this->assertNotNull($own);
		$this->assertLessThanOrEqual(time() + 60, Server::get(WopiLockMapper::class)->findByFileId($fileId)?->getExpiry(), 'gone within a minute if PHP dies during the save');
		$sleeper = $this->createMock(Sleeper::class);
		$sleeper->expects($this->once())->method('sleep')->willReturnCallback(static fn () => $saves->release($fileId, $own));

		$lock = $this->send(Server::get(IDBConnection::class), $fileId, $this->tokenFor($fileId), ['X-WOPI-Override' => 'LOCK', 'X-WOPI-Lock' => 'lock-b'], $sleeper);

		$this->assertSame(Http::STATUS_OK, $lock->getStatus());
		$this->assertSame('lock-b', $this->lockOfRecord($fileId));
	}

	/** @return array<string, array{int}> after how many of the LOCK's queries the save ends */
	public static function momentsInALock(): array {
		return [
			'after the LOCK\'s first try to take it' => [3],
			'after its second try' => [5],
		];
	}

	/** Nobody holds the file then, so a refusal would be for nothing. */
	#[DataProvider('momentsInALock')]
	public function testALockIsGrantedWhenASaveEndsInTheMiddleOfIt(int $afterQueries): void {
		$fileId = $this->newFile('');
		$saves = $this->saveLock();
		$own = (string)$saves->take($fileId);
		$connection = $this->appConnectionWith([$afterQueries => static fn () => $saves->release($fileId, $own)]);

		$lock = $this->send($connection, $fileId, $this->tokenFor($fileId), ['X-WOPI-Override' => 'LOCK', 'X-WOPI-Lock' => 'lock-b']);

		$this->assertSame(Http::STATUS_OK, $lock->getStatus());
		$this->assertSame('lock-b', $this->lockOfRecord($fileId));
	}

	/** @return array<string, array{int}> after how many of the LOCK's queries the save runs */
	public static function momentsForAWholeSave(): array {
		return [
			'after the LOCK\'s try to take it' => [3],
			'once the LOCK has found no lock' => [4],
		];
	}

	#[DataProvider('momentsForAWholeSave')]
	public function testALockIsGrantedWhenAWholeSaveRunsInTheMiddleOfIt(int $afterQueries): void {
		$fileId = $this->newFile('');

		[$lock, $save] = $this->interleave(
			$fileId,
			['X-WOPI-Override' => 'LOCK', 'X-WOPI-Lock' => 'lock-b'],
			['X-WOPI-Override' => 'PUT', 'Content-Length' => '5'],
			$afterQueries,
		);

		$this->assertSame([Http::STATUS_OK, Http::STATUS_OK], [$save->getStatus(), $lock->getStatus()]);
		$this->assertSame('saved', $this->contentOf($fileId));
		$this->assertSame('lock-b', $this->lockOfRecord($fileId));
	}

	/** The row must outlive the save: ReleaseExpiredLocksJob needs it to release the ended session's lock in Files. */
	public function testASaveKeepsTheRowOfAnEndedSession(): void {
		$fileId = $this->newFile('');
		$this->insertLock($fileId, 'abandoned-lock', time() - 60);

		$save = $this->send(Server::get(IDBConnection::class), $fileId, $this->tokenFor($fileId), ['X-WOPI-Override' => 'PUT', 'Content-Length' => '5']);

		$this->assertSame(Http::STATUS_OK, $save->getStatus());
		$this->assertFalse($this->isLocked($fileId));
		$this->assertNotNull($this->lockOfRecord($fileId));
	}

	/** @return array<string, array{\Closure(self, IDBConnection, int): void}> what releases an ended session's lock in Files */
	public static function releases(): array {
		return [
			'UNLOCK' => [static function (self $test, IDBConnection $connection, int $fileId): void {
				$unlock = $test->send($connection, $fileId, $test->tokenFor($fileId), ['X-WOPI-Override' => 'UNLOCK', 'X-WOPI-Lock' => 'lock-a']);
				$test->assertSame(Http::STATUS_OK, $unlock->getStatus(), 'UNLOCK');
			}],
			'the job that releases expired locks' => [static function (self $test, IDBConnection $connection, int $fileId): void {
				Server::get(WopiLockMapper::class)->expire($fileId, 'lock-a');
				$locks = new WopiLockMapper($connection, Server::get(ITimeFactory::class));
				(new ExpiredLocks($locks, $test->mirror($locks), Server::get(ITimeFactory::class), Server::get(IAppConfig::class)))->release(null, null);
			}],
		];
	}

	/**
	 * With a save going on that took over the ended session's row. Were its lock taken for a session,
	 * the file would be locked in Files again, with no row left to release it by.
	 *
	 * @param \Closure(self, IDBConnection, int): void $release
	 */
	#[DataProvider('releases')]
	public function testASaveDuringAReleaseLeavesNoLockInFiles(\Closure $release): void {
		$fileId = $this->newFile('');
		$session = $this->send(Server::get(IDBConnection::class), $fileId, $this->tokenFor($fileId), ['X-WOPI-Override' => 'LOCK', 'X-WOPI-Lock' => 'lock-a']);
		$this->assertSame(Http::STATUS_OK, $session->getStatus(), 'LOCK');
		if (Server::get(ILockManager::class)->isLockProviderAvailable()) {
			$this->assertSame(1, $this->officeLocksInFiles($fileId), 'locked in Files for the session');
		}
		$saves = $this->saveLock();
		$own = null;

		$release($this, $this->appConnectionWith([
			1 => static function () use (&$own, $saves, $fileId): void {
				$own = $saves->take($fileId);
			},
			3 => static function () use (&$own, $saves, $fileId): void {
				$saves->release($fileId, (string)$own);
			},
		]), $fileId);

		$this->assertNotNull($own, 'the save had the file');
		$this->assertFalse($this->isLocked($fileId));
		$this->assertSame(0, $this->officeLocksInFiles($fileId));
	}

	private function mirror(WopiLockMapper $locks): FilesLockMirror {
		return new FilesLockMirror(Server::get(ILockManager::class), Server::get(IRootFolder::class), $locks, Server::get(LoggerInterface::class), Server::get(IUserSession::class), Server::get(IFileAccess::class), Server::get(LogThrottle::class));
	}

	private function saveLock(): SaveLock {
		return new SaveLock(Server::get(WopiLockMapper::class), $this->createMock(Sleeper::class), Server::get(LoggerInterface::class));
	}

	private function tokenFor(int $fileId): string {
		return $this->generateToken($this->fileById($fileId))->token();
	}

	private function isLocked(int $fileId): bool {
		$lock = Server::get(WopiLockMapper::class)->findByFileId($fileId);
		return $lock !== null && !$lock->isExpired();
	}

	private function contentOf(int $fileId): string {
		return $this->withKeysOf(static::TEST_USER, static::TEST_PASSWORD, fn (): string => $this->fileById($fileId)->getContent());
	}

	private function fileById(int $fileId): \OCP\Files\File {
		$file = static::$userFolder->getFirstNodeById($fileId);
		$this->assertInstanceOf(\OCP\Files\File::class, $file);
		return $file;
	}

	private function newFile(string $content = 'a document'): int {
		$fileId = $this->createTestFile('lock-race-' . bin2hex(random_bytes(4)) . '.odt', $content)->getId();
		$this->fileIds[] = $fileId;
		return $fileId;
	}

	/**
	 * Send request A with request B run inside it, after A's first query on the lock table or
	 * after $afterQueries of them, each request with its own token.
	 *
	 * @param array<string, string> $headersA
	 * @param array<string, string> $headersB
	 * @param ?\Closure(): void $afterB
	 * @return array{Response, Response}
	 */
	private function interleave(int $fileId, array $headersA, array $headersB, int $afterQueries = 1, ?\Closure $afterB = null, ?Sleeper $sleeper = null): array {
		$file = $this->fileById($fileId);
		$tokenA = $this->generateToken($file)->token();
		$tokenB = $this->generateToken($file)->token();

		$responseB = null;
		$sendB = function () use (&$responseB, $fileId, $tokenB, $headersB, $afterB, $sleeper): void {
			$responseB = $this->send($this->newConnection(), $fileId, $tokenB, $headersB, $sleeper);
			$afterB?->__invoke();
		};
		$responseA = $this->send($this->appConnectionThen($sendB, $afterQueries), $fileId, $tokenA, $headersA, $sleeper);

		$this->assertInstanceOf(Response::class, $responseB, "request B didn't run: request A made no query on the lock table");
		return [$responseA, $responseB];
	}

	/** @param array<string, string> $headers */
	private function send(IDBConnection $connection, int $fileId, string $token, array $headers, ?Sleeper $sleeper = null): Response {
		$request = $this->createMock(RoutedRequest::class);
		$address = $this->wopiFileId($fileId);
		$request->method('__get')->willReturnCallback(static fn (string $name): ?array => $name === 'urlParams' ? ['fileId' => $address] : null);
		$request->method('getParam')->willReturnCallback(static fn (string $name): ?string => match ($name) {
			'access_token' => $token,
			'fileId' => $address,
			default => null,
		});
		$request->method('getHeader')->willReturnCallback(static fn (string $name): string => $headers[$name] ?? '');
		$locks = new WopiLockMapper($connection, Server::get(ITimeFactory::class));
		$sessionVersions = new SessionVersions($locks, Server::get(FileVersion::class), Server::get(VersionList::class), Server::get(IUserSession::class), Server::get(LoggerInterface::class), Server::get(LogThrottle::class));
		// On a server the listener gets the same object as the controller.
		$listener = (new CreateVersionListener($sessionVersions))->handle(...);
		Server::get(IEventDispatcher::class)->addListener(CreateVersionEvent::class, $listener);
		$controller = new class('office', $request, $locks, Server::get(ILockManager::class), $this->logger ?? Server::get(LoggerInterface::class), Server::get(IFilenameValidator::class), Server::get(WopiSessionAccess::class), Server::get(ITempManager::class), Server::get(LogThrottle::class), Server::get(WopiFileLocation::class), Server::get(RelativeFileCreator::class), Server::get(EncryptionKeyLoader::class), Server::get(FolderLock::class), $this->mirror($locks), Server::get(FileVersion::class), new SaveLock($locks, $sleeper ?? $this->createMock(Sleeper::class), Server::get(LoggerInterface::class)), new ReaderWait(Server::get(ILockingProvider::class), $sleeper ?? $this->createMock(Sleeper::class), Server::get(ITimeFactory::class), Server::get(LoggerInterface::class)), $sessionVersions) extends WopiController {
			#[\Override]
			protected function openRequestBody() {
				$body = fopen('php://temp', 'r+b');
				fwrite($body, $this->request->getHeader('X-Test-Body') ?: 'saved');
				rewind($body);
				return $body;
			}
		};
		$accessToken = new AccessTokenReader($request);
		$gate = new WopiGateMiddleware(
			$request,
			$accessToken,
			new WopiTokenLookup($accessToken, Server::get(WopiMapper::class)),
			Server::get(WopiSessionAccess::class),
			Server::get(WopiAddress::class),
			Server::get(LoggerInterface::class),
			Server::get(LogThrottle::class),
		);
		// The request passes the gate as it would over HTTP; only the lock table goes through $connection.
		$action = $headers['X-WOPI-Override'] === 'PUT' ? 'putFile' : 'executeOperation';
		$gate->beforeController($controller, $action);

		try {
			return $controller->$action($fileId);
		} catch (WopiRequestRefused $e) {
			return $gate->afterException($controller, $action, $e);
		} finally {
			Server::get(IEventDispatcher::class)->removeListener(CreateVersionEvent::class, $listener);
		}
	}

	private function insertLock(int $fileId, string $lockId, int $expiry): void {
		$qb = Server::get(IDBConnection::class)->getQueryBuilder();
		$qb->insert('office_wopi_locks')
			->values([
				'fileid' => $qb->createNamedParameter($fileId, IQueryBuilder::PARAM_INT),
				'lock_id' => $qb->createNamedParameter($lockId),
				'expiry' => $qb->createNamedParameter($expiry, IQueryBuilder::PARAM_INT),
			])
			->executeStatement();
	}

	/** Read from files_lock's table: its lock service caches per process, and this one ran both requests. */
	private function officeLocksInFiles(int $fileId): int {
		if (!Server::get(ILockManager::class)->isLockProviderAvailable()) {
			return 0;
		}
		$qb = Server::get(IDBConnection::class)->getQueryBuilder();
		$qb->select($qb->func()->count('*'))
			->from('files_lock')
			->where($qb->expr()->eq('file_id', $qb->createNamedParameter($fileId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('type', $qb->createNamedParameter(ILock::TYPE_APP, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter('office')));
		return (int)$qb->executeQuery()->fetchOne();
	}

	/** The stored lock ID, expired or not, or null without a row. */
	private function lockOfRecord(int $fileId): ?string {
		$qb = Server::get(IDBConnection::class)->getQueryBuilder();
		$qb->select('lock_id')
			->from('office_wopi_locks')
			->where($qb->expr()->eq('fileid', $qb->createNamedParameter($fileId, IQueryBuilder::PARAM_INT)));
		$lockId = $qb->executeQuery()->fetchOne();
		return $lockId === false ? null : (string)$lockId;
	}
}
