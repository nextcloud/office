<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Tests\Unit\Controller;

use OCA\Office\Controller\WopiController;
use OCA\Office\Db\Wopi;
use OCA\Office\Db\WopiLock;
use OCA\Office\Db\WopiLockMapper;
use OCA\Office\Db\WopiMapper;
use OCA\Office\Db\WriteCounts;
use OCA\Office\Exception\ExpiredTokenException;
use OCA\Office\Exception\UnknownTokenException;
use OCA\Office\Http\AccessTokenReader;
use OCA\Office\Middleware\WopiGateMiddleware;
use OCA\Office\Service\DiscoveryService;
use OCA\Office\Service\EncryptionKeyLoader;
use OCA\Office\Service\EncryptionMode;
use OCA\Office\Service\FilesLockMirror;
use OCA\Office\Service\FileVersion;
use OCA\Office\Service\FolderLock;
use OCA\Office\Service\IssuedToken;
use OCA\Office\Service\LogThrottle;
use OCA\Office\Service\ReaderWait;
use OCA\Office\Service\RelativeFileCreator;
use OCA\Office\Service\SaveLock;
use OCA\Office\Service\SessionVersions;
use OCA\Office\Service\Sleeper;
use OCA\Office\Service\VersionList;
use OCA\Office\Service\WopiAccessResolver;
use OCA\Office\Service\WopiFileLocation;
use OCA\Office\Service\WopiSessionAccess;
use OCA\Office\Service\WopiTokenIssuer;
use OCA\Office\Service\WopiTokenLookup;
use OCA\Office\Service\WopiUserScope;
use OCA\Office\Tests\Unit\Support\ArrivingBody;
use OCA\Office\Tests\Unit\Support\EditingState;
use OCA\Office\Tests\Unit\Support\FilesLockTable;
use OCA\Office\Tests\Unit\Support\FullDisk;
use OCA\Office\Tests\Unit\Support\GatedWopiController;
use OCA\Office\Tests\Unit\Support\LoggedErrorKind;
use OCA\Office\Tests\Unit\Support\MemoryCache;
use OCA\Office\Tests\Unit\Support\RoutedRequest;
use OCA\Office\Tests\Unit\Support\StoredSession;
use OCA\Office\Tests\Unit\Support\WopiAddresses;
use OCP\AppFramework\Http;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Constants;
use OCP\Encryption\IManager as IEncryptionManager;
use OCP\Files\Cache\ICache;
use OCP\Files\Cache\IFileAccess;
use OCP\Files\File;
use OCP\Files\FileNameTooLongException;
use OCP\Files\Folder;
use OCP\Files\IFilenameValidator;
use OCP\Files\InvalidCharacterInPathException;
use OCP\Files\InvalidPathException;
use OCP\Files\IRootFolder;
use OCP\Files\ISetupManager;
use OCP\Files\Lock\ILock;
use OCP\Files\Lock\ILockManager;
use OCP\Files\Lock\LockContext;
use OCP\Files\Lock\OwnerLockedException;
use OCP\Files\NotFoundException;
use OCP\Files\NotPermittedException;
use OCP\Files\ReservedWordException;
use OCP\Files\Storage\ISharedStorage;
use OCP\Files\Storage\IStorage;
use OCP\Files\StorageNotAvailableException;
use OCP\IAppConfig;
use OCP\ICacheFactory;
use OCP\IRequest;
use OCP\ITempManager;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\Lock\ILockingProvider;
use OCP\Lock\LockedException;
use OCP\Share\IManager as IShareManager;
use OCP\Share\IShare;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Constraint\Callback;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

final class WopiControllerLockTest extends TestCase {
	use WopiAddresses;

	private IUserSession&MockObject $userSession;
	/** Who the request acts as: files_lock checks saves against them. */
	private ?IUser $actingUser = null;
	/** Encryption with per-user keys: the request then acts as no one. */
	private bool $perUserKeys = false;

	use FilesLockTable;

	private IRootFolder&MockObject $rootFolder;
	private WopiMapper&MockObject $wopiMapper;
	private WopiLockMapper&MockObject $wopiLockMapper;
	private IUserManager&MockObject $userManager;
	private ILockManager&MockObject $lockManager;
	private LoggerInterface&MockObject $logger;
	private LogThrottle $logThrottle;
	private RelativeFileCreator $relativeFiles;
	private Folder&MockObject $homeFolder;
	/** @var array<string, string> What PutRelativeFile created, by name, in the order it did. */
	private array $created = [];
	private ?\Throwable $createThrows = null;
	/** @var list<string> Names nodeExists() reports that are gone by the time get() asks. */
	private array $vanishing = [];
	/** @var list<int> The waits between tries for a held folder, in microseconds. */
	private array $sleeps = [];
	private Sleeper&MockObject $sleeper;
	private ITimeFactory&MockObject $time;

	/** Long after the file was last changed, unless a test says otherwise. */
	private float $now = self::MTIME + 3600;

	private ?\Closure $whileSleeping = null;

	/** New files can be created with content but not written or deleted after: a share with Create and no Edit or Delete. */
	private bool $newFilesCreateOnly = false;
	private ?\Throwable $freeNameThrows = null;
	private ILockingProvider&MockObject $lockingProvider;
	private WopiTokenIssuer&MockObject $tokenIssuer;
	private MemoryCache $throttleCache;
	private IShareManager&MockObject $shareManager;
	/** @var list<File> What the editor's user folder returns for the token's file id. */
	private array $userFolderNodes = [];
	private ?string $lookedUpUid = null;
	private WopiUserScope $userScope;
	/** @var list<string> The acting user being set and the editor's folder being looked up, in order. */
	private array $scopeEvents = [];
	/** @var list<string> Accounts the user scope finds; any other uid is a deleted account. */
	private array $existingUids = ['admin', 'alice', 'bob'];
	/** @var list<string> Accounts that exist but are disabled. */
	private array $disabledUids = [];
	private IUserManager&MockObject $accounts;
	private IFilenameValidator&MockObject $filenameValidator;
	/** @var list<string> */
	private array $tempFiles = [];
	private bool $writable = true;
	private int $writes = 0;
	private bool $encrypted = false;
	private bool $loggedIn = true;
	private LoggerInterface&MockObject $keyLoaderLogger;
	/** What the last PutFile wrote. */
	private ?string $written = null;
	/** What the file's storage answers for free_space(): negative when unknown or unlimited, false on error. */
	private int|float|false $freeSpace = -1;
	private int $size = 1024;
	/** The target storage goes offline: free_space() throws, as the Availability wrapper does. */
	private bool $storageOffline = false;
	/** The lock the file holds, and its modification time: a test changes them while a body arrives. */
	private ?string $heldLock = 'eo-lock';
	/** How many writes find the file locked although it was free just before. */
	private int $lockedOutWrites = 0;
	/** What Files throws when the file is written while someone has locked it there. */
	private ?\Closure $lockedInFiles = null;
	/** @var array{taken: int, released: int} how often a save took the file's own lock, and gave it back */
	private array $lockBalance = ['taken' => 0, 'released' => 0];
	private int $mtime = self::MTIME;
	private WriteCounts&MockObject $writeCounts;
	private int $countedWrites = 7;
	/** Whether a save raises that count, as on a server. */
	private bool $countsSaves = false;
	/** Whether a body from watchedBody() has been read to its end. */
	private bool $bodyRead = false;
	/** @var list<string> Names the admin has forbidden, on top of the server's always-forbidden characters. */
	private array $forbiddenNames = [];
	/** @var list<string> Every name the controller asked the validator about. */
	private array $validatedNames = [];

	protected function setUp(): void {
		$this->writeCounts = $this->createMock(WriteCounts::class);
		$this->writeCounts->method('of')->willReturnCallback(fn (): int => $this->countedWrites);
		$throttleCaches = $this->createMock(ICacheFactory::class);
		$throttleCaches->method('createLocal')->willReturn($this->throttleCache = new MemoryCache());
		$this->logThrottle = new LogThrottle($throttleCaches);
		$this->rootFolder = $this->createMock(IRootFolder::class);
		$this->lockingProvider = $this->createMock(ILockingProvider::class);
		$this->tokenIssuer = $this->createMock(WopiTokenIssuer::class);
		$urlGenerator = $this->createMock(IURLGenerator::class);
		$urlGenerator->method('getWebroot')->willReturn('/nc');
		$urlGenerator->method('linkToRoute')->willReturnCallback(static fn (string $route, array $params): string => '/nc/index.php/' . $route . '/' . $params['fileId']);
		$urlGenerator->method('linkToRouteAbsolute')->willReturnCallback(static fn (string $route, array $params): string => 'http://nc.local/' . $route . '/' . $params['fileId']);
		$discovery = $this->createMock(DiscoveryService::class);
		$discovery->method('editorReachableUrl')->willReturnArgument(0);
		$this->wopiMapper = $this->createMock(WopiMapper::class);
		$this->wopiLockMapper = $this->createMock(WopiLockMapper::class);
		$this->userManager = $this->createMock(IUserManager::class);
		$this->lockManager = $this->createMock(ILockManager::class);
		$this->logger = $this->createMock(LoggerInterface::class);
		$this->keyLoaderLogger = $this->createMock(LoggerInterface::class);
		$this->shareManager = $this->createMock(IShareManager::class);

		// Every user token resolves through the editor's folder; by default it holds an ordinary file.
		$this->userFolderNodes = [$this->fileForRename('report.docx', $this->creatableFolder())];
		$this->userFolderNodes[0]->method('getId')->willReturn(82);
		$userFolder = $this->homeFolder = $this->createMock(Folder::class);
		$userFolder->method('getById')->willReturnCallback(fn (int $id): array => $id === 82 ? $this->userFolderNodes : []);
		$this->rootFolder->method('getUserFolder')->willReturnCallback(function (string $uid) use ($userFolder): Folder {
			$this->lookedUpUid = $uid;
			$this->scopeEvents[] = 'folder:' . $uid;
			return $userFolder;
		});

		$this->accounts = $this->createMock(IUserManager::class);
		$this->accounts->method('get')->willReturnCallback(function (string $uid): ?IUser {
			if (!in_array($uid, $this->existingUids, true)) {
				return null;
			}
			$user = $this->createMock(IUser::class);
			$user->method('getUID')->willReturn($uid);
			$user->method('getDisplayName')->willReturn($uid . '-displayname');
			$user->method('isEnabled')->willReturn(!in_array($uid, $this->disabledUids, true));
			return $user;
		});
		$this->userSession = $this->createMock(IUserSession::class);
		$this->userSession->method('setVolatileActiveUser')->willReturnCallback(function (?IUser $user): void {
			$this->scopeEvents[] = 'actAs:' . ($user?->getUID() ?? 'none');
			$this->actingUser = $user;
		});
		$this->userSession->method('getUser')->willReturnCallback(fn (): ?IUser => $this->actingUser);
		$encryption = $this->createMock(IEncryptionManager::class);
		$encryption->method('isEnabled')->willReturnCallback(fn (): bool => $this->perUserKeys);
		$encryptionConfig = $this->createMock(IAppConfig::class);
		$encryptionConfig->method('getValueBool')->willReturnCallback(fn (string $app, string $key, bool $default = false): bool => $app === 'encryption' && $key === 'useMasterKey' ? !$this->perUserKeys : $default);
		$this->userScope = new WopiUserScope($this->userSession, new EncryptionMode($encryption, $encryptionConfig));

		// Behaves like the server's validator for what these tests touch: '/' and '\\' are always
		// forbidden, as are control characters, plus whatever the admin forbade.
		$this->filenameValidator = $this->createMock(IFilenameValidator::class);
		$this->filenameValidator->method('validateFilename')->willReturnCallback(function (string $name): void {
			$this->validatedNames[] = $name;
			if (strpbrk($name, Constants::FILENAME_INVALID_CHARS) !== false || preg_match('/[\x00-\x1f]/', $name) === 1) {
				throw new InvalidCharacterInPathException();
			}
			// As core: the folder itself and its parent are no file's name.
			if (in_array(trim($name), ['.', '..'], true)) {
				throw new InvalidPathException();
			}
			if (in_array($name, $this->forbiddenNames, true)) {
				throw new ReservedWordException();
			}
			// As core: more than 250 bytes doesn't fit the file cache.
			if (strlen($name) > 250) {
				throw new FileNameTooLongException();
			}
		});
		$this->filenameValidator->method('sanitizeFilename')->willReturnCallback(static fn (string $name): string => str_replace(':', '_', $name));
		$this->sleeper = $this->createMock(Sleeper::class);
		$this->sleeper->method('sleep')->willReturnCallback(function (int $microseconds): void {
			$this->sleeps[] = $microseconds;
			$this->now += $microseconds / 1_000_000;
			$this->whileSleeping?->__invoke();
		});
		$this->time = $this->createMock(ITimeFactory::class);
		$this->time->method('now')->willReturnCallback(fn (): \DateTimeImmutable => new \DateTimeImmutable(sprintf('@%.6F', $this->now)));
		$this->relativeFiles = new RelativeFileCreator($this->rootFolder, new FolderLock($this->lockingProvider, $this->sleeper), $this->filenameValidator, $this->tokenIssuer, $urlGenerator, $discovery, $this->wopiAddress($urlGenerator));

		// Default: simulate a lock provider that just runs the callback (as if
		// the app-level advisory lock was acquired without contention).
		$this->lockManager->method('runInScope')->willReturnCallback(
			function ($lockContext, callable $callback): void {
				$this->lockedInFiles === null ? $callback() : ($this->lockedInFiles)();
			}
		);
	}

	/**
	 * The controller behind the real gate, as the framework runs it.
	 *
	 * @param array<string, string> $headers
	 * @param array<string, mixed> $params
	 */
	private function controller(array $headers, array $params = ['access_token' => 'tok123'], ?\Closure $build = null): GatedWopiController {
		$request = $this->createMock(RoutedRequest::class);
		$request->method('__get')->willReturnCallback(
			static function (string $name) use (&$params): ?array {
				return $name === 'urlParams' ? $params : null;
			}
		);
		$request->method('getHeader')->willReturnCallback(
			static fn (string $name): string => $headers[$name] ?? ''
		);
		$request->method('getParam')->willReturnCallback(
			static function (string $name, mixed $default = null) use (&$params): mixed {
				return $params[$name] ?? $default;
			}
		);

		$build ??= fn (IRequest $request): WopiController => new WopiController('office', $request, $this->wopiLockMapper, $this->lockManager, $this->logger, $this->filenameValidator, $this->sessionAccess(), $this->tempManager(), $this->logThrottle, $this->fileLocation(), $this->relativeFiles, $this->keyLoader(), new FolderLock($this->lockingProvider, $this->sleeper), $this->filesLock(), new FileVersion($this->writeCounts), new SaveLock($this->wopiLockMapper, $this->createMock(Sleeper::class), $this->createMock(LoggerInterface::class)), new ReaderWait($this->lockingProvider, $this->sleeper, $this->time, $this->logger), $this->sessionVersions());
		$accessToken = new AccessTokenReader($request);
		$gate = new WopiGateMiddleware(
			$request,
			$accessToken,
			new WopiTokenLookup($accessToken, $this->wopiMapper),
			$this->sessionAccess(),
			$this->wopiAddress(),
			$this->logger,
			$this->logThrottle,
		);

		return new GatedWopiController($gate, $build($request), static function (string $fileId) use (&$params): void {
			$params['fileId'] = $fileId . '_ocinst';
		});
	}

	private function keyLoader(): EncryptionKeyLoader {
		$userSession = $this->createMock(IUserSession::class);
		$userSession->method('isLoggedIn')->willReturnCallback(fn (): bool => $this->loggedIn);

		return new EncryptionKeyLoader($userSession, $this->keyLoaderLogger);
	}

	private function sessionAccess(): WopiSessionAccess {
		return new WopiSessionAccess(EditingState::on()->availability(), $this->userScope, new WopiAccessResolver($this->rootFolder, $this->shareManager, $this->accounts), $this->createMock(ISetupManager::class));
	}

	/** Hands out real temporary files, and removes any PutFile leaves behind. */
	private function tempManager(): ITempManager&MockObject {
		$tempManager = $this->createMock(ITempManager::class);
		$tempManager->method('getTemporaryFile')->willReturnCallback(function (): string {
			$path = (string)tempnam(sys_get_temp_dir(), 'office-test');
			$this->tempFiles[] = $path;
			return $path;
		});
		return $tempManager;
	}

	protected function tearDown(): void {
		foreach ($this->tempFiles as $path) {
			$this->assertFileDoesNotExist($path, 'PutFile left its spooled body behind');
		}
	}

	/** A folder where every name is free. */
	private function emptyFolder(): Folder&MockObject {
		$folder = $this->folderIn($this->createMock(IStorage::class));
		$folder->method('getNonExistingName')->willReturnArgument(0);
		return $folder;
	}

	private function folderIn(IStorage&MockObject $storage): Folder&MockObject {
		$storage->method('getCache')->willReturn($this->fileCacheOf([]));
		$folder = $this->createMock(Folder::class);
		$folder->method('getId')->willReturn(7);
		$folder->method('isCreatable')->willReturn(true);
		$folder->method('getPath')->willReturn('/admin/files');
		$folder->method('getInternalPath')->willReturn('files');
		$folder->method('getStorage')->willReturn($storage);
		return $folder;
	}

	/** @param array<string, int> $ids file IDs by path */
	private function fileCacheOf(array $ids): ICache {
		$cache = $this->createMock(ICache::class);
		$cache->method('getId')->willReturnCallback(static fn (string $path): int => $ids[$path] ?? -1);
		return $cache;
	}

	private function creatableFolder(): Folder&MockObject {
		$folder = $this->folderIn($this->createMock(IStorage::class));
		$folder->method('get')->willThrowException(new NotFoundException());

		return $folder;
	}

	/** @param array<string, mixed> $overrides */
	private function wopi(array $overrides = []): Wopi {
		$wopi = new Wopi();
		$wopi->setFileid($overrides['fileid'] ?? 82);
		$wopi->setOwnerUid($overrides['ownerUid'] ?? 'admin');
		$wopi->setEditorUid(array_key_exists('editorUid', $overrides) ? $overrides['editorUid'] : 'admin');
		$wopi->setGuestDisplayname(array_key_exists('guestDisplayname', $overrides) ? $overrides['guestDisplayname'] : null);
		$wopi->setServerHost($overrides['serverHost'] ?? 'https://cloud.example/nc/');
		$wopi->setShareToken($overrides['shareToken'] ?? null);

		return StoredSession::issuedWith($wopi, $overrides['canwrite'] ?? true, $overrides['hideDownload'] ?? false, $overrides['token'] ?? 'tok123');
	}

	private function lock(string $lockId): WopiLock {
		$lock = new WopiLock();
		$lock->setFileid(82);
		$lock->setLockId($lockId);
		$lock->setExpiry(time() + 1800);

		return $lock;
	}

	private function fileForRename(string $name, ?Folder $parent = null): File&MockObject {
		$file = $this->createMock(File::class);
		if ($parent !== null) {
			$file->method('getParent')->willReturn($parent);
		}
		// Not reached through a share.
		$file->method('getStorage')->willReturn($this->createMock(IStorage::class));
		$file->method('getName')->willReturn($name);
		$file->method('getPermissions')->willReturn(Constants::PERMISSION_ALL);
		$file->method('isReadable')->willReturn(true);
		$file->method('isUpdateable')->willReturn(true);

		return $file;
	}

	private function mockFileLookup(File $file): void {
		$this->userFolderNodes = [$file];
	}

	private function linkShare(int $permissions, bool $hideDownload = false, ?\OCP\Files\Node $node = null): \OCP\Share\IShare&MockObject {
		$share = $this->createMock(\OCP\Share\IShare::class);
		$share->method('getPermissions')->willReturn($permissions);
		$share->method('getHideDownload')->willReturn($hideDownload);
		$share->method('canSeeContent')->willReturn(true);
		$share->method('canDownload')->willReturn(true);
		$share->method('getNode')->willReturn($node ?? $this->sharedFile());

		return $share;
	}

	private function sharedFile(int $id = 82): File&MockObject {
		$file = $this->fileForRename('report.docx', $this->creatableFolder());
		$file->method('getId')->willReturn($id);
		$file->method('getMTime')->willReturn(1700000000);

		return $file;
	}

	/**
	 * Response::getHeaders() merges in framework defaults (request ID, CSP, the
	 * current user via \OCP\Server::get()), which needs a running Nextcloud
	 * server and isn't available standalone. Read the headers WopiController
	 * itself set via addHeader() directly off the private property instead.
	 */
	private function header(Http\Response $response, string $name): ?string {
		$headers = (new \ReflectionProperty(Http\Response::class, 'headers'))->getValue($response);

		return $headers[$name] ?? null;
	}

	// --- CheckFileInfo lock capability ---

	public function testCheckFileInfoAdvertisesLocksWithoutAnNcLockProvider(): void {
		$this->lockManager->method('isLockProviderAvailable')->willReturn(false);
		$this->wopiMapper->method('getWopiForToken')->willReturn($this->wopi());
		$file = $this->fileForRename('report.docx', $this->creatableFolder());
		$file->method('getId')->willReturn(82);
		$file->method('getSize')->willReturn(1024);
		$file->method('getMTime')->willReturn(1700000000);
		$this->mockFileLookup($file);

		$response = $this->controller([])->checkFileInfo(82);

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertTrue($response->getData()['SupportsLocks']);
	}

	// --- PutFile out-of-band change detection ---

	private const int MTIME = 1700000000;
	private const string MTIME_ISO = '2023-11-14T22:13:20.000Z';
	private const string STALE_ISO = '2023-11-14T22:00:00.000Z';
	private const int SAVED_MTIME = 1700000060;
	/** What Euro-Office 9.3.10 sends with a save it makes by itself (recorded). It leaves out what is false. */
	private const array TIMED_SAVE = ['X-LOOL-WOPI-Timestamp' => self::MTIME_ISO, 'X-LOOL-WOPI-IsModifiedByUser' => 'true', 'X-LOOL-WOPI-IsAutosave' => 'true'];
	/** And on closing, if nothing was typed since the last save. */
	private const array CLOSING_SAVE = ['X-LOOL-WOPI-Timestamp' => self::MTIME_ISO, 'X-LOOL-WOPI-IsExitSave' => 'true'];

	/** The mock's mtime moves to SAVED_MTIME once putContent() runs, like a real write. */
	/**
	 * @param ?bool $expectWrite null to only count writes, in $this->writes
	 * @param ?\Closure(): bool $updateable
	 */
	private function lockedFileForPut(?bool $expectWrite, ?\Closure $updateable = null): File&MockObject {
		$storage = $this->createMock(IStorage::class);
		$storage->method('free_space')->willReturnCallback(function (): int|float|false {
			if ($this->storageOffline) {
				throw self::storageOffline();
			}
			return $this->freeSpace;
		});

		$file = $this->createMock(File::class);
		$file->method('getId')->willReturn(82);
		$file->method('getSize')->willReturnCallback(fn (): int => $this->size);
		$file->method('isEncrypted')->willReturnCallback(fn (): bool => $this->encrypted);
		$file->method('getMTime')->willReturnCallback(fn (): int => $this->mtime);
		$file->method('getStorage')->willReturn($storage);
		$file->method('getInternalPath')->willReturn('files/report.docx');
		$file->method('getPath')->willReturn('/admin/files/report.docx');
		$file->method('getPermissions')->willReturn(Constants::PERMISSION_ALL);
		$file->method('isReadable')->willReturn(true);
		$file->method('isUpdateable')->willReturnCallback($updateable ?? static fn (): bool => true);
		$file->expects(match ($expectWrite) {
			true => $this->once(),
			false => $this->never(),
			null => $this->any(),
		})
			->method('putContent')
			->willReturnCallback(function (mixed $data): void {
				if ($this->lockedOutWrites-- > 0) {
					fread($data, 3);
					throw new LockedException('files/report.docx');
				}
				$this->writes++;
				$this->written = is_resource($data) ? (string)stream_get_contents($data) : (string)$data;
				$this->mtime = self::SAVED_MTIME;
				$this->countedWrites += $this->countsSaves ? 1 : 0;
			});

		$this->wopiMapper->method('getWopiForToken')->willReturn($this->wopi());
		$this->wopiLockMapper->method('findByFileId')->willReturnCallback(fn (): ?WopiLock => $this->heldLock === null ? null : $this->lock($this->heldLock));
		$this->mockFileLookup($file);

		return $file;
	}

	/**
	 * A controller that reads its PutFile body from $openBody.
	 *
	 * @param array<string, string> $headers
	 * @param \Closure(): (resource|false) $openBody
	 */
	private function controllerReading(array $headers, \Closure $openBody): GatedWopiController {
		return $this->controller($headers, build: fn (IRequest $request): WopiController => new class('office', $request, $this->wopiLockMapper, $this->lockManager, $this->logger, $this->filenameValidator, $this->sessionAccess(), $this->tempManager(), $this->logThrottle, $this->fileLocation(), $this->relativeFiles, $this->keyLoader(), new FolderLock($this->lockingProvider, $this->sleeper), $this->filesLock(), new FileVersion($this->writeCounts), new SaveLock($this->wopiLockMapper, $this->createMock(Sleeper::class), $this->createMock(LoggerInterface::class)), new ReaderWait($this->lockingProvider, $this->sleeper, $this->time, $this->logger), $this->sessionVersions(), $openBody) extends WopiController {
			/** @param \Closure(): (resource|false) $openBody */
			public function __construct(
				string $appName,
				IRequest $request,
				WopiLockMapper $wopiLockMapper,
				ILockManager $lockManager,
				LoggerInterface $logger,
				IFilenameValidator $filenameValidator,
				WopiSessionAccess $sessionAccess,
				ITempManager $tempManager,
				LogThrottle $logThrottle,
				WopiFileLocation $fileLocation,
				RelativeFileCreator $relativeFiles,
				EncryptionKeyLoader $encryptionKeyLoader,
				FolderLock $folderLock,
				FilesLockMirror $filesLock,
				FileVersion $fileVersion,
				SaveLock $saveLock,
				ReaderWait $readerWait,
				SessionVersions $sessionVersions,
				private \Closure $openBody,
			) {
				parent::__construct($appName, $request, $wopiLockMapper, $lockManager, $logger, $filenameValidator, $sessionAccess, $tempManager, $logThrottle, $fileLocation, $relativeFiles, $encryptionKeyLoader, $folderLock, $filesLock, $fileVersion, $saveLock, $readerWait, $sessionVersions);
			}

			#[\Override]
			protected function openRequestBody() {
				return ($this->openBody)();
			}
		});
	}

	/**
	 * A body that records, in $this->bodyRead, that its last byte was read.
	 *
	 * @return resource
	 */
	private function watchedBody(string $bytes) {
		return ArrivingBody::open($bytes, function (): void {
			$this->bodyRead = true;
		});
	}

	private function sessionVersions(): SessionVersions {
		return new SessionVersions($this->wopiLockMapper, new FileVersion($this->writeCounts), $this->createMock(VersionList::class), $this->userSession, $this->logger, $this->logThrottle);
	}

	/** @return resource */
	private static function body(string $bytes) {
		$stream = fopen('php://memory', 'w+b');
		self::assertIsResource($stream);
		fwrite($stream, $bytes);
		rewind($stream);
		return $stream;
	}

	/**
	 * A locked save of 'new content'. Its length is left out, as for a chunked upload: these
	 * tests are about what is checked, not how the body arrives.
	 *
	 * @param array<string, string> $headers
	 */
	private function putFile(array $headers): Http\Response {
		return $this->controllerReading(['X-WOPI-Lock' => 'eo-lock'] + $headers, fn () => self::body('new content'))->putFile(82);
	}

	public function testPutFileRejectsStaleCollaboraTimestamp(): void {
		$this->lockedFileForPut(expectWrite: false);

		$response = $this->putFile(['X-COOL-WOPI-Timestamp' => self::STALE_ISO]);

		$this->assertSame(Http::STATUS_CONFLICT, $response->getStatus());
		$this->assertSame(['COOLStatusCode' => 1010], $response->getData());
	}

	/** @return array<string, array{\Closure(): ?string, string}> what looking up the session's last timed save gives, and the warning */
	public static function overwrittenContents(): array {
		$fromOutside = 'Save of file {fileId} overwrites a change made outside the editing session';
		return [
			'the last timed save' => [static fn (): string => self::MTIME . '-1024-7', 'Save of file {fileId} replaces another save from the editor that it did not know about'],
			'something written since that save' => [static fn (): string => self::MTIME . '-1024-6', $fromOutside],
			'no timed save so far' => [static fn (): ?string => null, $fromOutside],
			'the lookup fails' => [static fn () => throw new \RuntimeException('The database is gone'), $fromOutside],
		];
	}

	/** @param \Closure(): ?string $lastSave */
	#[\PHPUnit\Framework\Attributes\DataProvider('overwrittenContents')]
	public function testPutFileWritesStaleEuroOfficeSaveAndLogsTheOverwrite(\Closure $lastSave, string $warning): void {
		// Euro-Office can't recover from a 409 here: it would fail every later save of the session.
		$this->lockedFileForPut(expectWrite: true);
		$this->wopiLockMapper->method('lastSave')->with(82, 'eo-lock')->willReturnCallback($lastSave);
		// Compared afterwards: a mock that complains during the save only turns it into a 500.
		$warnings = [];
		$this->logger->method('warning')->willReturnCallback(static function (string $message) use (&$warnings): void {
			$warnings[] = $message;
		});

		$response = $this->putFile(['X-LOOL-WOPI-Timestamp' => self::STALE_ISO]);

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame([$warning], $warnings);
	}

	public function testAnOverwriteIsStoredAndLoggedWhenWritesCannotBeCounted(): void {
		$this->lockedFileForPut(expectWrite: true);
		$this->writeCounts = $this->createMock(WriteCounts::class);
		$this->writeCounts->method('of')->willThrowException(new \RuntimeException('no database'));
		$warnings = [];
		$this->logger->method('warning')->willReturnCallback(static function (string $message) use (&$warnings): void {
			$warnings[] = $message;
		});

		$this->assertSame(Http::STATUS_OK, $this->putFile(['X-LOOL-WOPI-Timestamp' => self::STALE_ISO])->getStatus());
		$this->assertSame(['Save of file {fileId} overwrites a change made outside the editing session'], $warnings);
	}

	public function testCollaboraTimestampDecidesWhenBothAreSent(): void {
		$this->lockedFileForPut(expectWrite: false);

		$response = $this->putFile(['X-COOL-WOPI-Timestamp' => self::STALE_ISO, 'X-LOOL-WOPI-Timestamp' => self::MTIME_ISO]);

		$this->assertSame(Http::STATUS_CONFLICT, $response->getStatus());
	}

	/** @return array<string, array{string, string}> */
	public static function currentTimestamps(): array {
		return [
			'Euro-Office' => ['X-LOOL-WOPI-Timestamp', self::MTIME_ISO],
			'Collabora' => ['X-COOL-WOPI-Timestamp', self::MTIME_ISO],
			'Collabora, microsecond format' => ['X-COOL-WOPI-Timestamp', '2023-11-14T22:13:20.000000Z'],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('currentTimestamps')]
	public function testPutFileWritesWhenEditorTimestampIsCurrent(string $header, string $timestamp): void {
		$this->lockedFileForPut(expectWrite: true);
		$this->logger->expects($this->never())->method('warning');

		$response = $this->putFile([$header => $timestamp]);

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
	}

	public function testPutFileReturnsTheTimestampOfTheNewContent(): void {
		// Editors take their next X-*-WOPI-Timestamp from this response; returning the pre-write mtime
		// would make the next save look stale.
		$this->lockedFileForPut(expectWrite: true);

		$response = $this->putFile(['X-LOOL-WOPI-Timestamp' => self::MTIME_ISO]);

		$this->assertSame(['LastModifiedTime' => '2023-11-14T22:14:20.000Z'], $response->getData());
		$this->assertSame(self::SAVED_MTIME . '-' . $this->size . '-7', $this->header($response, 'X-WOPI-ItemVersion'));
	}

	/** The document is saved: an error after that must not make the editor think it isn't. */
	public function testPutFileAnswers200WhenTheVersionCannotBeRead(): void {
		$this->lockedFileForPut(expectWrite: true);
		$this->writeCounts = $this->createMock(WriteCounts::class);
		$this->writeCounts->method('of')->willThrowException(new \RuntimeException('no database'));
		$this->logger->expects($this->once())->method('error');

		$response = $this->putFile(['X-LOOL-WOPI-Timestamp' => self::MTIME_ISO]);

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertNull($this->header($response, 'X-WOPI-ItemVersion'));
	}

	public function testAVersionThatCannotBeReadIsAnErrorOnceAnHour(): void {
		$this->lockedFileForPut(expectWrite: null);
		$this->writeCounts = $this->createMock(WriteCounts::class);
		$this->writeCounts->method('of')->willThrowException(new \RuntimeException('no database'));
		$this->logger->expects($this->once())->method('error');
		$this->logger->expects($this->exactly(3))->method('debug')->with($this->stringContains('version of file'));

		$this->putFile([]);
		$this->putFile([]);
	}

	/** Built without its constructor, which needs a running server for its translated message. */
	private static function storageOffline(): StorageNotAvailableException {
		return (new \ReflectionClass(StorageNotAvailableException::class))->newInstanceWithoutConstructor();
	}

	/** An offline storage is the editor's cue to try again later, not a server error. */
	public function testAPutFileOnOfflineStorageIs503(): void {
		$this->lockedFileForPut(expectWrite: false);
		$this->storageOffline = true;

		$status = $this->controllerReading(['X-WOPI-Lock' => 'eo-lock'], fn () => self::body('new content'))->putFile(82)->getStatus();

		$this->assertSame(Http::STATUS_SERVICE_UNAVAILABLE, $status);
	}

	/** @return array<string, array{array<string, string>}> */
	public static function wholeAndRangedReads(): array {
		return [
			'the whole file' => [[]],
			'a range' => [['Range' => 'bytes=0-9']],
		];
	}

	/** @param array<string, string> $headers */
	#[\PHPUnit\Framework\Attributes\DataProvider('wholeAndRangedReads')]
	public function testAGetFileOnOfflineStorageIs503(array $headers): void {
		$this->wopiMapper->method('getWopiForToken')->willReturn($this->wopi());
		$file = $this->createMock(File::class);
		$file->method('getSize')->willReturn(1024);
		$file->method('getPermissions')->willReturn(Constants::PERMISSION_ALL);
		$file->method('isReadable')->willReturn(true);
		$file->method('getStorage')->willReturn($this->createMock(IStorage::class));
		$file->method('fopen')->willThrowException(self::storageOffline());
		$this->mockFileLookup($file);

		// The gated controller takes the route's fileId from the first argument; getFile() itself has none.
		$this->assertSame(Http::STATUS_SERVICE_UNAVAILABLE, $this->controller($headers)->getFile(82)->getStatus());
	}

	/** @return array<string, array{int, array<string, string>, int}> */
	public static function expectedSizes(): array {
		return [
			'larger than expected' => [101, ['X-WOPI-MaxExpectedSize' => '100'], Http::STATUS_PRECONDITION_FAILED],
			'as large as expected' => [100, ['X-WOPI-MaxExpectedSize' => '100'], Http::STATUS_OK],
			'smaller than expected' => [99, ['X-WOPI-MaxExpectedSize' => '100'], Http::STATUS_OK],
			'a byte when none is expected' => [1, ['X-WOPI-MaxExpectedSize' => '0'], Http::STATUS_PRECONDITION_FAILED],
			'an empty file when none is expected' => [0, ['X-WOPI-MaxExpectedSize' => '0'], Http::STATUS_OK],
			'a range of a file larger than expected' => [101, ['X-WOPI-MaxExpectedSize' => '100', 'Range' => 'bytes=0-9'], Http::STATUS_PRECONDITION_FAILED],
			'a range of a file that fits' => [100, ['X-WOPI-MaxExpectedSize' => '100', 'Range' => 'bytes=0-9'], Http::STATUS_PARTIAL_CONTENT],
			// Digits only, as Content-Length is read: leading zeros count as the number they spell.
			'leading zeros' => [101, ['X-WOPI-MaxExpectedSize' => '0100'], Http::STATUS_PRECONDITION_FAILED],
			'the largest integer' => [101, ['X-WOPI-MaxExpectedSize' => (string)PHP_INT_MAX], Http::STATUS_OK],
			'no size given' => [101, [], Http::STATUS_OK],
			'letters' => [101, ['X-WOPI-MaxExpectedSize' => 'abc'], Http::STATUS_OK],
			'negative' => [101, ['X-WOPI-MaxExpectedSize' => '-1'], Http::STATUS_OK],
			'one past the largest integer' => [101, ['X-WOPI-MaxExpectedSize' => '9223372036854775808'], Http::STATUS_OK],
			'far past the largest integer' => [101, ['X-WOPI-MaxExpectedSize' => '99999999999999999999'], Http::STATUS_OK],
			// (int) of a number this long gives 0, which would refuse every file.
			'thousands of digits' => [101, ['X-WOPI-MaxExpectedSize' => str_repeat('9', 5000)], Http::STATUS_OK],
			// A repeated header arrives joined.
			'repeated' => [101, ['X-WOPI-MaxExpectedSize' => '100, 100'], Http::STATUS_OK],
			'surrounding space' => [101, ['X-WOPI-MaxExpectedSize' => ' 100 '], Http::STATUS_OK],
			'a plus sign' => [101, ['X-WOPI-MaxExpectedSize' => '+100'], Http::STATUS_OK],
			'minus zero' => [1, ['X-WOPI-MaxExpectedSize' => '-0'], Http::STATUS_OK],
			'full-width digits' => [101, ['X-WOPI-MaxExpectedSize' => '１００'], Http::STATUS_OK],
			'empty' => [101, ['X-WOPI-MaxExpectedSize' => ''], Http::STATUS_OK],
		];
	}

	/**
	 * A file larger than the editor says it can take is refused before any of it is read. No size,
	 * or one that isn't digits only, means no check.
	 *
	 * @param array<string, string> $headers
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider('expectedSizes')]
	public function testGetFileRefusesOnlyAFileLargerThanAWellFormedExpectedSize(int $size, array $headers, int $status): void {
		$this->wopiMapper->method('getWopiForToken')->willReturn($this->wopi());
		$file = $this->createMock(File::class);
		$file->method('getSize')->willReturn($size);
		$file->method('getPermissions')->willReturn(Constants::PERMISSION_ALL);
		$file->method('isReadable')->willReturn(true);
		$file->method('getStorage')->willReturn($this->createMock(IStorage::class));
		$file->expects($status === Http::STATUS_PRECONDITION_FAILED ? $this->never() : $this->any())->method('fopen')
			->willReturnCallback(static function () use ($size) {
				$body = fopen('php://memory', 'w+b');
				assert(is_resource($body));
				fwrite($body, str_repeat('x', $size));
				rewind($body);
				return $body;
			});
		$this->mockFileLookup($file);

		$response = $this->controller($headers)->getFile(82);

		$this->assertSame($status, $response->getStatus());
	}

	/** A full temporary directory is named as such, not blamed on the editor's request. */
	public function testAFullTemporaryDirectoryLeavesTheDocumentAloneAndSaysSo(): void {
		$this->lockedFileForPut(expectWrite: false);
		$tempManager = $this->createMock(ITempManager::class);
		$tempManager->method('getTemporaryFile')->willReturn(FullDisk::path());
		$this->logger->expects($this->once())->method('error')->with(
			'PutFile for file {fileId} failed',
			$this->callback(static fn (array $context): bool => str_contains($context['exception']->getMessage(), 'copy the PutFile body')),
		);
		$controller = $this->controller(['X-WOPI-Lock' => 'eo-lock'], build: fn (IRequest $request): WopiController => new class('office', $request, $this->wopiLockMapper, $this->lockManager, $this->logger, $this->filenameValidator, $this->sessionAccess(), $tempManager, $this->logThrottle, $this->fileLocation(), $this->relativeFiles, $this->keyLoader(), new FolderLock($this->lockingProvider, $this->sleeper), $this->filesLock(), new FileVersion($this->writeCounts), new SaveLock($this->wopiLockMapper, $this->createMock(Sleeper::class), $this->createMock(LoggerInterface::class)), new ReaderWait($this->lockingProvider, $this->sleeper, $this->time, $this->logger), $this->sessionVersions()) extends WopiController {
			#[\Override]
			protected function openRequestBody() {
				$body = fopen('php://memory', 'w+b');
				assert(is_resource($body));
				fwrite($body, 'new content');
				rewind($body);
				return $body;
			}
		});

		$this->assertSame(Http::STATUS_INTERNAL_SERVER_ERROR, $controller->putFile(82)->getStatus());
	}

	public function testUnreadableRequestBodyLeavesTheDocumentAlone(): void {
		$this->lockedFileForPut(expectWrite: false);
		$controller = $this->controller(['X-WOPI-Lock' => 'eo-lock'], build: fn (IRequest $request): WopiController => new class('office', $request, $this->wopiLockMapper, $this->lockManager, $this->logger, $this->filenameValidator, $this->sessionAccess(), $this->tempManager(), $this->logThrottle, $this->fileLocation(), $this->relativeFiles, $this->keyLoader(), new FolderLock($this->lockingProvider, $this->sleeper), $this->filesLock(), new FileVersion($this->writeCounts), new SaveLock($this->wopiLockMapper, $this->createMock(Sleeper::class), $this->createMock(LoggerInterface::class)), new ReaderWait($this->lockingProvider, $this->sleeper, $this->time, $this->logger), $this->sessionVersions()) extends WopiController {
			#[\Override]
			protected function openRequestBody() {
				return false;
			}
		});

		$this->assertSame(Http::STATUS_INTERNAL_SERVER_ERROR, $controller->putFile(82)->getStatus());
	}

	/**
	 * A PutFile whose body runs $meanwhile once the controller has read its last byte.
	 *
	 * @param array<string, string> $headers
	 * @param \Closure(): void $meanwhile
	 */
	private function putFileWhile(array $headers, \Closure $meanwhile): Http\Response {
		return $this->controllerReading(['X-WOPI-Lock' => 'eo-lock'] + $headers, fn () => ArrivingBody::open('new content', $meanwhile))->putFile(82);
	}

	public function testASaveWaitsForAReaderToFinish(): void {
		$file = $this->lockedFileForPut(expectWrite: true);
		$this->readBy($file, tries: 3);

		$this->assertSame(Http::STATUS_OK, $this->putFile([])->getStatus());
		$this->assertSame('new content', $this->written);
		$this->assertSame([250_000, 250_000, 250_000], $this->sleeps);
		$this->assertSame(1, $this->lockBalance['taken']);
		$this->assertSame($this->lockBalance['taken'], $this->lockBalance['released'], 'the write takes the lock itself');
	}

	/** @return array<string, array{array<string, string>}> */
	public static function allSaves(): array {
		return [
			'Collabora' => [['X-COOL-WOPI-Timestamp' => self::MTIME_ISO]],
			'Euro-Office' => [['X-LOOL-WOPI-Timestamp' => self::MTIME_ISO]],
			'Euro-Office on closing' => [['X-LOOL-WOPI-Timestamp' => self::MTIME_ISO, 'X-LOOL-WOPI-IsExitSave' => 'true']],
		];
	}

	/** @param array<string, string> $headers */
	#[\PHPUnit\Framework\Attributes\DataProvider('allSaves')]
	public function testASaveInTheSecondOfTheLastChangeIsWrittenInTheNext(array $headers): void {
		$this->lockedFileForPut(expectWrite: null);
		$this->now = self::MTIME + 0.3;
		$this->whileSleeping = fn () => $this->assertSame(0, $this->writes, 'nothing is written yet');

		$this->assertSame(Http::STATUS_OK, $this->putFile($headers)->getStatus());
		$this->assertSame([710_000], $this->sleeps);
		$this->assertSame('new content', $this->written);
	}

	/** @return array<string, array{array<string, string>, int, int}> how often the session's last save is looked up and remembered: whose saves can go without a version of what they replace (SessionVersions). With an old timestamp it is looked up once, for the log only */
	public static function savesDuringASession(): array {
		return [
			'a timed save' => [self::TIMED_SAVE, 1, 1],
			'a version that sends "false" too' => [self::TIMED_SAVE + ['X-LOOL-WOPI-IsExitSave' => 'false'], 1, 1],
			'the Save button' => [array_diff_key(self::TIMED_SAVE, ['X-LOOL-WOPI-IsAutosave' => '']), 0, 0],
			'not a timed save, and it says so' => [['X-LOOL-WOPI-IsAutosave' => 'false'] + self::TIMED_SAVE, 0, 0],
			'an odd value for a timed save' => [['X-LOOL-WOPI-IsAutosave' => '1'] + self::TIMED_SAVE, 0, 0],
			'closing, something typed' => [self::CLOSING_SAVE + ['X-LOOL-WOPI-IsModifiedByUser' => 'true'], 0, 0],
			'closing, nothing typed' => [self::CLOSING_SAVE, 1, 0],
			'closing, nothing typed, a version that says so' => [self::CLOSING_SAVE + ['X-LOOL-WOPI-IsModifiedByUser' => 'false'], 1, 0],
			'closing, something typed, spelt otherwise' => [self::CLOSING_SAVE + ['X-LOOL-WOPI-IsModifiedByUser' => 'True'], 0, 0],
			'closing, something typed, as a number' => [self::CLOSING_SAVE + ['X-LOOL-WOPI-IsModifiedByUser' => '1'], 0, 0],
			'closing, something typed, the header sent twice' => [self::CLOSING_SAVE + ['X-LOOL-WOPI-IsModifiedByUser' => 'true, true'], 0, 0],
			'closing, nothing typed, but the timestamp got lost' => [['X-LOOL-WOPI-IsExitSave' => 'true'], 0, 0],
			'closing, nothing typed, but the file is newer' => [['X-LOOL-WOPI-Timestamp' => self::STALE_ISO] + self::CLOSING_SAVE, 1, 0],
			'Collabora closing, sending both kinds' => [self::CLOSING_SAVE + ['X-COOL-WOPI-IsExitSave' => 'true'], 0, 0],
			'a timed save on closing, which 9.3.10 does not send' => [self::TIMED_SAVE + self::CLOSING_SAVE, 0, 0],
			'the headers got lost on the way' => [[], 0, 0],
			'only the timestamp got lost' => [array_diff_key(self::TIMED_SAVE, ['X-LOOL-WOPI-Timestamp' => '']), 0, 0],
			'the file is newer than the editor thinks' => [['X-LOOL-WOPI-Timestamp' => self::STALE_ISO] + self::TIMED_SAVE, 1, 0],
			'the timestamp makes no sense' => [['X-LOOL-WOPI-Timestamp' => 'yesterday-ish'] + self::TIMED_SAVE, 1, 0],
			'Collabora' => [['X-COOL-WOPI-Timestamp' => self::MTIME_ISO, 'X-COOL-WOPI-IsAutosave' => 'true', 'X-COOL-WOPI-IsExitSave' => 'false'], 0, 0],
			'Collabora sending both kinds' => [self::TIMED_SAVE + ['X-COOL-WOPI-IsExitSave' => 'false'], 0, 0],
			'Collabora sending both, only its timestamp' => [self::TIMED_SAVE + ['X-COOL-WOPI-Timestamp' => self::MTIME_ISO], 0, 0],
			'Collabora sending both, only that something was typed' => [self::TIMED_SAVE + ['X-COOL-WOPI-IsModifiedByUser' => 'true'], 0, 0],
			'Collabora overwriting a change, without its timestamp' => [self::TIMED_SAVE + ['X-COOL-WOPI-IsAutosave' => 'true'], 0, 0],
		];
	}

	/** @param array<string, string> $headers */
	#[\PHPUnit\Framework\Attributes\DataProvider('savesDuringASession')]
	public function testOnlySomeSavesFromEuroOfficeCanGoWithoutAVersion(array $headers, int $lookedUp, int $remembered): void {
		$this->lockedFileForPut(expectWrite: true);
		$this->countsSaves = true;
		$this->wopiLockMapper->expects($this->exactly($lookedUp))->method('lastSave')->with(82, 'eo-lock')->willReturn(null);
		$this->wopiLockMapper->expects($this->exactly($remembered))->method('rememberSave')->with(82, 'eo-lock', self::SAVED_MTIME . '-1024-8');

		$this->assertSame(Http::STATUS_OK, $this->putFile($headers)->getStatus());
	}

	/** @return array<string, array{array<string, string>}> */
	public static function savesThatCouldBeEmpty(): array {
		return ['a timed save' => [self::TIMED_SAVE], 'closing, nothing typed' => [self::CLOSING_SAVE]];
	}

	/** @param array<string, string> $headers */
	#[\PHPUnit\Framework\Attributes\DataProvider('savesThatCouldBeEmpty')]
	public function testAnEmptySaveLeavesAVersion(array $headers): void {
		$this->lockedFileForPut(expectWrite: null);
		$this->wopiLockMapper->expects($this->never())->method('lastSave');

		$save = $this->controllerReading(['X-WOPI-Lock' => 'eo-lock', 'Content-Length' => '0'] + $headers, fn () => self::body(''))->putFile(82);

		$this->assertSame(Http::STATUS_OK, $save->getStatus());
		$this->assertSame('', $this->written);
	}

	/** By a save of a session opened since, say. It is written all the same. */
	public function testAClosingSaveOverANewerChangeLeavesAVersion(): void {
		$this->lockedFileForPut(expectWrite: true);
		$this->wopiLockMapper->expects($this->never())->method('lastSave');

		$closing = $this->putFileWhile(self::CLOSING_SAVE, function (): void {
			$this->countedWrites++;
		});

		$this->assertSame(Http::STATUS_OK, $closing->getStatus());
	}

	/** The file can have changed since the first try. */
	public function testTheSecondTryOfASaveDecidesAgainAboutTheVersion(): void {
		$this->lockedFileForPut(expectWrite: null);
		$this->lockedOutWrites = 1;
		$this->wopiLockMapper->expects($this->exactly(2))->method('lastSave')->willReturn(null);

		$this->assertSame(Http::STATUS_OK, $this->putFile(self::TIMED_SAVE)->getStatus());
		$this->assertSame('new content', $this->written);
	}

	/** Office's own lock for it ends with the save, so there is no session to remember it for. */
	public function testASaveOfAnEmptyFileNobodyLockedIsNoSessions(): void {
		$this->lockedFileForPut(expectWrite: null);
		$this->countsSaves = true;
		$this->heldLock = null;
		$this->size = 0;
		$this->wopiLockMapper->expects($this->never())->method('lastSave');
		$this->wopiLockMapper->expects($this->never())->method('rememberSave');

		$this->assertSame(Http::STATUS_OK, $this->putFile(['X-WOPI-Lock' => ''] + self::TIMED_SAVE)->getStatus());
	}

	/** An upload over WebDAV, say: office only keeps other saves out. */
	public function testAFileChangedDuringThatSecondIsOverwrittenByTheClosingSaveOnly(): void {
		$this->lockedFileForPut(expectWrite: null);
		$this->whileSleeping = function (): void {
			$this->countedWrites++;
		};
		[$collabora, $euroOffice, $closing] = array_column(self::allSaves(), 0);

		foreach ([$euroOffice, $closing] as $headers) {
			$this->now = self::MTIME + 0.3;
			$statuses[] = $this->putFile($headers)->getStatus();
			$writes[] = $this->writes;
		}
		$this->assertSame([Http::STATUS_CONFLICT, Http::STATUS_OK], $statuses);
		$this->assertSame([0, 1], $writes);

		$this->mtime = self::MTIME;
		$this->now = self::MTIME + 0.3;
		$this->whileSleeping = function (): void {
			$this->mtime++;
		};
		$this->assertSame(['COOLStatusCode' => 1010], $this->putFile($collabora)->getData());
		$this->assertSame(1, $this->writes);
	}

	public function testTheRightToWriteLostDuringThatSecondRefusesTheSave(): void {
		$mayWrite = true;
		$this->lockedFileForPut(expectWrite: false, updateable: static function () use (&$mayWrite): bool {
			return $mayWrite;
		});
		$this->now = self::MTIME + 0.3;
		$this->whileSleeping = static function () use (&$mayWrite): void {
			$mayWrite = false;
		};

		$this->assertSame(Http::STATUS_FORBIDDEN, $this->putFile([])->getStatus());
	}

	/** Its timestamp has whole seconds, so it still matches. */
	public function testCollaboraIsToldOfAChangeWithinThatSecond(): void {
		$this->lockedFileForPut(expectWrite: false);
		$this->now = self::MTIME + 0.3;
		$this->whileSleeping = function (): void {
			$this->countedWrites++;
		};

		$response = $this->putFile(['X-COOL-WOPI-Timestamp' => self::MTIME_ISO]);

		$this->assertSame([710_000], $this->sleeps);
		$this->assertSame(['COOLStatusCode' => 1010], $response->getData());
	}

	/** The same while it waits for a reader, however long that takes. */
	public function testCollaboraIsToldOfAChangeWithinTheSameSecondDuringTheWait(): void {
		$this->readBy($this->lockedFileForPut(expectWrite: false), tries: 1, meanwhile: function (): void {
			$this->countedWrites++;
		});

		$this->assertSame(['COOLStatusCode' => 1010], $this->putFile(['X-COOL-WOPI-Timestamp' => self::MTIME_ISO])->getData());
	}

	/** There is no version of it to protect. */
	public function testASaveToAnEmptyFileDoesNotWaitForTheNextSecond(): void {
		$this->size = 0;
		$this->lockedFileForPut(expectWrite: true);
		$this->now = self::MTIME + 0.3;

		$this->assertSame(Http::STATUS_OK, $this->putFile([])->getStatus());
		$this->assertSame([], $this->sleeps);
	}

	public function testALockTakenDuringThatSecondRefusesTheSave(): void {
		$this->lockedFileForPut(expectWrite: false);
		$this->now = self::MTIME + 0.3;
		$this->whileSleeping = function (): void {
			$this->heldLock = 'another-session';
		};

		$this->assertSame(Http::STATUS_CONFLICT, $this->putFile([])->getStatus());
	}

	public function testASaveLockedOutAtTheWriteIsCheckedAndWrittenOnceMore(): void {
		$this->lockedFileForPut(expectWrite: null);
		$this->lockedOutWrites = 1;

		$this->assertSame(Http::STATUS_OK, $this->putFile([])->getStatus());
		$this->assertSame('new content', $this->written);
		$this->assertSame(1, $this->writes);
	}

	public function testASaveLockedOutTwiceIsRefused(): void {
		$this->lockedFileForPut(expectWrite: null);
		$this->lockedOutWrites = 2;

		$this->assertSame(Http::STATUS_SERVICE_UNAVAILABLE, $this->putFile([])->getStatus());
		$this->assertSame(0, $this->writes);
	}

	/** That lock can last for days, so the save doesn't wait for it, and the editor isn't told to try again. */
	public function testASaveToAFileLockedInFilesIsAConflictAndNotTriedTwice(): void {
		$this->lockedFileForPut(expectWrite: null);
		$tries = 0;
		$this->lockedInFiles = function () use (&$tries): never {
			$tries++;
			throw new OwnerLockedException($this->userLock('bob'));
		};

		$refused = $this->putFile([]);

		$this->assertSame(Http::STATUS_CONFLICT, $refused->getStatus());
		$this->assertSame('', $this->header($refused, 'X-WOPI-Lock'), 'there, and empty: no changed document, and no WOPI lock');
		$this->assertSame(1, $tries);
		$this->assertSame([], $this->sleeps);
	}

	/** Collabora sends the save again every few seconds while the lock is there. */
	public function testSavesToAFileLockedInFilesWarnOncePerDay(): void {
		$this->lockedFileForPut(expectWrite: null);
		$this->lockedInFiles = fn (): never => throw new OwnerLockedException($this->userLock('bob'));
		$context = LoggedErrorKind::with(['fileId' => 82], LockedException::class, OwnerLockedException::class);
		$this->logger->expects($this->once())->method('warning')->with($this->stringContains('locked in Files'), $context);
		$this->logger->expects($this->once())->method('debug')->with($this->stringContains('locked in Files'), $context);

		$this->assertSame(Http::STATUS_CONFLICT, $this->putFile([])->getStatus());
		$this->assertSame(Http::STATUS_CONFLICT, $this->putFile([])->getStatus());
	}

	/** Its message can be a path, so it isn't used as ours. */
	public function testAnUnexpectedFailureOfASaveIsLoggedWithItsTrace(): void {
		$this->lockedFileForPut(expectWrite: null);
		$failure = new \RuntimeException('/admin/files/report.docx');
		$this->lockedInFiles = static fn (): never => throw $failure;
		$this->logger->expects($this->once())->method('error')->with('PutFile for file {fileId} failed', ['fileId' => 82, 'exception' => $failure]);

		$this->assertSame(Http::STATUS_INTERNAL_SERVER_ERROR, $this->putFile([])->getStatus());
	}

	public function testASaveIsRefusedWithoutAWriteWhenTheReaderTakesTooLong(): void {
		$file = $this->lockedFileForPut(expectWrite: false);
		$this->readBy($file, tries: PHP_INT_MAX);

		$this->assertSame(Http::STATUS_SERVICE_UNAVAILABLE, $this->putFile([])->getStatus());
		$this->assertSame(5_000_000, array_sum($this->sleeps));
	}

	public function testALockTakenDuringTheWaitRefusesTheSave(): void {
		$file = $this->lockedFileForPut(expectWrite: false);
		$this->readBy($file, tries: 1, meanwhile: function (): void {
			$this->heldLock = 'another-session';
		});

		$this->assertSame(Http::STATUS_CONFLICT, $this->putFile([])->getStatus());
	}

	/** @return array<string, array{array<string, string>}> */
	public static function savesWithoutCollaborasTimestamp(): array {
		return [
			'Euro-Office' => [['X-LOOL-WOPI-Timestamp' => self::MTIME_ISO]],
			'no timestamp' => [[]],
		];
	}

	/** @param array<string, string> $headers */
	#[\PHPUnit\Framework\Attributes\DataProvider('savesWithoutCollaborasTimestamp')]
	public function testAFileChangedDuringTheWaitIsNotOverwritten(array $headers): void {
		$file = $this->lockedFileForPut(expectWrite: false);
		$this->readBy($file, tries: 1, meanwhile: function (): void {
			$this->mtime = self::SAVED_MTIME;
		});

		$refused = $this->putFile($headers);

		$this->assertSame(Http::STATUS_CONFLICT, $refused->getStatus());
		$this->assertNull($this->header($refused, 'X-WOPI-Lock'), 'a changed document, not a lock');
	}

	/** @return array<string, array{int, int, int}> which read of the count fails, the file's time after the wait, and the answer */
	public static function readsOfTheCount(): array {
		return [
			'when the save arrives' => [1, self::MTIME, Http::STATUS_OK],
			'when the save arrives, and the file changed' => [1, self::SAVED_MTIME, Http::STATUS_CONFLICT],
			'before the write' => [2, self::MTIME, Http::STATUS_OK],
			'before the write, and the file changed' => [2, self::SAVED_MTIME, Http::STATUS_CONFLICT],
		];
	}

	/** One failed read must not look like a change; a real one still shows in the time. */
	#[\PHPUnit\Framework\Attributes\DataProvider('readsOfTheCount')]
	public function testASaveIsJudgedByTheTimeWhenTheCountCannotBeReadOnce(int $failing, int $mtime, int $status): void {
		$reads = 0;
		$this->writeCounts = $this->createMock(WriteCounts::class);
		$this->writeCounts->method('of')->willReturnCallback(static function () use (&$reads, $failing): int {
			return ++$reads === $failing ? throw new \RuntimeException('no database') : 7;
		});
		$this->readBy($this->lockedFileForPut(expectWrite: null), tries: 1, meanwhile: function () use ($mtime): void {
			$this->mtime = $mtime;
		});

		$this->assertSame($status, $this->putFile([])->getStatus());
	}

	/** As core: the file can't be locked for writing for the first $tries tries. */
	private function readBy(File&MockObject $file, int $tries, ?\Closure $meanwhile = null): void {
		$file->method('lock')->willReturnCallback(function (int $type) use (&$tries, $meanwhile): void {
			$this->assertSame(ILockingProvider::LOCK_EXCLUSIVE, $type);
			if ($tries-- > 0) {
				$meanwhile?->__invoke();
				throw new LockedException('files/report.docx');
			}
			$this->lockBalance['taken']++;
		});
		$file->method('unlock')->willReturnCallback(function (int $type): void {
			$this->assertSame(ILockingProvider::LOCK_SHARED, $type, 'given back as a write does');
			$this->lockBalance['released']++;
		});
	}

	public function testWriteRevokedWhileTheBodyIsCopiedIsRefusedBeforeAnythingIsWritten(): void {
		$this->lockedFileForPut(expectWrite: null, updateable: function (): bool {
			return $this->writable;
		});

		$status = $this->putFileWhile([], function (): void {
			$this->writable = false;
		})->getStatus();

		$this->assertSame(0, $this->writes, 'the file was written');
		$this->assertSame(Http::STATUS_FORBIDDEN, $status);
	}

	public function testASaveWithoutTheLockIsRefusedBeforeItsBodyIsCopied(): void {
		$this->lockedFileForPut(expectWrite: false);
		$this->heldLock = 'another-session';

		$response = $this->putFileWhile([], function (): void {
			$this->bodyRead = true;
		});

		$this->assertFalse($this->bodyRead, 'the whole body was read');
		$this->assertSame(Http::STATUS_CONFLICT, $response->getStatus());
	}

	public function testASaveOfAnUnlockedNonEmptyFileIsRefusedBeforeItsBodyIsCopied(): void {
		$this->lockedFileForPut(expectWrite: false);
		$this->heldLock = null;

		$response = $this->putFileWhile([], function (): void {
			$this->bodyRead = true;
		});

		$this->assertFalse($this->bodyRead, 'the whole body was read');
		$this->assertSame(Http::STATUS_CONFLICT, $response->getStatus());
	}

	public function testALockTakenWhileTheBodyIsCopiedKeepsTheSaveOut(): void {
		$this->lockedFileForPut(expectWrite: null);

		$response = $this->putFileWhile([], function (): void {
			$this->heldLock = 'another-session';
		});

		$this->assertSame(0, $this->writes, 'the file was written');
		$this->assertSame(Http::STATUS_CONFLICT, $response->getStatus());
		$this->assertSame('another-session', $this->header($response, 'X-WOPI-Lock'));
	}

	public function testAFileChangedWhileTheBodyIsCopiedIsNotOverwrittenForCollabora(): void {
		$this->lockedFileForPut(expectWrite: null);

		$response = $this->putFileWhile(['X-COOL-WOPI-Timestamp' => self::MTIME_ISO], function (): void {
			$this->mtime = self::MTIME + 30;
		});

		$this->assertSame(0, $this->writes, 'the file was written');
		$this->assertSame(['COOLStatusCode' => 1010], $response->getData());
	}

	/** @return array<string, array{\Closure(self): void}> */
	public static function changesWhileTheBodyIsCopied(): array {
		return [
			'in another second' => [static function (self $test): void {
				$test->mtime++;
			}],
			'in the same second' => [static function (self $test): void {
				$test->countedWrites++;
			}],
		];
	}

	/** What changed it can be the closing save, which Euro-Office sends without waiting for an earlier one. */
	#[\PHPUnit\Framework\Attributes\DataProvider('changesWhileTheBodyIsCopied')]
	public function testAFileChangedWhileTheBodyIsCopiedIsOverwrittenByTheClosingSaveOnly(\Closure $change): void {
		$this->lockedFileForPut(expectWrite: null);
		$earlier = $this->putFileWhile(self::TIMED_SAVE, fn () => $change($this));
		$this->assertSame(Http::STATUS_CONFLICT, $earlier->getStatus());
		$this->assertSame(0, $this->writes);

		$closing = $this->putFileWhile(self::CLOSING_SAVE + ['X-LOOL-WOPI-IsModifiedByUser' => 'true'], fn () => $change($this));
		$this->assertSame(Http::STATUS_OK, $closing->getStatus());
		$this->assertSame(1, $this->writes);
	}

	/** @param \Closure(self): void $change */
	#[\PHPUnit\Framework\Attributes\DataProvider('changesWhileTheBodyIsCopied')]
	public function testCollaborasClosingSaveIsNotEuroOfficesWhateverHeadersItSends(\Closure $change): void {
		$this->lockedFileForPut(expectWrite: null);

		$closing = $this->putFileWhile(['X-COOL-WOPI-IsExitSave' => 'true', 'X-LOOL-WOPI-IsExitSave' => 'true'], fn () => $change($this));

		$this->assertSame(Http::STATUS_CONFLICT, $closing->getStatus());
		$this->assertSame(0, $this->writes);
	}

	public function testTheBodyThatArrivedIsWhatIsWritten(): void {
		$this->lockedFileForPut(expectWrite: true);

		$status = $this->putFileWhile(['X-COOL-WOPI-Timestamp' => self::MTIME_ISO], static function (): void {
		})->getStatus();

		$this->assertSame(Http::STATUS_OK, $status);
		$this->assertSame('new content', $this->written);
	}

	/**
	 * A non-empty body, with or without its length: an empty one without a length is refused below.
	 *
	 * @return array<string, array{array<string, string>, int|float|false}>
	 */
	public static function wholeBodies(): array {
		return [
			'as long as its Content-Length' => [['Content-Length' => '50'], -1],
			'no Content-Length, unknown free space' => [[], -1],
			'no Content-Length, within the free space' => [[], 50],
			'no Content-Length, free space unreadable' => [[], false],
			'no Content-Length, free space beyond the largest integer' => [[], (float)PHP_INT_MAX * 4],
		];
	}

	/** @param array<string, string> $headers */
	#[\PHPUnit\Framework\Attributes\DataProvider('wholeBodies')]
	public function testTheWholeBodyIsWritten(array $headers, int|float|false $freeSpace): void {
		$this->lockedFileForPut(expectWrite: true);
		$this->freeSpace = $freeSpace;
		$body = str_repeat('0123456789', 5);

		$status = $this->controllerReading(['X-WOPI-Lock' => 'eo-lock'] + $headers, fn () => self::body($body))->putFile(82)->getStatus();

		$this->assertSame(Http::STATUS_OK, $status);
		$this->assertSame($body, $this->written);
	}

	/** @return array<string, array{int|float|false}> */
	public static function freeSpaceReadings(): array {
		return [
			'unknown free space' => [-1, 1024],
			'within the free space' => [50, 1024],
			'free space unreadable' => [false, 1024],
			'free space beyond the largest integer' => [(float)PHP_INT_MAX * 4, 1024],
			// An editor saving into the empty document it was opened on: that save may have been lost too.
			'a document that is still empty' => [-1, 0],
		];
	}

	/**
	 * Without a Content-Length, PHP-FPM and php-cgi hand the script an empty body whatever the
	 * editor sent, so an empty body can't be told from a lost one: it is refused, whatever the document holds.
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider('freeSpaceReadings')]
	public function testAnEmptyBodyWithoutContentLengthDoesNotEmptyADocument(int|float|false $freeSpace, int $size): void {
		$this->lockedFileForPut(expectWrite: false);
		$this->freeSpace = $freeSpace;
		$this->size = $size;

		$status = $this->controllerReading(['X-WOPI-Lock' => 'eo-lock'], fn () => self::body(''))->putFile(82)->getStatus();

		$this->assertSame(Http::STATUS_LENGTH_REQUIRED, $status);
	}

	/** Behind a front end that drops the Content-Length, every save hits this: it is a warning once in five minutes. */
	public function testARepeatedEmptySaveWithoutContentLengthIsLoggedAtDebug(): void {
		$this->lockedFileForPut(expectWrite: false);
		$this->logger->expects($this->once())->method('warning')->with($this->stringContains('without a Content-Length'));
		$this->logger->expects($this->once())->method('debug')->with($this->stringContains('without a Content-Length'));

		foreach ([1, 2] as $save) {
			$this->assertSame(Http::STATUS_LENGTH_REQUIRED, $this->controllerReading(['X-WOPI-Lock' => 'eo-lock'], fn () => self::body(''))->putFile(82)->getStatus());
		}
		// Held back per file, so another file's empty saves are still a warning.
		$this->assertTrue($this->throttleCache->hasKey('wopi-putfile-empty-without-length-82'));
	}

	public function testAnEmptyBodyDeclaredEmptyEmptiesTheDocument(): void {
		$this->lockedFileForPut(expectWrite: true);

		$status = $this->controllerReading(['X-WOPI-Lock' => 'eo-lock', 'Content-Length' => '0'], fn () => self::body(''))->putFile(82)->getStatus();

		$this->assertSame(Http::STATUS_OK, $status);
		$this->assertSame('', $this->written);
	}

	/** @return array<string, array{string}> */
	public static function contentLengthsThatDontMatch(): array {
		return [
			'the body stopped short' => ['100'],
			'the body ran long' => ['10'],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('contentLengthsThatDontMatch')]
	public function testABodyThatDoesNotMatchItsContentLengthIsNotWritten(string $contentLength): void {
		$this->lockedFileForPut(expectWrite: null);

		$status = $this->controllerReading(['X-WOPI-Lock' => 'eo-lock', 'Content-Length' => $contentLength], fn () => self::body(str_repeat('x', 50)))
			->putFile(82)->getStatus();

		$this->assertSame(0, $this->writes, 'the file was written');
		$this->assertSame(Http::STATUS_BAD_REQUEST, $status);
	}

	/** @return array<string, array{string}> */
	public static function contentLengthsThatAreNotALength(): array {
		return [
			'negative' => ['-5'],
			'not a number' => ['abc'],
			'a number with text after it' => ['0abc'],
			'a fraction' => ['1.5'],
			'signed' => ['+5'],
		];
	}

	/** Cast to an integer, 'abc' would read as a declared empty save and empty the document. */
	#[\PHPUnit\Framework\Attributes\DataProvider('contentLengthsThatAreNotALength')]
	public function testAContentLengthThatIsNotALengthIsRefusedBeforeTheBodyIsCopied(string $contentLength): void {
		$this->lockedFileForPut(expectWrite: false);

		$status = $this->controllerReading(['X-WOPI-Lock' => 'eo-lock', 'Content-Length' => $contentLength], fn () => $this->watchedBody(''))->putFile(82)->getStatus();

		$this->assertFalse($this->bodyRead, 'the whole body was read');
		$this->assertSame(Http::STATUS_BAD_REQUEST, $status);
	}

	public function testAContentLengthBeyondTheLargestIntegerIsAnIncompleteBody(): void {
		$this->lockedFileForPut(expectWrite: false);

		$status = $this->controllerReading(['X-WOPI-Lock' => 'eo-lock', 'Content-Length' => '99999999999999999999'], fn () => self::body(str_repeat('x', 50)))
			->putFile(82)->getStatus();

		$this->assertSame(Http::STATUS_BAD_REQUEST, $status);
	}

	public function testABodyDeclaredLargerThanTheFreeSpaceIsRefusedBeforeItIsCopied(): void {
		$this->lockedFileForPut(expectWrite: false);
		$this->freeSpace = 49;

		$status = $this->controllerReading(['X-WOPI-Lock' => 'eo-lock', 'Content-Length' => '50'], fn () => $this->watchedBody(str_repeat('x', 50)))->putFile(82)->getStatus();

		$this->assertFalse($this->bodyRead, 'the whole body was read');
		$this->assertSame(Http::STATUS_INSUFFICIENT_STORAGE, $status);
	}

	public function testABodyThatNoLongerFitsOnceItHasArrivedIsNotWritten(): void {
		$this->lockedFileForPut(expectWrite: false);
		$this->freeSpace = 50;

		$status = $this->controllerReading(['X-WOPI-Lock' => 'eo-lock', 'Content-Length' => '50'], fn () => ArrivingBody::open(str_repeat('x', 50), function (): void {
			$this->freeSpace = 49;
		}))->putFile(82)->getStatus();

		$this->assertSame(Http::STATUS_INSUFFICIENT_STORAGE, $status);
	}

	public function testABodyWithoutContentLengthThatOutgrowsTheFreeSpaceIsNotWritten(): void {
		$this->lockedFileForPut(expectWrite: null);
		$this->freeSpace = 49;

		$status = $this->controllerReading(['X-WOPI-Lock' => 'eo-lock'], fn () => self::body(str_repeat('x', 50)))->putFile(82)->getStatus();

		$this->assertSame(0, $this->writes, 'the file was written');
		$this->assertSame(Http::STATUS_INSUFFICIENT_STORAGE, $status);
	}

	public function testPutFileWithoutTimestampHeaderStillWrites(): void {
		$this->lockedFileForPut(expectWrite: true);

		$this->assertSame(Http::STATUS_OK, $this->putFile([])->getStatus());
	}

	// --- server-side encryption ---

	public function testAnEncryptedFileIsOpenedAndClosedBeforeItIsOverwritten(): void {
		$this->encrypted = true;
		$file = $this->lockedFileForPut(expectWrite: true);
		$old = self::body('old content');
		$file->expects($this->once())->method('fopen')->with('rb')->willReturnCallback(function () use ($old) {
			$this->assertSame(0, $this->writes, 'opened before the write');
			return $old;
		});

		$this->assertSame(Http::STATUS_OK, $this->putFile([])->getStatus());
		$this->assertFalse(is_resource($old), 'closed again');
	}

	public function testASaveOverAFileThatIsNotEncryptedOpensNothing(): void {
		$file = $this->lockedFileForPut(expectWrite: true);
		$file->expects($this->never())->method('fopen');

		$this->assertSame(Http::STATUS_OK, $this->putFile([])->getStatus());
	}

	/** @return iterable<string, array{\Closure(): false, array<string, int>|Callback<array<string, mixed>>}> and what is logged with it */
	public static function failedOpens(): iterable {
		yield 'no stream' => [static fn (): bool => false, ['fileId' => 82]];
		yield 'an exception' => [static fn (): never => throw new \RuntimeException('no key for /admin/files/report.docx'), LoggedErrorKind::with(['fileId' => 82], \RuntimeException::class)];
	}

	/** @param array<string, int>|Callback<array<string, mixed>> $logged */
	#[DataProvider('failedOpens')]
	public function testASaveGoesOnWhenTheFileCannotBeOpenedForItsKey(\Closure $open, array|Callback $logged): void {
		$this->encrypted = true;
		$file = $this->lockedFileForPut(expectWrite: true);
		$file->expects($this->once())->method('fopen')->willReturnCallback($open);
		$this->keyLoaderLogger->expects($this->once())->method('warning')->with($this->anything(), $logged);

		$this->assertSame(Http::STATUS_OK, $this->putFile([])->getStatus());
	}

	public function testASaveOverAFileInUseWhileItIsOpenedForItsKeyIsRefused(): void {
		$this->encrypted = true;
		$file = $this->lockedFileForPut(expectWrite: false);
		// The save's second try included.
		$file->expects($this->exactly(2))->method('fopen')->willThrowException(new LockedException('files/report.docx'));

		$this->assertSame(Http::STATUS_SERVICE_UNAVAILABLE, $this->putFile([])->getStatus());
	}

	public function testASaveWithNoActingUserOpensNothing(): void {
		$this->encrypted = true;
		$this->loggedIn = false;
		$file = $this->lockedFileForPut(expectWrite: true);
		$file->expects($this->never())->method('fopen');

		$this->assertSame(Http::STATUS_OK, $this->putFile([])->getStatus());
	}

	// --- acting user for writes ---

	public function testPutFileRunsAsTheEditorBeforeResolvingTheFile(): void {
		$this->lockedFileForPut(expectWrite: true);

		$this->assertSame(Http::STATUS_OK, $this->putFile([])->getStatus());
		// Once in the gate, and again before the write.
		$this->assertSame(['actAs:admin', 'folder:admin', 'actAs:admin', 'folder:admin'], $this->scopeEvents);
	}

	public function testRenameRunsAsTheEditorBeforeResolvingTheFile(): void {
		$this->wopiMapper->method('getWopiForToken')->willReturn($this->wopi());
		$this->wopiLockMapper->method('findByFileId')->willReturn(null);
		$file = $this->fileForRename('Original.docx');
		$file->method('move')->willReturn($this->fileForRename('Renamed.docx'));
		$parent = $this->emptyFolder();
		$file->method('getParent')->willReturn($parent);
		$this->mockFileLookup($file);

		$response = $this->controller(['X-WOPI-Override' => 'RENAME_FILE', 'X-WOPI-RequestedName' => 'Renamed'])->executeOperation(82);

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		// Twice: again once it holds the folder.
		$this->assertSame(['actAs:admin', 'folder:admin', 'actAs:admin', 'folder:admin'], $this->scopeEvents);
	}

	public function testLinkSessionWriteRunsWithoutActingUser(): void {
		$this->linkSession('bob');
		$this->shareManager->method('getShareByToken')->willReturn($this->linkShare(Constants::PERMISSION_READ | Constants::PERMISSION_UPDATE));
		$this->wopiLockMapper->method('findByFileId')->willReturn(null);

		$response = $this->controller(['X-WOPI-Override' => 'LOCK', 'X-WOPI-Lock' => 'eo-lock'])->executeOperation(82);

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame([], $this->scopeEvents);
	}

	public function testDeletedEditorEndsPutFileBeforeTheFileIsResolved(): void {
		$this->existingUids = [];
		$this->lockedFileForPut(expectWrite: false);

		$this->assertSame(Http::STATUS_NOT_FOUND, $this->putFile([])->getStatus());
		$this->assertSame([], $this->scopeEvents);
	}

	// --- flags CheckFileInfo leaves out ---

	public function testCheckFileInfoDoesNotSendImageInsertOrShareFlags(): void {
		$this->wopiMapper->method('getWopiForToken')->willReturn($this->wopi());
		$this->mockFileLookup($this->sharedFile());

		$data = $this->controller([])->checkFileInfo(82, 'tok123')->getData();

		$this->assertArrayNotHasKey('EnableInsertRemoteImage', $data);
		$this->assertArrayNotHasKey('EnableShare', $data);
	}

	// --- acting user for reads ---

	public function testCheckFileInfoRunsAsTheEditorBeforeResolvingTheFile(): void {
		$this->wopiMapper->method('getWopiForToken')->willReturn($this->wopi());
		$this->mockFileLookup($this->sharedFile());

		$this->assertSame(Http::STATUS_OK, $this->controller([])->checkFileInfo(82)->getStatus());
		$this->assertSame(['actAs:admin', 'folder:admin'], $this->scopeEvents);
	}

	public function testGetFileRunsAsTheEditorBeforeResolvingTheFile(): void {
		$this->wopiMapper->method('getWopiForToken')->willReturn($this->wopi());
		$this->mockFileLookup($this->sharedFile());

		$this->assertSame(Http::STATUS_OK, $this->controller([])->getFile(82)->getStatus());
		$this->assertSame(['actAs:admin', 'folder:admin'], $this->scopeEvents);
	}

	public function testLinkSessionReadRunsWithoutActingUser(): void {
		$this->linkSession('bob');
		$this->shareManager->method('getShareByToken')->willReturn($this->linkShare(Constants::PERMISSION_READ));

		$this->assertSame(Http::STATUS_OK, $this->controller([])->checkFileInfo(82)->getStatus());
		$this->assertSame([], $this->scopeEvents);
	}

	public function testDeletedEditorEndsCheckFileInfoBeforeTheFileIsResolved(): void {
		$this->existingUids = [];
		$this->wopiMapper->method('getWopiForToken')->willReturn($this->wopi());
		$this->mockFileLookup($this->sharedFile());

		$this->assertSame(Http::STATUS_NOT_FOUND, $this->controller([])->checkFileInfo(82)->getStatus());
		$this->assertSame([], $this->scopeEvents);
	}

	// --- Share-link sessions: access follows the live share ---

	private function linkSession(?string $editorUid = null): Wopi {
		$wopi = $this->wopi(['editorUid' => $editorUid, 'guestDisplayname' => 'Visitor', 'shareToken' => 'shareTok']);
		$this->wopiMapper->method('getWopiForToken')->willReturn($wopi);

		return $wopi;
	}

	private function shareIsGone(): void {
		$this->shareManager->method('getShareByToken')->willThrowException(new \OCP\Share\Exceptions\ShareNotFound());
	}

	public function testRevokedShareEndsCheckFileInfo(): void {
		$this->linkSession();
		$this->shareIsGone();

		$this->assertSame(Http::STATUS_NOT_FOUND, $this->controller([])->checkFileInfo(82)->getStatus());
	}

	public function testRevokedShareEndsGetFile(): void {
		$this->linkSession();
		$this->shareIsGone();

		$this->assertSame(Http::STATUS_NOT_FOUND, $this->controller([])->getFile(82)->getStatus());
	}

	public function testRevokedShareEndsPutFile(): void {
		$this->linkSession();
		$this->shareIsGone();

		$this->assertSame(Http::STATUS_NOT_FOUND, $this->controller(['X-WOPI-Lock' => 'eo-lock'])->putFile(82)->getStatus());
	}

	public function testRevokedShareEndsLockOperations(): void {
		$this->linkSession();
		$this->shareIsGone();

		$response = $this->controller(['X-WOPI-Override' => 'LOCK', 'X-WOPI-Lock' => 'eo-lock'])->executeOperation(82);

		$this->assertSame(Http::STATUS_NOT_FOUND, $response->getStatus());
	}

	public function testShareNarrowedToReadOnlyBlocksPutFile(): void {
		$this->linkSession();
		$this->shareManager->method('getShareByToken')->willReturn($this->linkShare(Constants::PERMISSION_READ));

		$this->assertSame(Http::STATUS_FORBIDDEN, $this->controller(['X-WOPI-Lock' => 'eo-lock'])->putFile(82)->getStatus());
	}

	public function testShareNarrowedToReadOnlyBlocksLockOperations(): void {
		$this->linkSession();
		$this->shareManager->method('getShareByToken')->willReturn($this->linkShare(Constants::PERMISSION_READ));

		$response = $this->controller(['X-WOPI-Override' => 'LOCK', 'X-WOPI-Lock' => 'eo-lock'])->executeOperation(82);

		$this->assertSame(Http::STATUS_FORBIDDEN, $response->getStatus());
	}

	public function testShareNarrowedToReadOnlyShowsAsReadOnlyInCheckFileInfo(): void {
		$this->linkSession();
		$this->shareManager->method('getShareByToken')->willReturn($this->linkShare(Constants::PERMISSION_READ, hideDownload: true));

		$data = $this->controller([])->checkFileInfo(82)->getData();

		$this->assertFalse($data['UserCanWrite']);
		$this->assertTrue($data['DisableExport']);
	}

	public function testLoggedInLinkVisitorIsNamedButCannotRenameOrReshare(): void {
		$this->linkSession('bob');
		$this->shareManager->method('getShareByToken')->willReturn($this->linkShare(Constants::PERMISSION_READ | Constants::PERMISSION_UPDATE));

		$data = $this->controller([])->checkFileInfo(82)->getData();

		$this->assertSame('bob', $data['UserId']);
		$this->assertFalse($data['IsAnonymousUser']);
		// The host supports renaming; this session may not.
		$this->assertTrue($data['SupportsRename']);
		$this->assertFalse($data['UserCanRename']);
		$this->assertArrayNotHasKey('EnableShare', $data);
		$this->assertNull($this->lookedUpUid, 'a link session must not resolve through the visitor\'s own folder');
	}

	public function testLoggedInLinkVisitorCannotRenameTheFile(): void {
		$this->linkSession('bob');
		$this->shareManager->method('getShareByToken')->willReturn($this->linkShare(Constants::PERMISSION_READ | Constants::PERMISSION_UPDATE));

		$response = $this->controller(['X-WOPI-Override' => 'RENAME_FILE', 'X-WOPI-RequestedName' => 'Renamed'])->executeOperation(82);

		$this->assertSame(Http::STATUS_FORBIDDEN, $response->getStatus());
	}

	public function testAnonymousLinkVisitorIsAnonymous(): void {
		$this->linkSession();
		$this->shareManager->method('getShareByToken')->willReturn($this->linkShare(Constants::PERMISSION_READ));

		$data = $this->controller([])->checkFileInfo(82)->getData();

		$this->assertTrue($data['IsAnonymousUser']);
		$this->assertSame('Visitor', $data['UserFriendlyName']);
		$this->assertMatchesRegularExpression('/^Guest-[0-9a-f]{8}$/', $data['UserId']);
	}

	/** Editors tell collaborators apart by UserId: a guest keeps one for the session, and another guest has another. */
	public function testAnAnonymousLinkVisitorsIdComesFromTheirSessionAndNotTheToken(): void {
		$sessions = [
			$this->wopi(['editorUid' => null, 'guestDisplayname' => 'Visitor', 'shareToken' => 'shareTok', 'token' => 'first-visitor']),
			$this->wopi(['editorUid' => null, 'guestDisplayname' => 'Visitor', 'shareToken' => 'shareTok', 'token' => 'second-visitor']),
		];
		$this->wopiMapper->method('getWopiForToken')->willReturnCallback(static function () use (&$sessions): Wopi {
			return array_shift($sessions);
		});
		$this->shareManager->method('getShareByToken')->willReturn($this->linkShare(Constants::PERMISSION_READ));

		$first = $this->controller([])->checkFileInfo(82)->getData()['UserId'];
		$second = $this->controller([])->checkFileInfo(82)->getData()['UserId'];

		$this->assertSame('Guest-' . substr(md5(WopiMapper::hash('first-visitor')), 0, 8), $first);
		$this->assertNotSame($first, $second);
		$this->assertStringNotContainsString(substr(md5('first-visitor'), 0, 8), $first, 'derived from the stored hash, not the token');
	}

	// --- executeOperation() dispatch guard ---

	public function testWritingOverridesReturn403WhenTokenCannotWrite(): void {
		$this->wopiMapper->method('getWopiForToken')->willReturn($this->wopi(['canwrite' => false]));

		foreach (['LOCK', 'REFRESH_LOCK', 'RENAME_FILE'] as $override) {
			$controller = $this->controller(['X-WOPI-Override' => $override, 'X-WOPI-Lock' => 'abc', 'X-WOPI-RequestedName' => 'Renamed']);
			$response = $controller->executeOperation(82);
			$this->assertSame(Http::STATUS_FORBIDDEN, $response->getStatus(), "override $override should be 403");
		}
	}

	public function testReadOnlyTokenCanReadButNotReleaseTheLock(): void {
		$this->wopiMapper->method('getWopiForToken')->willReturn($this->wopi(['canwrite' => false]));
		$this->wopiLockMapper->method('findByFileId')->willReturn($this->lock('abc'));
		$this->wopiLockMapper->expects($this->never())->method('expire');

		$getLock = $this->controller(['X-WOPI-Override' => 'GET_LOCK'])->executeOperation(82);
		$unlock = $this->controller(['X-WOPI-Override' => 'UNLOCK', 'X-WOPI-Lock' => 'abc'])->executeOperation(82);

		$this->assertSame(Http::STATUS_OK, $getLock->getStatus());
		$this->assertSame('abc', $this->header($getLock, 'X-WOPI-Lock'));
		$this->assertSame(Http::STATUS_FORBIDDEN, $unlock->getStatus());
		$this->assertNull($this->header($unlock, 'X-WOPI-Lock'), 'a refused UNLOCK names no lock');
	}

	public function testUnknownOverrideReturns501(): void {
		$this->wopiMapper->method('getWopiForToken')->willReturn($this->wopi());

		$controller = $this->controller(['X-WOPI-Override' => 'SOMETHING_ELSE']);
		$response = $controller->executeOperation(82);

		$this->assertSame(Http::STATUS_NOT_IMPLEMENTED, $response->getStatus());
	}

	public function testExecuteOperationReturns404WhenFileIdMismatch(): void {
		$this->wopiMapper->method('getWopiForToken')->willReturn($this->wopi(['fileid' => 82]));

		$controller = $this->controller(['X-WOPI-Override' => 'LOCK', 'X-WOPI-Lock' => 'abc']);
		$response = $controller->executeOperation(999);

		$this->assertSame(Http::STATUS_NOT_FOUND, $response->getStatus());
	}

	public function testExecuteOperationReturns401WhenTokenExpired(): void {
		$this->wopiMapper->method('getWopiForToken')->willThrowException(new ExpiredTokenException('expired'));

		$controller = $this->controller(['X-WOPI-Override' => 'LOCK', 'X-WOPI-Lock' => 'abc']);
		$response = $controller->executeOperation(82);

		$this->assertSame(Http::STATUS_UNAUTHORIZED, $response->getStatus());
	}

	public function testExecuteOperationReturns401WhenTokenUnknown(): void {
		$this->wopiMapper->method('getWopiForToken')->willThrowException(new UnknownTokenException('unknown'));

		$controller = $this->controller(['X-WOPI-Override' => 'LOCK', 'X-WOPI-Lock' => 'abc']);
		$response = $controller->executeOperation(82);

		$this->assertSame(Http::STATUS_UNAUTHORIZED, $response->getStatus());
	}

	// --- LOCK ---

	/** @return array<string, array{array<string, string>}> */
	public static function locksWithTheReservedPrefix(): array {
		return [
			'LOCK' => [[]],
			'LOCK with an old ID' => [['X-WOPI-OldLock' => 'lock-1']],
		];
	}

	/** @param array<string, string> $headers */
	#[DataProvider('locksWithTheReservedPrefix')]
	public function testAnEditorCannotTakeALockThatLooksLikeOfficesOwn(array $headers): void {
		$this->wopiMapper->method('getWopiForToken')->willReturn($this->wopi());
		foreach (['lock', 'relock', 'refresh'] as $method) {
			$this->wopiLockMapper->expects($this->never())->method($method);
		}

		$response = $this->controller(['X-WOPI-Override' => 'LOCK', 'X-WOPI-Lock' => 'office-save:x', ...$headers])->executeOperation(82);

		$this->assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
	}

	public function testLockEmptyIdReturns400(): void {
		$this->wopiMapper->method('getWopiForToken')->willReturn($this->wopi());
		$this->wopiLockMapper->expects($this->never())->method('lock');

		$controller = $this->controller(['X-WOPI-Override' => 'LOCK', 'X-WOPI-Lock' => '']);
		$response = $controller->executeOperation(82);

		$this->assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
	}

	public function testLockFreshReturns200(): void {
		$this->wopiMapper->method('getWopiForToken')->willReturn($this->wopi());
		// Not this session's lock yet.
		$this->wopiLockMapper->method('refresh')->willReturn('');
		$this->wopiLockMapper->expects($this->once())->method('lock')->with(82, 'lock-1')->willReturn(null);

		$controller = $this->controller(['X-WOPI-Override' => 'LOCK', 'X-WOPI-Lock' => 'lock-1']);
		$response = $controller->executeOperation(82);

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
	}

	public function testLockDifferentIdReturns409WithBothHeaders(): void {
		$this->wopiMapper->method('getWopiForToken')->willReturn($this->wopi());
		$this->wopiLockMapper->method('refresh')->willReturn('lock-1');
		$this->wopiLockMapper->method('lock')->with(82, 'lock-2')->willReturn('lock-1');

		$controller = $this->controller(['X-WOPI-Override' => 'LOCK', 'X-WOPI-Lock' => 'lock-2']);
		$response = $controller->executeOperation(82);

		$this->assertSame(Http::STATUS_CONFLICT, $response->getStatus());
		$this->assertSame('lock-1', $this->header($response, 'X-WOPI-Lock'));
		$this->assertNotEmpty($this->header($response, 'X-WOPI-LockFailureReason'));
	}

	public function testUnlockAndRelockValidReturns200(): void {
		$this->wopiMapper->method('getWopiForToken')->willReturn($this->wopi());
		$this->wopiLockMapper->expects($this->once())->method('relock')->with(82, 'old-lock', 'new-lock')->willReturn(null);
		$this->wopiLockMapper->expects($this->never())->method('lock');

		$controller = $this->controller([
			'X-WOPI-Override' => 'LOCK',
			'X-WOPI-Lock' => 'new-lock',
			'X-WOPI-OldLock' => 'old-lock',
		]);
		$response = $controller->executeOperation(82);

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
	}

	public function testUnlockAndRelockWrongOldReturns409(): void {
		$this->wopiMapper->method('getWopiForToken')->willReturn($this->wopi());
		$this->wopiLockMapper->method('relock')->with(82, 'wrong-old-lock', 'new-lock')->willReturn('old-lock');

		$controller = $this->controller([
			'X-WOPI-Override' => 'LOCK',
			'X-WOPI-Lock' => 'new-lock',
			'X-WOPI-OldLock' => 'wrong-old-lock',
		]);
		$response = $controller->executeOperation(82);

		$this->assertSame(Http::STATUS_CONFLICT, $response->getStatus());
		$this->assertSame('old-lock', $this->header($response, 'X-WOPI-Lock'));
	}

	public function testUnlockAndRelockWithNoExistingLockReturns409(): void {
		$this->wopiMapper->method('getWopiForToken')->willReturn($this->wopi());
		$this->wopiLockMapper->method('relock')->willReturn('');

		$controller = $this->controller([
			'X-WOPI-Override' => 'LOCK',
			'X-WOPI-Lock' => 'new-lock',
			'X-WOPI-OldLock' => 'old-lock',
		]);
		$response = $controller->executeOperation(82);

		$this->assertSame(Http::STATUS_CONFLICT, $response->getStatus());
		$this->assertSame('', $this->header($response, 'X-WOPI-Lock'));
	}

	// --- Files lock ---

	public function testALockAlsoLocksTheFileInFiles(): void {
		$this->withFilesLock();
		$this->wopiMapper->method('getWopiForToken')->willReturn($this->wopi());
		$this->wopiLockMapper->method('findByFileId')->willReturn($this->liveLock());
		// Not this session's lock yet.
		$this->wopiLockMapper->method('refresh')->willReturn('');
		$this->wopiLockMapper->method('lock')->willReturn(null);
		$this->lockManager->expects($this->once())->method('lock')->with($this->callback($this->officeLockOnTheFile()));

		$response = $this->controller(['X-WOPI-Override' => 'LOCK', 'X-WOPI-Lock' => 'lock-1'])->executeOperation(82);

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
	}

	public function testALockIsRefusedAndLeavesNoWopiLockWhenFilesHasAnotherLock(): void {
		$this->withFilesLock();
		$this->wopiMapper->method('getWopiForToken')->willReturn($this->wopi());
		// Not this session's lock yet.
		$this->wopiLockMapper->method('refresh')->willReturn('');
		$this->wopiLockMapper->method('lock')->willReturn(null);
		$this->lockManager->method('lock')->willThrowException(new OwnerLockedException($this->userLock('bob')));
		$this->wopiLockMapper->expects($this->once())->method('unlock')->with(82, 'lock-1');

		$response = $this->controller(['X-WOPI-Override' => 'LOCK', 'X-WOPI-Lock' => 'lock-1'])->executeOperation(82);

		$this->assertSame(Http::STATUS_CONFLICT, $response->getStatus());
		$this->assertSame('', $this->header($response, 'X-WOPI-Lock'));
		$this->assertNotEmpty($this->header($response, 'X-WOPI-LockFailureReason'));
	}

	public function testALockOnAFileTheEditorLockedInFilesThemselvesIsGranted(): void {
		$this->withFilesLock();
		$this->wopiMapper->method('getWopiForToken')->willReturn($this->wopi());
		$this->wopiLockMapper->method('findByFileId')->willReturn($this->liveLock());
		// Not this session's lock yet.
		$this->wopiLockMapper->method('refresh')->willReturn('');
		$this->wopiLockMapper->method('lock')->willReturn(null);
		$this->lockManager->method('lock')->willThrowException(new OwnerLockedException($this->userLock('admin')));
		$this->wopiLockMapper->expects($this->never())->method('unlock');

		$response = $this->controller(['X-WOPI-Override' => 'LOCK', 'X-WOPI-Lock' => 'lock-1'])->executeOperation(82);

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
	}

	public function testALockResentWithTheSessionsOwnIdKeepsItWhenFilesHasAnotherLock(): void {
		$this->withFilesLock();
		$this->wopiMapper->method('getWopiForToken')->willReturn($this->wopi());
		$this->wopiLockMapper->method('refresh')->with(82, 'lock-1')->willReturn(null);
		$this->wopiLockMapper->method('findByFileId')->willReturn($this->liveLock());
		$this->wopiLockMapper->expects($this->never())->method('lock');
		$this->lockManager->method('lock')->willThrowException(new OwnerLockedException($this->userLock('bob')));
		$this->wopiLockMapper->expects($this->never())->method('unlock');
		$this->logger->expects($this->once())->method('warning');

		$response = $this->controller(['X-WOPI-Override' => 'LOCK', 'X-WOPI-Lock' => 'lock-1'])->executeOperation(82);

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
	}

	/** files_lock checks a save against the user the request acts as; with per-user keys there is none. */
	public function testWithPerUserKeysTheEditorsOwnFilesLockRefusesTheLock(): void {
		$this->perUserKeys = true;
		$this->withFilesLock();
		$this->wopiMapper->method('getWopiForToken')->willReturn($this->wopi());
		$this->wopiLockMapper->method('refresh')->willReturn('');
		$this->wopiLockMapper->method('lock')->willReturn(null);
		$this->lockManager->method('lock')->willThrowException(new OwnerLockedException($this->userLock('admin')));
		$this->wopiLockMapper->expects($this->once())->method('unlock')->with(82, 'lock-1');

		$response = $this->controller(['X-WOPI-Override' => 'LOCK', 'X-WOPI-Lock' => 'lock-1'])->executeOperation(82);

		$this->assertSame(Http::STATUS_CONFLICT, $response->getStatus());
	}

	public function testALockFilesCannotTakeIsGrantedAndLogged(): void {
		$this->withFilesLock();
		$this->wopiMapper->method('getWopiForToken')->willReturn($this->wopi());
		$this->wopiLockMapper->method('findByFileId')->willReturn($this->liveLock());
		// Not this session's lock yet.
		$this->wopiLockMapper->method('refresh')->willReturn('');
		$this->wopiLockMapper->method('lock')->willReturn(null);
		$this->lockManager->method('lock')->willThrowException(new \RuntimeException('File can only be locked with update permissions.'));
		$this->wopiLockMapper->expects($this->never())->method('unlock');
		$this->logger->expects($this->once())->method('warning');

		$response = $this->controller(['X-WOPI-Override' => 'LOCK', 'X-WOPI-Lock' => 'lock-1'])->executeOperation(82);

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
	}

	public function testAWopiLockConflictLeavesFilesAlone(): void {
		$this->withFilesLock();
		$this->wopiMapper->method('getWopiForToken')->willReturn($this->wopi());
		$this->wopiLockMapper->method('refresh')->willReturn('lock-1');
		$this->wopiLockMapper->method('lock')->willReturn('lock-1');
		$this->lockManager->expects($this->never())->method('lock');

		$response = $this->controller(['X-WOPI-Override' => 'LOCK', 'X-WOPI-Lock' => 'lock-2'])->executeOperation(82);

		$this->assertSame(Http::STATUS_CONFLICT, $response->getStatus());
	}

	/** @return array<string, array{array<string, string>, string}> */
	public static function keptLocks(): array {
		return [
			'REFRESH_LOCK' => [['X-WOPI-Override' => 'REFRESH_LOCK', 'X-WOPI-Lock' => 'lock-1'], 'refresh'],
			'UnlockAndRelock' => [['X-WOPI-Override' => 'LOCK', 'X-WOPI-Lock' => 'lock-2', 'X-WOPI-OldLock' => 'lock-1'], 'relock'],
			'LOCK with the held ID' => [['X-WOPI-Override' => 'LOCK', 'X-WOPI-Lock' => 'lock-1'], 'refresh'],
		];
	}

	/** @param array<string, string> $headers */
	#[DataProvider('keptLocks')]
	public function testAKeptLockKeepsTheFileLockedInFiles(array $headers, string $mapperMethod): void {
		$this->withFilesLock();
		$this->wopiMapper->method('getWopiForToken')->willReturn($this->wopi());
		$this->wopiLockMapper->method($mapperMethod)->willReturn(null);
		$this->wopiLockMapper->method('findByFileId')->willReturn($this->liveLock());
		$this->lockManager->expects($this->never())->method('unlock');
		$this->lockManager->expects($this->once())->method('lock')->with($this->callback($this->officeLockOnTheFile()));

		$response = $this->controller($headers)->executeOperation(82);

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
	}

	public function testAKeptLockLockedInFilesByAnotherUserIsKeptAndLogged(): void {
		$this->withFilesLock();
		$this->wopiMapper->method('getWopiForToken')->willReturn($this->wopi());
		$this->wopiLockMapper->method('refresh')->willReturn(null);
		$this->lockManager->method('lock')->willThrowException(new OwnerLockedException($this->userLock('bob')));
		$this->wopiLockMapper->expects($this->never())->method('unlock');
		$this->logger->expects($this->once())->method('warning');

		$response = $this->controller(['X-WOPI-Override' => 'REFRESH_LOCK', 'X-WOPI-Lock' => 'lock-1'])->executeOperation(82);

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
	}

	public function testUnlockReleasesTheFileInFiles(): void {
		$this->withFilesLock();
		$this->wopiMapper->method('getWopiForToken')->willReturn($this->wopi());
		$this->wopiLockMapper->method('expire')->willReturn(null);
		// UNLOCK has expired the row before releasing, so the release finds it expired: no lock to keep.
		$ended = $this->liveLock();
		$ended->setExpiry(time() - 1);
		$this->wopiLockMapper->method('findByFileId')->willReturn($ended);
		$released = [];
		$this->modelFilesLocks($this->lockManager, function (LockContext $context) use (&$released): void {
			$released[] = ($this->officeLockOnTheFile())($context);
		});
		$this->lockManager->expects($this->never())->method('lock');

		$response = $this->controller(['X-WOPI-Override' => 'UNLOCK', 'X-WOPI-Lock' => 'lock-1'])->executeOperation(82);

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame([true], $released);
	}

	public function testUnlockKeepsTheFileLockedInFilesForALockTakenMeanwhile(): void {
		$this->withFilesLock();
		$this->wopiMapper->method('getWopiForToken')->willReturn($this->wopi());
		$this->wopiLockMapper->method('expire')->willReturn(null);
		$taken = new WopiLock();
		$taken->setFileid(82);
		$taken->setLockId('lock-2');
		$taken->setExpiry(time() + 600);
		$this->wopiLockMapper->method('findByFileId')->willReturn($taken);
		$events = [];
		$this->modelFilesLocks($this->lockManager, function () use (&$events): void {
			$events[] = 'unlock';
		});
		$this->lockManager->method('lock')->willReturnCallback(function () use (&$events): ILock {
			$events[] = 'lock';
			return $this->createMock(ILock::class);
		});

		$this->controller(['X-WOPI-Override' => 'UNLOCK', 'X-WOPI-Lock' => 'lock-1'])->executeOperation(82);

		$this->assertSame(['unlock', 'lock'], $events);
	}

	public function testUnlockRemovesTheRowOnceTheFileIsReleasedInFiles(): void {
		$this->withFilesLock();
		$this->wopiMapper->method('getWopiForToken')->willReturn($this->wopi());
		$this->wopiLockMapper->method('expire')->willReturn(null);
		$this->modelFilesLocks($this->lockManager);
		$this->wopiLockMapper->expects($this->once())->method('deleteExpiredByFileId')->with(82);

		$this->controller(['X-WOPI-Override' => 'UNLOCK', 'X-WOPI-Lock' => 'lock-1'])->executeOperation(82);
	}

	public function testUnlockSucceedsWhenOnlyRemovingTheEndedRowFails(): void {
		// The job removes the row later; a 500 would make the editor retry, and the retry find no lock.
		$this->withFilesLock();
		$this->wopiMapper->method('getWopiForToken')->willReturn($this->wopi());
		$this->wopiLockMapper->method('expire')->willReturn(null);
		$this->modelFilesLocks($this->lockManager);
		$this->wopiLockMapper->expects($this->once())->method('deleteExpiredByFileId')->willThrowException(new \RuntimeException('database gone'));
		$this->logger->expects($this->once())->method('warning');

		$response = $this->controller(['X-WOPI-Override' => 'UNLOCK', 'X-WOPI-Lock' => 'lock-1'])->executeOperation(82);

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
	}

	public function testUnlockKeepsTheExpiredRowWhenTheFilesLockCanNotBeReleased(): void {
		$this->withFilesLock();
		$this->wopiMapper->method('getWopiForToken')->willReturn($this->wopi());
		$this->wopiLockMapper->method('expire')->willReturn(null);
		$this->lockManager->method('getLocks')->willReturn([$this->filesLockOfThisApp()]);
		$this->lockManager->method('unlock')->willThrowException(new \RuntimeException('database gone'));
		$this->wopiLockMapper->expects($this->never())->method('deleteExpiredByFileId');

		$response = $this->controller(['X-WOPI-Override' => 'UNLOCK', 'X-WOPI-Lock' => 'lock-1'])->executeOperation(82);

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
	}

	public function testAMismatchedUnlockLeavesFilesAlone(): void {
		$this->withFilesLock();
		$this->wopiMapper->method('getWopiForToken')->willReturn($this->wopi());
		$this->wopiLockMapper->method('expire')->willReturn('lock-2');
		$this->lockManager->expects($this->never())->method('unlock');

		$response = $this->controller(['X-WOPI-Override' => 'UNLOCK', 'X-WOPI-Lock' => 'lock-1'])->executeOperation(82);

		$this->assertSame(Http::STATUS_CONFLICT, $response->getStatus());
	}

	public function testWithoutALockProviderFilesIsLeftAlone(): void {
		$this->lockManager->method('isLockProviderAvailable')->willReturn(false);
		$this->wopiMapper->method('getWopiForToken')->willReturn($this->wopi());
		// Not this session's lock yet.
		$this->wopiLockMapper->method('refresh')->willReturn('');
		$this->wopiLockMapper->method('lock')->willReturn(null);
		$this->wopiLockMapper->method('expire')->willReturn(null);
		$this->lockManager->expects($this->never())->method('lock');
		$this->lockManager->expects($this->never())->method('unlock');

		$this->assertSame(Http::STATUS_OK, $this->controller(['X-WOPI-Override' => 'LOCK', 'X-WOPI-Lock' => 'lock-1'])->executeOperation(82)->getStatus());
		$this->assertSame(Http::STATUS_OK, $this->controller(['X-WOPI-Override' => 'UNLOCK', 'X-WOPI-Lock' => 'lock-1'])->executeOperation(82)->getStatus());
	}

	// --- UNLOCK ---

	public function testUnlockOkReturns200(): void {
		$this->wopiMapper->method('getWopiForToken')->willReturn($this->wopi());
		$this->wopiLockMapper->expects($this->once())->method('expire')->with(82, 'lock-1')->willReturn(null);

		$controller = $this->controller(['X-WOPI-Override' => 'UNLOCK', 'X-WOPI-Lock' => 'lock-1']);
		$response = $controller->executeOperation(82);

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
	}

	public function testUnlockEmptyIdReturns400(): void {
		$this->wopiMapper->method('getWopiForToken')->willReturn($this->wopi());

		$controller = $this->controller(['X-WOPI-Override' => 'UNLOCK', 'X-WOPI-Lock' => '']);
		$response = $controller->executeOperation(82);

		$this->assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
	}

	public function testUnlockWrongIdReturns409(): void {
		$this->wopiMapper->method('getWopiForToken')->willReturn($this->wopi());
		$this->wopiLockMapper->method('expire')->with(82, 'lock-2')->willReturn('lock-1');

		$controller = $this->controller(['X-WOPI-Override' => 'UNLOCK', 'X-WOPI-Lock' => 'lock-2']);
		$response = $controller->executeOperation(82);

		$this->assertSame(Http::STATUS_CONFLICT, $response->getStatus());
		$this->assertSame('lock-1', $this->header($response, 'X-WOPI-Lock'));
	}

	public function testUnlockWithNoExistingLockReturns409(): void {
		$this->wopiMapper->method('getWopiForToken')->willReturn($this->wopi());
		$this->wopiLockMapper->method('expire')->willReturn('');

		$controller = $this->controller(['X-WOPI-Override' => 'UNLOCK', 'X-WOPI-Lock' => 'lock-1']);
		$response = $controller->executeOperation(82);

		$this->assertSame(Http::STATUS_CONFLICT, $response->getStatus());
		$this->assertSame('', $this->header($response, 'X-WOPI-Lock'));
	}

	// --- REFRESH_LOCK ---

	public function testARenewalOfAFileSomeoneElseLockedInFilesIsAWarningOnlyTheFirstTime(): void {
		$this->withFilesLock();
		$this->wopiMapper->method('getWopiForToken')->willReturn($this->wopi());
		$this->wopiLockMapper->method('refresh')->willReturn(null);
		$this->lockManager->method('lock')->willThrowException(new OwnerLockedException($this->userLock('bob')));
		$this->logger->expects($this->once())->method('warning');
		$this->logger->expects($this->once())->method('debug');

		foreach ([1, 2] as $renewal) {
			$response = $this->controller(['X-WOPI-Override' => 'REFRESH_LOCK', 'X-WOPI-Lock' => 'lock-1'])->executeOperation(82);
			$this->assertSame(Http::STATUS_OK, $response->getStatus(), 'renewal ' . $renewal);
		}
	}

	public function testRefreshLockOkReturns200(): void {
		$this->wopiMapper->method('getWopiForToken')->willReturn($this->wopi());
		$this->wopiLockMapper->expects($this->once())->method('refresh')->with(82, 'lock-1')->willReturn(null);

		$controller = $this->controller(['X-WOPI-Override' => 'REFRESH_LOCK', 'X-WOPI-Lock' => 'lock-1']);
		$response = $controller->executeOperation(82);

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
	}

	public function testRefreshLockEmptyIdReturns400(): void {
		$this->wopiMapper->method('getWopiForToken')->willReturn($this->wopi());

		$controller = $this->controller(['X-WOPI-Override' => 'REFRESH_LOCK', 'X-WOPI-Lock' => '']);
		$response = $controller->executeOperation(82);

		$this->assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
	}

	public function testRefreshLockMismatchReturns409(): void {
		$this->wopiMapper->method('getWopiForToken')->willReturn($this->wopi());
		$this->wopiLockMapper->method('refresh')->with(82, 'lock-2')->willReturn('lock-1');

		$controller = $this->controller(['X-WOPI-Override' => 'REFRESH_LOCK', 'X-WOPI-Lock' => 'lock-2']);
		$response = $controller->executeOperation(82);

		$this->assertSame(Http::STATUS_CONFLICT, $response->getStatus());
		$this->assertSame('lock-1', $this->header($response, 'X-WOPI-Lock'));
	}

	// --- GET_LOCK ---

	public function testGetLockWithLockReturnsLockHeader(): void {
		$this->wopiMapper->method('getWopiForToken')->willReturn($this->wopi());
		$this->wopiLockMapper->method('findByFileId')->willReturn($this->lock('lock-1'));

		$controller = $this->controller(['X-WOPI-Override' => 'GET_LOCK']);
		$response = $controller->executeOperation(82);

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame('lock-1', $this->header($response, 'X-WOPI-Lock'));
	}

	public function testGetLockWithoutLockReturnsEmptyHeader(): void {
		$this->wopiMapper->method('getWopiForToken')->willReturn($this->wopi());
		$this->wopiLockMapper->method('findByFileId')->willReturn(null);

		$controller = $this->controller(['X-WOPI-Override' => 'GET_LOCK']);
		$response = $controller->executeOperation(82);

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame('', $this->header($response, 'X-WOPI-Lock'));
	}

	// --- RENAME_FILE ---

	public function testRenameFileSuccessReturns200WithName(): void {
		$this->wopiMapper->method('getWopiForToken')->willReturn($this->wopi());
		$this->wopiLockMapper->method('findByFileId')->willReturn(null);

		$originalFile = $this->fileForRename('Original.docx');
		$renamedFile = $this->fileForRename('Renamed.docx');
		$originalFile->method('move')->willReturn($renamedFile);

		$parent = $this->emptyFolder();
		$originalFile->method('getParent')->willReturn($parent);

		$this->mockFileLookup($originalFile);

		$controller = $this->controller([
			'X-WOPI-Override' => 'RENAME_FILE',
			'X-WOPI-RequestedName' => 'Renamed',
		]);
		$response = $controller->executeOperation(82);

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame('Renamed.docx', $response->getData()['Name']);
	}

	public function testRenameFileThroughShareLinkReturns403(): void {
		$wopi = $this->wopi(['editorUid' => null, 'guestDisplayname' => 'Guest User', 'shareToken' => 'shareTok']);
		$this->wopiMapper->method('getWopiForToken')->willReturn($wopi);
		$this->shareManager->method('getShareByToken')->willReturn($this->linkShare(Constants::PERMISSION_READ | Constants::PERMISSION_UPDATE));

		$controller = $this->controller([
			'X-WOPI-Override' => 'RENAME_FILE',
			'X-WOPI-RequestedName' => 'Renamed',
		]);
		$response = $controller->executeOperation(82);

		$this->assertSame(Http::STATUS_FORBIDDEN, $response->getStatus());
	}

	public function testRenameFileEmptyRequestedNameReturns400(): void {
		$this->wopiMapper->method('getWopiForToken')->willReturn($this->wopi());

		$controller = $this->controller([
			'X-WOPI-Override' => 'RENAME_FILE',
			'X-WOPI-RequestedName' => '',
		]);
		$response = $controller->executeOperation(82);

		$this->assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
	}

	public function testRenameFileRejectsPathTraversalSlashOrNullByte(): void {
		$this->wopiMapper->method('getWopiForToken')->willReturn($this->wopi());

		foreach (['evil/name', "evil\0name"] as $maliciousName) {
			$controller = $this->controller([
				'X-WOPI-Override' => 'RENAME_FILE',
				'X-WOPI-RequestedName' => $maliciousName,
			]);
			$response = $controller->executeOperation(82);

			$this->assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus(), "should reject: $maliciousName");
			$this->assertNotEmpty($this->header($response, 'X-WOPI-InvalidFileNameError'));
		}
	}

	public function testRenameFileRejectsBackslashTraversal(): void {
		$this->wopiMapper->method('getWopiForToken')->willReturn($this->wopi());

		$controller = $this->controller([
			'X-WOPI-Override' => 'RENAME_FILE',
			'X-WOPI-RequestedName' => '..\\..\\evil',
		]);
		$response = $controller->executeOperation(82);

		$this->assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
		$this->assertNotEmpty($this->header($response, 'X-WOPI-InvalidFileNameError'));
	}

	public function testRenameFileValidatesTheDecodedUtf7Name(): void {
		$this->forbiddenNames = ['Café.docx'];
		$this->wopiMapper->method('getWopiForToken')->willReturn($this->wopi());

		$controller = $this->controller([
			'X-WOPI-Override' => 'RENAME_FILE',
			'X-WOPI-RequestedName' => 'Caf+AOk-',
		]);
		$response = $controller->executeOperation(82, 'tok123');

		$this->assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
		$this->assertSame(['Café.docx'], $this->validatedNames);
	}

	public function testRenameFileRejectsInvalidUtf7(): void {
		$this->wopiMapper->method('getWopiForToken')->willReturn($this->wopi());

		$controller = $this->controller([
			'X-WOPI-Override' => 'RENAME_FILE',
			'X-WOPI-RequestedName' => 'Report+ZZZZ-',
		]);
		$response = $controller->executeOperation(82, 'tok123');

		$this->assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
		$this->assertSame([], $this->validatedNames, 'refused before decoding into a name');
		$this->assertNotEmpty($this->header($response, 'X-WOPI-InvalidFileNameError'));
	}

	public function testRenameFileValidatesTheFullNameWithExtension(): void {
		$this->wopiMapper->method('getWopiForToken')->willReturn($this->wopi());
		$this->wopiLockMapper->method('findByFileId')->willReturn(null);
		$file = $this->fileForRename('Original.docx');
		$file->method('move')->willReturn($this->fileForRename('Renamed.docx'));
		$parent = $this->emptyFolder();
		$file->method('getParent')->willReturn($parent);
		$this->mockFileLookup($file);

		$response = $this->controller(['X-WOPI-Override' => 'RENAME_FILE', 'X-WOPI-RequestedName' => 'Renamed'])->executeOperation(82, 'tok123');

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame(['Renamed.docx'], $this->validatedNames);
	}

	/**
	 * Euro-Office cuts a requested name to FileNameMaxLength in UTF-16 code units, while a name
	 * takes 250 bytes, so the host cuts what is left over, on a character boundary.
	 *
	 * @return array<string, array{string, string}>
	 */
	public static function namesOverTheByteBudget(): array {
		return [
			'one byte each' => [str_repeat('a', 300), str_repeat('a', 245)],
			'two bytes each' => [str_repeat('ж', 245), str_repeat('ж', 122)],
			'three bytes each' => [str_repeat('日', 245), str_repeat('日', 81)],
			'four bytes each' => [str_repeat('😀', 122), str_repeat('😀', 61)],
			'a character across the boundary' => ['a' . str_repeat('ж', 200), 'a' . str_repeat('ж', 122)],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('namesOverTheByteBudget')]
	public function testRenameFileCutsANameToTheBytesANameTakesOnACharacterBoundary(string $requested, string $kept): void {
		$this->wopiMapper->method('getWopiForToken')->willReturn($this->wopi());
		$this->wopiLockMapper->method('findByFileId')->willReturn(null);
		$file = $this->fileForRename('Original.docx');
		$file->expects($this->once())->method('move')->with('/admin/files/' . $kept . '.docx')->willReturn($this->fileForRename($kept . '.docx'));
		$parent = $this->emptyFolder();
		$file->method('getParent')->willReturn($parent);
		$this->mockFileLookup($file);

		$response = $this->controller([
			'X-WOPI-Override' => 'RENAME_FILE',
			'X-WOPI-RequestedName' => mb_convert_encoding($requested, 'UTF-7', 'UTF-8'),
		])->executeOperation(82, 'tok123');

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame([$kept . '.docx'], $this->validatedNames);
		$this->assertSame($kept . '.docx', $response->getData()['Name']);
	}

	public function testRenameFileRejectsANameTheAdminForbids(): void {
		$this->forbiddenNames = ['Secret.docx'];
		$this->wopiMapper->method('getWopiForToken')->willReturn($this->wopi());
		$this->wopiLockMapper->method('findByFileId')->willReturn(null);
		$file = $this->fileForRename('Original.docx', $this->creatableFolder());
		$file->expects($this->never())->method('move');
		$this->mockFileLookup($file);

		$response = $this->controller(['X-WOPI-Override' => 'RENAME_FILE', 'X-WOPI-RequestedName' => 'Secret'])->executeOperation(82, 'tok123');

		$this->assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
		$this->assertNotEmpty($this->header($response, 'X-WOPI-InvalidFileNameError'));
	}

	/** The other file keeps its name, and the editor is told the one this file got. */
	public function testRenamingToATakenNameGivesTheNextFreeOne(): void {
		$this->wopiMapper->method('getWopiForToken')->willReturn($this->wopi());
		$file = $this->fileForRename('Original.docx');
		$folder = $this->folderTakingNewFiles(7, ['Original.docx', 'Renamed.docx']);
		$folder->method('getPath')->willReturn('/admin/files');
		$file->method('getParent')->willReturn($folder);
		$file->expects($this->once())->method('move')->with('/admin/files/Renamed (2).docx')->willReturn($this->fileForRename('Renamed (2).docx'));
		$this->mockFileLookup($file);

		$response = $this->controller(['X-WOPI-Override' => 'RENAME_FILE', 'X-WOPI-RequestedName' => 'Renamed'])->executeOperation(82);

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame('Renamed (2).docx', $response->getData()['Name']);
	}

	/** Another session's lock comes before the answer that there is nothing to do. */
	public function testItsOwnNameUnderAnotherSessionsLockIsStillAConflict(): void {
		$this->wopiMapper->method('getWopiForToken')->willReturn($this->wopi());
		$this->wopiLockMapper->method('findByFileId')->willReturn($this->lock('lock-1'));
		$this->mockFileLookup($this->fileForRename('Original.docx', $this->emptyFolder()));

		$response = $this->controller(['X-WOPI-Override' => 'RENAME_FILE', 'X-WOPI-RequestedName' => 'Original', 'X-WOPI-Lock' => 'lock-2'])->executeOperation(82);

		$this->assertSame(Http::STATUS_CONFLICT, $response->getStatus());
		$this->assertSame('lock-1', $this->header($response, 'X-WOPI-Lock'));
	}

	public function testRenamingToTheNameItHasMovesNothing(): void {
		$this->wopiMapper->method('getWopiForToken')->willReturn($this->wopi());
		$file = $this->fileForRename('Original.docx', $this->folderTakingNewFiles(7, ['Original.docx']));
		$file->expects($this->never())->method('move');
		$this->mockFileLookup($file);

		$response = $this->controller(['X-WOPI-Override' => 'RENAME_FILE', 'X-WOPI-RequestedName' => 'Original'])->executeOperation(82);

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame('Original.docx', $response->getData()['Name']);
	}

	/** move() writes over a file that has the name: nothing else of office's may come between picking it and moving. */
	public function testTheFolderIsHeldWhileANameIsPickedAndTheFileMoved(): void {
		$this->wopiMapper->method('getWopiForToken')->willReturn($this->wopi());
		$events = [];
		$log = static function (string $event) use (&$events): void {
			$events[] = $event;
		};
		$this->lockingProvider->method('acquireLock')->willReturnCallback(static fn (string $key) => $log('held ' . $key));
		$this->lockingProvider->method('releaseLock')->willReturnCallback(static fn (string $key) => $log('released ' . $key));
		$folder = $this->folderIn($this->createMock(IStorage::class));
		$folder->method('getNonExistingName')->willReturnCallback(static function (string $name) use ($log): string {
			$log('picked');
			return $name;
		});
		$file = $this->fileForRename('Original.docx', $folder);
		$file->method('move')->willReturnCallback(function () use ($log): File {
			$log('moved');
			return $this->fileForRename('Renamed.docx');
		});
		$this->mockFileLookup($file);

		$this->assertSame(Http::STATUS_OK, $this->controller(['X-WOPI-Override' => 'RENAME_FILE', 'X-WOPI-RequestedName' => 'Renamed'])->executeOperation(82)->getStatus());
		$this->assertSame(['held office/put-relative/7', 'picked', 'moved', 'released office/put-relative/7'], $events);
	}

	public function testARenameInAFolderHeldTooLongIs503(): void {
		$this->wopiMapper->method('getWopiForToken')->willReturn($this->wopi());
		$this->lockingProvider->method('acquireLock')->willThrowException(new LockedException('office/put-relative/7'));
		$file = $this->fileForRename('Original.docx', $this->folderTakingNewFiles(7));
		$file->expects($this->never())->method('move');
		$this->mockFileLookup($file);

		$this->assertSame(Http::STATUS_SERVICE_UNAVAILABLE, $this->controller(['X-WOPI-Override' => 'RENAME_FILE', 'X-WOPI-RequestedName' => 'Renamed'])->executeOperation(82)->getStatus());
		$this->assertSame(9_750_000, array_sum($this->sleeps), 'well before the editor gives up at 30 s');
	}

	public function testRenameFileLockMismatchReturns409(): void {
		$this->wopiMapper->method('getWopiForToken')->willReturn($this->wopi());
		$this->wopiLockMapper->method('findByFileId')->willReturn($this->lock('lock-1'));

		$controller = $this->controller([
			'X-WOPI-Override' => 'RENAME_FILE',
			'X-WOPI-RequestedName' => 'Renamed',
			'X-WOPI-Lock' => 'lock-2',
		]);
		$response = $controller->executeOperation(82);

		$this->assertSame(Http::STATUS_CONFLICT, $response->getStatus());
		$this->assertSame('lock-1', $this->header($response, 'X-WOPI-Lock'));
	}

	public function testRenamingALockedFileReturns409(): void {
		$this->wopiMapper->method('getWopiForToken')->willReturn($this->wopi());
		$file = $this->fileForRename('Original.docx', $this->emptyFolder());
		$file->method('move')->willThrowException(new LockedException('/admin/files/Original.docx'));
		$this->mockFileLookup($file);
		$this->logger->expects($this->once())->method('warning')->with($this->stringContains('rename of file {fileId}: locked'), LoggedErrorKind::with(['fileId' => 82], LockedException::class));

		$response = $this->controller(['X-WOPI-Override' => 'RENAME_FILE', 'X-WOPI-RequestedName' => 'Renamed'])->executeOperation(82);

		$this->assertSame(Http::STATUS_CONFLICT, $response->getStatus());
		$this->assertSame('', $this->header($response, 'X-WOPI-Lock'));
		$this->assertSame('File is locked', $this->header($response, 'X-WOPI-LockFailureReason'));
	}

	/** Its message can be a path, so it isn't used as ours. */
	public function testAnUnexpectedFailureOfARenameIsLoggedWithItsTrace(): void {
		$this->wopiMapper->method('getWopiForToken')->willReturn($this->wopi());
		$file = $this->fileForRename('Original.docx', $this->emptyFolder());
		$failure = new \RuntimeException('/admin/files/Original.docx');
		$file->method('move')->willThrowException($failure);
		$this->mockFileLookup($file);
		$this->logger->expects($this->once())->method('error')->with('RenameFile for file {fileId} failed', ['fileId' => 82, 'exception' => $failure]);

		$response = $this->controller(['X-WOPI-Override' => 'RENAME_FILE', 'X-WOPI-RequestedName' => 'Renamed'])->executeOperation(82);

		$this->assertSame(Http::STATUS_INTERNAL_SERVER_ERROR, $response->getStatus());
	}

	public function testRenameFileFileNotFoundReturns404(): void {
		$this->wopiMapper->method('getWopiForToken')->willReturn($this->wopi());
		$this->wopiLockMapper->method('findByFileId')->willReturn(null);

		$this->userFolderNodes = [];

		$controller = $this->controller([
			'X-WOPI-Override' => 'RENAME_FILE',
			'X-WOPI-RequestedName' => 'Renamed',
		]);
		$response = $controller->executeOperation(82);

		$this->assertSame(Http::STATUS_NOT_FOUND, $response->getStatus());
	}

	/** A file location service that finds no folder, so CheckFileInfo sends no location. */
	private function filesLock(): FilesLockMirror {
		return new FilesLockMirror($this->lockManager, $this->rootFolder, $this->wopiLockMapper, $this->logger, $this->userSession, $this->createMock(IFileAccess::class), $this->logThrottle);
	}

	/** files_lock is enabled, and the token's file is the one it finds by id. */
	private function withFilesLock(): void {
		$this->lockManager->method('isLockProviderAvailable')->willReturn(true);
		$this->rootFolder->method('getFirstNodeById')->willReturnCallback(fn (int $id): ?File => $id === 82 ? $this->userFolderNodes[0] : null);
	}

	/** The session's lock row, still live. */
	private function liveLock(): WopiLock {
		$lock = new WopiLock();
		$lock->setFileid(82);
		$lock->setLockId('lock-1');
		$lock->setExpiry(time() + 600);
		return $lock;
	}

	/** A Files lock a user took on the file. */
	private function userLock(string $uid): ILock {
		$lock = $this->createMock(ILock::class);
		$lock->method('getType')->willReturn(ILock::TYPE_USER);
		$lock->method('getOwner')->willReturn($uid);
		return $lock;
	}

	/** @return callable(LockContext): bool */
	private function officeLockOnTheFile(): callable {
		return fn (LockContext $context): bool => $context->getType() === ILock::TYPE_APP
			&& $context->getOwner() === 'office'
			&& $context->getNode() === $this->userFolderNodes[0];
	}

	private function fileLocation(): WopiFileLocation {
		$rootFolder = $this->createMock(IRootFolder::class);
		$rootFolder->method('getUserFolder')->willReturn($this->createMock(Folder::class));
		return new WopiFileLocation($this->createMock(IURLGenerator::class), $rootFolder);
	}

	// --- PutRelativeFile ---

	/**
	 * A folder that creates files as Folder::newFile() does, and picks a free name as core's
	 * getNonExistingName() does: "name (2).ext".
	 *
	 * @param list<string> $existing
	 */
	private function folderTakingNewFiles(int $id, array $existing = [], bool $creatable = true, int|float|false $freeSpace = -3): Folder&MockObject {
		$folder = $this->createMock(Folder::class);
		$folder->method('getId')->willReturn($id);
		$folder->method('isCreatable')->willReturn($creatable);
		$folder->method('getInternalPath')->willReturn('');
		$storage = $this->createMock(IStorage::class);
		$storage->method('free_space')->willReturn($freeSpace);
		// A name that is taken is a file of its own: 900, 901, … in the order of $existing.
		$storage->method('getCache')->willReturn($this->fileCacheOf(array_combine($existing, array_map(static fn (int $n): int => 900 + $n, array_keys($existing)))));
		$folder->method('getStorage')->willReturn($storage);
		$taken = fn (string $name): bool => in_array($name, $existing, true) || array_key_exists($name, $this->created);
		$folder->method('nodeExists')->willReturnCallback(fn (string $name): bool => $taken($name) || in_array($name, $this->vanishing, true));
		$folder->method('get')->willReturnCallback(function (string $name) use ($existing): File {
			$index = array_search($name, $existing, true);
			if ($index === false) {
				throw new NotFoundException();
			}
			$file = $this->createMock(File::class);
			$file->method('getId')->willReturn(900 + $index);
			return $file;
		});
		$folder->method('getNonExistingName')->willReturnCallback(function (string $name) use ($taken): string {
			if ($this->freeNameThrows !== null) {
				throw $this->freeNameThrows;
			}
			$base = pathinfo($name, PATHINFO_FILENAME);
			$extension = pathinfo($name, PATHINFO_EXTENSION);
			for ($n = 2, $candidate = $name; $taken($candidate); $n++) {
				$candidate = $base . ' (' . $n . ')' . ($extension !== '' ? '.' . $extension : '');
			}
			return $candidate;
		});
		$folder->method('newFile')->willReturnCallback(function (string $name, $content) use ($id): File {
			if ($this->createThrows !== null) {
				throw $this->createThrows;
			}
			$this->created[$name] = is_resource($content) ? (string)stream_get_contents($content) : (string)$content;
			$file = $this->createMock(File::class);
			$file->method('getId')->willReturn($id * 100 + count($this->created));
			$file->method('getName')->willReturn($name);
			if ($this->newFilesCreateOnly) {
				$file->method('putContent')->willThrowException(new NotPermittedException('Could not write to file: no update permission'));
				$file->method('delete')->willThrowException(new NotPermittedException('Could not delete file: no delete permission'));
			}
			return $file;
		});
		return $folder;
	}

	/** The session's document, report.docx, in $folder; it must never be written. */
	private function sourceIn(Folder $folder, bool $updateable = true, string $name = 'report.docx', ?IStorage $storage = null): File&MockObject {
		$file = $this->createMock(File::class);
		$file->method('getParent')->willReturn($folder);
		$file->method('getStorage')->willReturn($storage ?? $this->createMock(IStorage::class));
		$file->method('getName')->willReturn($name);
		$file->method('getPermissions')->willReturn(Constants::PERMISSION_ALL);
		$file->method('isReadable')->willReturn(true);
		$file->method('isUpdateable')->willReturn($updateable);
		$file->expects($this->never())->method('putContent');
		$this->mockFileLookup($file);
		return $file;
	}

	/** @param array<string, string> $headers */
	private function putRelative(array $headers, string $body = 'converted bytes'): Http\Response {
		$headers = ['X-WOPI-Override' => 'PUT_RELATIVE', 'Content-Length' => (string)strlen($body), ...$headers];
		return $this->controllerReading($headers, fn () => self::body($body))->executeOperation(82);
	}

	private function copiesGetATokenOfTheirOwn(): void {
		$this->tokenIssuer->method('forCopy')->willReturnCallback(fn (Wopi $creator, File $copy): IssuedToken => new IssuedToken($this->wopi(['fileid' => $copy->getId()]), 'copy-token-' . $copy->getId()));
	}

	/** As PutFile: the right is checked again once the body is in, before anything is created. */
	public function testASaveAsWhoseShareStopsDownloadsWhileTheBodyIsCopiedCreatesNothing(): void {
		$downloadable = true;
		$share = $this->createMock(IShare::class);
		$share->method('canSeeContent')->willReturn(true);
		$share->method('canDownload')->willReturnCallback(static function () use (&$downloadable): bool {
			return $downloadable;
		});
		$storage = $this->createMock(ISharedStorage::class);
		$storage->method('instanceOfStorage')->willReturnCallback(static fn (string $class): bool => $class === ISharedStorage::class);
		$storage->method('getShare')->willReturn($share);
		$this->wopiMapper->method('getWopiForToken')->willReturn($this->wopi());
		$this->sourceIn($this->folderTakingNewFiles(7, ['report.docx']), storage: $storage);
		$this->copiesGetATokenOfTheirOwn();

		// Outside the arrow function, which would capture $downloadable by value.
		$stopDownloads = function () use (&$downloadable): void {
			$downloadable = false;
		};
		$response = $this->controllerReading(
			['X-WOPI-Override' => 'PUT_RELATIVE', 'X-WOPI-SuggestedTarget' => 'Copy.docx', 'Content-Length' => '11'],
			fn () => ArrivingBody::open('new content', $stopDownloads),
		)->executeOperation(82);

		$this->assertSame(Http::STATUS_NOT_IMPLEMENTED, $response->getStatus());
		$this->assertSame([], $this->created);
	}

	/** Save As twice under one name: two files, the document itself untouched. */
	public function testSaveAsTwiceUnderOneNameMakesASecondFile(): void {
		$this->wopiMapper->method('getWopiForToken')->willReturn($this->wopi());
		$this->sourceIn($this->folderTakingNewFiles(7, ['report.docx']));
		$this->copiesGetATokenOfTheirOwn();

		$first = $this->putRelative(['X-WOPI-SuggestedTarget' => 'Copy.docx'], 'first');
		$second = $this->putRelative(['X-WOPI-SuggestedTarget' => 'Copy.docx'], 'second');

		$this->assertSame(['Copy.docx' => 'first', 'Copy (2).docx' => 'second'], $this->created);
		$this->assertSame(Http::STATUS_OK, $first->getStatus());
		$this->assertSame([
			'Name' => 'Copy.docx',
			'Url' => 'http://nc.local/office.wopi.checkFileInfo/701_ocinst?access_token=copy-token-701',
			'HostEditUrl' => 'https://cloud.example/nc/index.php/office.editor.open/701',
			'HostViewUrl' => 'https://cloud.example/nc/index.php/office.editor.open/701',
		], $first->getData());
		$this->assertSame('Copy (2).docx', $second->getData()['Name']);
	}

	public function testACopyFromASessionWithoutAnAddressOpensOnTheRequests(): void {
		$this->wopiMapper->method('getWopiForToken')->willReturn($this->wopi(['serverHost' => '']));
		$this->sourceIn($this->folderTakingNewFiles(7, ['report.docx']));
		$this->copiesGetATokenOfTheirOwn();

		$data = $this->putRelative(['X-WOPI-SuggestedTarget' => 'Copy.docx'])->getData();

		$this->assertSame('http://nc.local/office.editor.open/701', $data['HostEditUrl']);
		$this->assertSame('http://nc.local/office.editor.open/701', $data['HostViewUrl']);
	}

	public function testATargetThatIsOnlyAnExtensionTakesTheDocumentsName(): void {
		$this->wopiMapper->method('getWopiForToken')->willReturn($this->wopi());
		$this->sourceIn($this->folderTakingNewFiles(7, ['report.docx']));
		$this->copiesGetATokenOfTheirOwn();

		$response = $this->putRelative(['X-WOPI-SuggestedTarget' => '.pdf']);

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame(['report.pdf'], array_keys($this->created));
	}

	/** @return array<string, array{string, string}> */
	public static function targetsThatAreAnExtension(): array {
		return [
			'one extension' => ['.pdf', 'report.pdf'],
			'a double extension' => ['.tar.gz', 'report.tar.gz'],
			'an extension starting with a dot' => ['..pdf', 'report..pdf'],
		];
	}

	/** As the spec: a suggested target that begins with a period is an extension for the document's name. */
	#[\PHPUnit\Framework\Attributes\DataProvider('targetsThatAreAnExtension')]
	public function testASuggestedTargetBeginningWithAPeriodIsAnExtension(string $target, string $name): void {
		$this->wopiMapper->method('getWopiForToken')->willReturn($this->wopi());
		$this->sourceIn($this->folderTakingNewFiles(7, ['report.docx']));
		$this->copiesGetATokenOfTheirOwn();

		$this->assertSame(Http::STATUS_OK, $this->putRelative(['X-WOPI-SuggestedTarget' => $target])->getStatus());
		$this->assertSame([$name], array_keys($this->created));
	}

	/** As the spec: only an exact target can be refused for its name. */
	public function testOnlyASuggestedTargetIsRepaired(): void {
		$this->forbiddenNames = ['a:b.docx'];
		$this->wopiMapper->method('getWopiForToken')->willReturn($this->wopi());
		$this->sourceIn($this->folderTakingNewFiles(7));
		$this->copiesGetATokenOfTheirOwn();

		$this->assertSame(Http::STATUS_BAD_REQUEST, $this->putRelative(['X-WOPI-RelativeTarget' => 'a:b.docx'])->getStatus());
		$this->assertSame([], $this->created);
		$this->assertSame(Http::STATUS_OK, $this->putRelative(['X-WOPI-SuggestedTarget' => 'a:b.docx'])->getStatus());
		$this->assertSame(['a_b.docx'], array_keys($this->created));
	}

	public function testATargetNameIsDecodedFromUtf7(): void {
		$this->wopiMapper->method('getWopiForToken')->willReturn($this->wopi());
		$this->sourceIn($this->folderTakingNewFiles(7));
		$this->copiesGetATokenOfTheirOwn();

		$this->putRelative(['X-WOPI-SuggestedTarget' => 'Caf+AOk-.docx']);

		$this->assertSame(['Café.docx'], array_keys($this->created));
	}

	/** The editor's own folder, not the owner's: a recipient who can only read keeps their copy. */
	public function testACopyThatCantGoBesideTheDocumentGoesToTheEditorsOwnFolder(): void {
		$this->wopiMapper->method('getWopiForToken')->willReturn($this->wopi(['ownerUid' => 'alice', 'editorUid' => 'bob']));
		$this->sourceIn($this->folderTakingNewFiles(7, creatable: false), updateable: false);
		$home = $this->folderTakingNewFiles(3);
		$this->homeFolder->method('isCreatable')->willReturn(true);
		$this->homeFolder->method('getId')->willReturn(3);
		$this->homeFolder->method('getInternalPath')->willReturn('');
		$this->homeFolder->method('getStorage')->willReturn($home->getStorage());
		$this->homeFolder->method('getNonExistingName')->willReturnCallback($home->getNonExistingName(...));
		$this->homeFolder->method('newFile')->willReturnCallback($home->newFile(...));
		$this->copiesGetATokenOfTheirOwn();

		$response = $this->putRelative(['X-WOPI-SuggestedTarget' => 'Mine.docx']);

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame(['Mine.docx'], array_keys($this->created));
		$this->assertSame('https://cloud.example/nc/index.php/office.editor.open/301', $response->getData()['HostEditUrl']);
		$this->assertSame(['folder:bob'], array_values(array_unique(array_filter($this->scopeEvents, static fn (string $event): bool => str_starts_with($event, 'folder:')))));
	}

	/** @return array<string, array{array<string, string>, int}> */
	public static function targetsThatAreRefused(): array {
		return [
			'a path up' => [['X-WOPI-SuggestedTarget' => '../x.docx'], Http::STATUS_BAD_REQUEST],
			'a path down' => [['X-WOPI-SuggestedTarget' => 'a/b.docx'], Http::STATUS_BAD_REQUEST],
			'a backslash path' => [['X-WOPI-SuggestedTarget' => '..\\x.docx'], Http::STATUS_BAD_REQUEST],
			'the parent folder' => [['X-WOPI-SuggestedTarget' => '..'], Http::STATUS_BAD_REQUEST],
			'the folder itself' => [['X-WOPI-SuggestedTarget' => '.'], Http::STATUS_BAD_REQUEST],
			'blank' => [['X-WOPI-SuggestedTarget' => '   '], Http::STATUS_BAD_REQUEST],
			'not UTF-7' => [['X-WOPI-SuggestedTarget' => 'Report+ZZZZ-.docx'], Http::STATUS_BAD_REQUEST],
			'no target' => [[], Http::STATUS_BAD_REQUEST],
			'both targets' => [['X-WOPI-SuggestedTarget' => 'a.docx', 'X-WOPI-RelativeTarget' => 'b.docx'], Http::STATUS_BAD_REQUEST],
			'an exact target over the length limit' => [['X-WOPI-RelativeTarget' => str_repeat('a', 246) . '.docx'], Http::STATUS_BAD_REQUEST],
			'an exact target that exists' => [['X-WOPI-RelativeTarget' => 'Taken.docx'], Http::STATUS_CONFLICT],
			'an exact target to overwrite' => [['X-WOPI-RelativeTarget' => 'Taken.docx', 'X-WOPI-OverwriteRelativeTarget' => 'true'], Http::STATUS_NOT_IMPLEMENTED],
		];
	}

	/** @param array<string, string> $headers */
	#[\PHPUnit\Framework\Attributes\DataProvider('targetsThatAreRefused')]
	public function testARefusedTargetCreatesNoFile(array $headers, int $status): void {
		$this->wopiMapper->method('getWopiForToken')->willReturn($this->wopi());
		$this->sourceIn($this->folderTakingNewFiles(7, ['report.docx', 'Taken.docx']));

		$this->assertSame($status, $this->putRelative($headers)->getStatus());
		$this->assertSame([], $this->created);
	}

	/**
	 * A free name is the requested one plus " (2)": at the length limit, that no longer fits, and the name is shortened.
	 *
	 * @return array<string, array{string, list<string>, string, string}>
	 */
	public static function freeNamesAtTheLengthLimit(): array {
		$atLimit = str_repeat('a', 245) . '.docx';
		$fourShort = str_repeat('c', 241) . '.docx';
		return [
			'a taken name at the limit' => [$atLimit, [$atLimit], 'report.docx', str_repeat('a', 241) . '.docx'],
			'an extension giving a taken name at the limit' => ['.docx', [$atLimit], $atLimit, str_repeat('a', 241) . '.docx'],
			'a taken name that " (2)" takes one over' => [str_repeat('b', 242) . '.docx', [str_repeat('b', 242) . '.docx'], 'report.docx', str_repeat('b', 241) . '.docx'],
			'a taken name that " (2)" takes to the limit' => [$fourShort, [$fourShort], 'report.docx', str_repeat('c', 241) . ' (2).docx'],
		];
	}

	/** @param list<string> $existing */
	#[\PHPUnit\Framework\Attributes\DataProvider('freeNamesAtTheLengthLimit')]
	public function testAFreeNameOverTheLengthLimitIsShortened(string $target, array $existing, string $source, string $created): void {
		$this->wopiMapper->method('getWopiForToken')->willReturn($this->wopi());
		$this->sourceIn($this->folderTakingNewFiles(7, $existing), name: $source);
		$this->copiesGetATokenOfTheirOwn();
		$released = [];
		$this->lockingProvider->method('releaseLock')->willReturnCallback(function (string $key) use (&$released): void {
			$released[] = $key;
		});

		$this->assertSame(Http::STATUS_OK, $this->putRelative(['X-WOPI-SuggestedTarget' => $target])->getStatus());
		$this->assertSame([$created], array_keys($this->created));
		$this->assertSame(['office/put-relative/7'], $released, 'the folder is let go');
	}

	/** @return array<string, array{string}> */
	public static function stepsWhereCoreRefusesThePath(): array {
		return [
			'picking the free name' => ['freeName'],
			'writing the file' => ['create'],
		];
	}

	/** The name was checked: core refusing the path after that is a logged failure, not a refused name. */
	#[\PHPUnit\Framework\Attributes\DataProvider('stepsWhereCoreRefusesThePath')]
	public function testAPathCoreRefusesForAnotherReasonIsAFailureNotARefusedName(string $step): void {
		$this->wopiMapper->method('getWopiForToken')->willReturn($this->wopi());
		$this->sourceIn($this->folderTakingNewFiles(7));
		if ($step === 'freeName') {
			$this->freeNameThrows = new InvalidPathException('Path too long');
		} else {
			$this->createThrows = new InvalidPathException('Path too long');
		}
		$this->logger->expects($this->once())->method('error');

		$this->assertSame(Http::STATUS_INTERNAL_SERVER_ERROR, $this->putRelative(['X-WOPI-SuggestedTarget' => 'Copy.docx'])->getStatus());
		$this->assertSame([], $this->created);
	}

	/** As the spec: a 409 always says who holds the target, empty when nobody does. */
	public function testAnExactTargetThatExistsAnswersWithItsLock(): void {
		$this->wopiMapper->method('getWopiForToken')->willReturn($this->wopi());
		$this->sourceIn($this->folderTakingNewFiles(7, ['report.docx', 'Taken.docx', 'Held.docx']));
		$this->wopiLockMapper->method('findByFileId')->willReturnCallback(fn (int $fileId): ?WopiLock => $fileId === 902 ? $this->lock('editing-elsewhere') : null);

		$unlocked = $this->putRelative(['X-WOPI-RelativeTarget' => 'Taken.docx']);
		$locked = $this->putRelative(['X-WOPI-RelativeTarget' => 'Held.docx']);

		$this->assertSame(Http::STATUS_CONFLICT, $unlocked->getStatus());
		$this->assertSame('', $this->header($unlocked, 'X-WOPI-Lock'));
		$this->assertSame(Http::STATUS_CONFLICT, $locked->getStatus());
		$this->assertSame('editing-elsewhere', $this->header($locked, 'X-WOPI-Lock'));
		$this->assertSame([], $this->created);
	}

	/** Overwriting is refused only where there is something to overwrite. */
	public function testAnExactTargetToOverwriteThatDoesNotExistIsCreated(): void {
		$this->wopiMapper->method('getWopiForToken')->willReturn($this->wopi());
		$this->sourceIn($this->folderTakingNewFiles(7, ['report.docx']));
		$this->copiesGetATokenOfTheirOwn();

		$response = $this->putRelative(['X-WOPI-RelativeTarget' => 'Fresh.docx', 'X-WOPI-OverwriteRelativeTarget' => 'true']);

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame(['Fresh.docx'], array_keys($this->created));
	}

	public function testAnExactTargetIsUsedAsGiven(): void {
		$this->wopiMapper->method('getWopiForToken')->willReturn($this->wopi());
		$this->sourceIn($this->folderTakingNewFiles(7, ['report.docx']));
		$this->copiesGetATokenOfTheirOwn();

		$response = $this->putRelative(['X-WOPI-RelativeTarget' => 'Exact.docx']);

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame(['Exact.docx'], array_keys($this->created));
	}

	/** Saving a copy needs no write on the document. */
	public function testAUserWhoCanOnlyReadMaySaveACopy(): void {
		$this->wopiMapper->method('getWopiForToken')->willReturn($this->wopi());
		$this->sourceIn($this->folderTakingNewFiles(7), updateable: false);
		$this->copiesGetATokenOfTheirOwn();

		$this->assertSame(Http::STATUS_OK, $this->putRelative(['X-WOPI-SuggestedTarget' => 'Copy.docx'])->getStatus());
	}

	public function testALinkSessionCannotSaveACopy(): void {
		$wopi = $this->wopi(['editorUid' => null, 'guestDisplayname' => 'Guest User', 'shareToken' => 'shareTok']);
		$this->wopiMapper->method('getWopiForToken')->willReturn($wopi);
		$this->shareManager->method('getShareByToken')->willReturn($this->linkShare(Constants::PERMISSION_ALL));
		$this->folderTakingNewFiles(7);

		$this->assertSame(Http::STATUS_NOT_IMPLEMENTED, $this->putRelative(['X-WOPI-SuggestedTarget' => 'Copy.docx'])->getStatus());
		$this->assertSame([], $this->created);
	}

	public function testASessionThatMayNotDownloadCannotSaveACopy(): void {
		$this->wopiMapper->method('getWopiForToken')->willReturn(StoredSession::issuedWith($this->wopi(), hideDownload: true));
		$this->sourceIn($this->folderTakingNewFiles(7));

		$this->assertSame(Http::STATUS_NOT_IMPLEMENTED, $this->putRelative(['X-WOPI-SuggestedTarget' => 'Copy.docx'])->getStatus());
		$this->assertSame([], $this->created);
	}

	/** Picking the name and creating the file hold the folder: another request's turn comes after. */
	public function testTheFolderIsHeldWhileTheNameIsPickedAndTheFileCreated(): void {
		$this->wopiMapper->method('getWopiForToken')->willReturn($this->wopi());
		$this->sourceIn($this->folderTakingNewFiles(7));
		$this->copiesGetATokenOfTheirOwn();
		$events = [];
		$attempts = 0;
		$this->lockingProvider->method('acquireLock')->willReturnCallback(function (string $key, int $type) use (&$events, &$attempts): void {
			$this->assertSame(['office/put-relative/7', ILockingProvider::LOCK_EXCLUSIVE], [$key, $type]);
			if (++$attempts === 1) {
				throw new LockedException($key);
			}
			$events[] = 'held';
		});
		$this->lockingProvider->method('releaseLock')->willReturnCallback(function (string $key) use (&$events): void {
			$events[] = 'released:' . implode(',', array_keys($this->created));
		});

		$this->assertSame(Http::STATUS_OK, $this->putRelative(['X-WOPI-SuggestedTarget' => 'Copy.docx'])->getStatus());
		$this->assertSame(['held', 'released:Copy.docx'], $events);
		$this->assertSame([250_000], $this->sleeps, 'one wait before the second try');
	}

	/**
	 * The copy is written by newFile() alone, with no putContent() or delete() after it, which a share with
	 * Create but not Edit or Delete would refuse. That core accepts the write itself rests on the rights-matrix row.
	 */
	public function testASaveAsIntoAFolderThatTakesNewFilesButNoEditsMakesTheCopy(): void {
		$this->wopiMapper->method('getWopiForToken')->willReturn($this->wopi());
		$this->sourceIn($this->folderTakingNewFiles(7), updateable: false);
		$this->copiesGetATokenOfTheirOwn();
		$this->newFilesCreateOnly = true;

		$this->assertSame(Http::STATUS_OK, $this->putRelative(['X-WOPI-SuggestedTarget' => 'Copy.docx'])->getStatus());
		$this->assertSame(['Copy.docx' => 'converted bytes'], $this->created);
	}

	/** A target removed between being found and being looked up is free, not a failure. */
	public function testAnExactTargetThatGoesAwayWhileItIsCheckedIsCreated(): void {
		$this->wopiMapper->method('getWopiForToken')->willReturn($this->wopi());
		$this->sourceIn($this->folderTakingNewFiles(7, ['report.docx']));
		$this->copiesGetATokenOfTheirOwn();
		$this->vanishing = ['Gone.docx'];

		$this->assertSame(Http::STATUS_OK, $this->putRelative(['X-WOPI-RelativeTarget' => 'Gone.docx'])->getStatus());
		$this->assertSame(['Gone.docx' => 'converted bytes'], $this->created);
	}

	/** Another copy's write holds the folder: a request tries 120 times, 250 ms apart, then gets 503. */
	public function testAFolderHeldTooLongIs503(): void {
		$this->wopiMapper->method('getWopiForToken')->willReturn($this->wopi());
		$this->sourceIn($this->folderTakingNewFiles(7));
		$this->lockingProvider->expects($this->exactly(120))->method('acquireLock')->willThrowException(new LockedException('office/put-relative/7'));

		$this->assertSame(Http::STATUS_SERVICE_UNAVAILABLE, $this->putRelative(['X-WOPI-SuggestedTarget' => 'Copy.docx'])->getStatus());
		$this->assertSame([], $this->created);
		$this->assertSame(array_fill(0, 119, 250_000), $this->sleeps, 'a 250 ms wait between tries');
		$this->assertSame(29_750_000, array_sum($this->sleeps));
	}

	/** @return array<string, array{array<string, string>, string, int}> */
	public static function bodiesThatAreRefused(): array {
		return [
			'empty without a length' => [['Content-Length' => ''], '', Http::STATUS_LENGTH_REQUIRED],
			'shorter than its length' => [['Content-Length' => '8'], 'short', Http::STATUS_BAD_REQUEST],
			'larger than the folder has room for' => [['Content-Length' => '20'], str_repeat('x', 20), Http::STATUS_INSUFFICIENT_STORAGE],
		];
	}

	/** @param array<string, string> $headers */
	#[\PHPUnit\Framework\Attributes\DataProvider('bodiesThatAreRefused')]
	public function testABodyThatDidNotArriveWholeOrDoesNotFitCreatesNoFile(array $headers, string $body, int $status): void {
		$this->wopiMapper->method('getWopiForToken')->willReturn($this->wopi());
		// The folder the copy goes to has room for 10 bytes, whatever the document's own storage has.
		$this->sourceIn($this->folderTakingNewFiles(7, freeSpace: 10));

		$this->assertSame($status, $this->putRelative(['X-WOPI-SuggestedTarget' => 'Copy.docx', ...$headers], $body)->getStatus());
		$this->assertSame([], $this->created);
	}
}
