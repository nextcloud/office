<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Tests\Unit\Controller;

use OCA\Office\Controller\WopiController;
use OCA\Office\Db\Wopi;
use OCA\Office\Db\WopiLockMapper;
use OCA\Office\Db\WriteCounts;
use OCA\Office\Service\DiscoveryService;
use OCA\Office\Service\EncryptionKeyLoader;
use OCA\Office\Service\EncryptionMode;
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
use OCA\Office\Service\WopiAccessResolver;
use OCA\Office\Service\WopiFileLocation;
use OCA\Office\Service\WopiSessionAccess;
use OCA\Office\Service\WopiTokenIssuer;
use OCA\Office\Service\WopiUserScope;
use OCA\Office\Tests\Unit\Support\EditingState;
use OCA\Office\Tests\Unit\Support\StoredSession;
use OCA\Office\Tests\Unit\Support\WopiAddresses;
use OCA\Office\Wopi\Rights;
use OCA\Office\Wopi\WopiRequestContext;
use OCA\Office\Wopi\WopiRight;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Encryption\IManager as IEncryptionManager;
use OCP\Files\Cache\IFileAccess;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IFilenameValidator;
use OCP\Files\IRootFolder;
use OCP\Files\ISetupManager;
use OCP\Files\Lock\ILock;
use OCP\Files\Lock\ILockManager;
use OCP\IAppConfig;
use OCP\ICache;
use OCP\ICacheFactory;
use OCP\IRequest;
use OCP\ITempManager;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\Lock\ILockingProvider;
use OCP\Share\IManager as IShareManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Each right-shaped CheckFileInfo key follows its own right, and nothing else.
 */
final class WopiCheckFileInfoTest extends TestCase {
	use WopiAddresses;

	/** @var list<ILock> the file's locks in Files */
	private array $filesLocks = [];
	private ?string $actingUid = 'alice';

	private const KEYS = [
		'UserCanWrite', 'EnableOwnerTermination', 'SupportsRename', 'UserCanRename',
		'HideExportOption', 'DisableExport', 'DisablePrint', 'HidePrintOption', 'DisableCopy', 'CopyPasteRestrictions',
		'UserCanNotWriteRelative',
	];

	private const EVERYTHING = [
		'UserCanWrite' => true, 'EnableOwnerTermination' => true, 'SupportsRename' => true, 'UserCanRename' => true,
		'HideExportOption' => false, 'DisableExport' => false, 'DisablePrint' => false, 'HidePrintOption' => false,
		'DisableCopy' => false, 'CopyPasteRestrictions' => null, 'UserCanNotWriteRelative' => false,
	];

	/** @return array<string, array{list<WopiRight>, array<string, bool|string|null>}> */
	public static function missingRights(): array {
		return [
			'every right' => [[], []],
			'no Write' => [[WopiRight::Write], ['UserCanWrite' => false, 'EnableOwnerTermination' => false]],
			'no Rename' => [[WopiRight::Rename], ['UserCanRename' => false]],
			'no Export' => [[WopiRight::Export], ['HideExportOption' => true, 'DisableExport' => true]],
			'no Print' => [[WopiRight::Print], ['DisablePrint' => true, 'HidePrintOption' => true]],
			'no Copy' => [[WopiRight::Copy], ['DisableCopy' => true, 'CopyPasteRestrictions' => 'BlockAll']],
			'no WriteRelative' => [[WopiRight::WriteRelative], ['UserCanNotWriteRelative' => true]],
			// GetFile's right: the editor's own download and export are Export.
			'no Download' => [[WopiRight::Download], []],
		];
	}

	/**
	 * @param list<WopiRight> $missing
	 * @param array<string, bool|string|null> $changed
	 */
	#[DataProvider('missingRights')]
	public function testEachKeyFollowsItsRight(array $missing, array $changed): void {
		$data = $this->checkFileInfo(Rights::of(...array_filter(WopiRight::cases(), static fn (WopiRight $right): bool => !in_array($right, $missing, true))), $this->userToken());

		$actual = [];
		foreach (self::KEYS as $key) {
			$actual[$key] = $data[$key] ?? null;
		}
		$this->assertSame(array_merge(self::EVERYTHING, $changed), $actual);
	}

	public function testTheEditorsOwnFilesLockLeavesWrite(): void {
		$this->filesLocks = [$this->filesLock(ILock::TYPE_USER, 'alice')];

		$this->assertTrue($this->checkFileInfo(Rights::of(...WopiRight::cases()), $this->userToken())['UserCanWrite']);
	}

	/** Saves are checked against the user the request acts as; with per-user encryption keys there is none. */
	public function testTheEditorsOwnFilesLockTakesWriteAwayWhenTheRequestDoesNotActAsThem(): void {
		$this->filesLocks = [$this->filesLock(ILock::TYPE_USER, 'alice')];
		$this->actingUid = null;

		$this->assertFalse($this->checkFileInfo(Rights::of(...WopiRight::cases()), $this->userToken())['UserCanWrite']);
	}

	private function filesLock(int $type, string $owner): ILock {
		$lock = $this->createMock(ILock::class);
		$lock->method('getType')->willReturn($type);
		$lock->method('getOwner')->willReturn($owner);
		return $lock;
	}

	/** The session's user: the one the request acts as, which files_lock checks saves against. */
	private function actingAs(): IUserSession {
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturnCallback(function (): ?IUser {
			if ($this->actingUid === null) {
				return null;
			}
			$user = $this->createMock(IUser::class);
			$user->method('getUID')->willReturn($this->actingUid);
			return $user;
		});
		return $session;
	}

	public function testAShareSessionNeverOffersOwnerTermination(): void {
		$token = $this->userToken();
		$token->setShareToken('link-token');

		$data = $this->checkFileInfo(Rights::of(...WopiRight::cases()), $token);

		$this->assertTrue($data['UserCanWrite']);
		$this->assertTrue($data['UserCanRename'], 'the rights decide renaming, not the kind of session');
		$this->assertFalse($data['EnableOwnerTermination']);
	}

	/** @return array<string, array{string, int}> */
	public static function namesAndTheLongestRename(): array {
		// RenameFile keeps the extension; Nextcloud takes names up to 250 bytes.
		return [
			'a .docx' => ['report.docx', 245],
			'no extension' => ['notes', 250],
			'two dots' => ['archive.tar.gz', 247],
		];
	}

	#[DataProvider('namesAndTheLongestRename')]
	public function testAdvertisesTheLongestNameARenameCanAskFor(string $name, int $maxLength): void {
		$this->assertSame($maxLength, $this->checkFileInfo(Rights::of(...WopiRight::cases()), $this->userToken(), $name)['FileNameMaxLength'] ?? null);
	}

	/** @return array<string, array{string, string}> */
	public static function addressesAndTheirOrigins(): array {
		return [
			'at the root' => ['https://cloud.example/', 'https://cloud.example'],
			'under a web root' => ['https://cloud.example/nc/', 'https://cloud.example'],
			'on a port' => ['http://localhost:8089/', 'http://localhost:8089'],
			'on the default port' => ['https://cloud.example:443/nc/', 'https://cloud.example'],
			'in capitals' => ['HTTPS://Cloud.Example/', 'https://cloud.example'],
			'IPv6' => ['http://[::1]:8080/nc/', 'http://[::1]:8080'],
			'with credentials' => ['https://user:secret@cloud.example/', 'https://cloud.example'],
			'https on port 80' => ['https://cloud.example:80/', 'https://cloud.example:80'],
			'http on port 443' => ['http://cloud.example:443/', 'http://cloud.example:443'],
		];
	}

	/**
	 * The editor compares the origin of each message from the host page with PostMessageOrigin,
	 * so it is an origin: scheme, host and port, without the web root the token's address keeps.
	 */
	#[DataProvider('addressesAndTheirOrigins')]
	public function testSendsTheOriginOfTheAddressTheEditorWasOpenedFrom(string $serverHost, string $origin): void {
		$token = $this->userToken();
		$token->setServerHost($serverHost);

		$this->assertSame($origin, $this->checkFileInfo(Rights::of(...WopiRight::cases()), $token)['PostMessageOrigin'] ?? null);
	}

	/** @return array<string, array{string}> */
	public static function addressesWithoutAnOrigin(): array {
		return [
			'empty' => [''],
			'no scheme' => ['localhost'],
			'no scheme, with a port' => ['cloud.example:8080'],
			'no host' => ['https:///nc/'],
			'credentials, no host' => ['https://user@/'],
			'unparsable, with credentials' => ['https://user:secret@cloud.example:65536/'],
		];
	}

	/**
	 * An editor takes an empty PostMessageOrigin as any origin, and a value echoed from the
	 * address could carry its credentials: one fixed value that is no origin goes instead.
	 */
	#[DataProvider('addressesWithoutAnOrigin')]
	public function testSendsAFixedNonOriginForAnAddressWithoutOne(string $serverHost): void {
		$token = $this->userToken();
		$token->setServerHost($serverHost);

		$origin = $this->checkFileInfo(Rights::of(...WopiRight::cases()), $token)['PostMessageOrigin'] ?? null;

		$this->assertSame('about:invalid', $origin);
		$this->assertNotContains($origin, ['', '*', 'null']);
	}

	/** CheckFileInfo comes again and again in a session: the warning once is enough. */
	public function testWarnsOnceForASessionWithoutAnOrigin(): void {
		$token = $this->userToken();
		$token->setId(7);
		$token->setServerHost('localhost');
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('warning')
			->with($this->stringContains('PostMessageOrigin'), $this->callback(static fn (array $context): bool => !in_array('localhost', $context, true)));
		$logThrottle = new LogThrottle($this->cacheFactory());

		$this->checkFileInfo(Rights::of(...WopiRight::cases()), $token, logger: $logger, logThrottle: $logThrottle);
		$this->checkFileInfo(Rights::of(...WopiRight::cases()), $token, logger: $logger, logThrottle: $logThrottle);
	}

	public function testWarnsOfNothingForASessionWithAnOrigin(): void {
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->never())->method('warning');

		$this->checkFileInfo(Rights::of(...WopiRight::cases()), $this->userToken(), logger: $logger);
	}

	/** A local cache that keeps what it is given, as LogThrottle uses it. */
	private function cacheFactory(): ICacheFactory {
		$stored = [];
		$cache = $this->createMock(ICache::class);
		$cache->method('get')->willReturnCallback(static function (string $key) use (&$stored): mixed {
			return $stored[$key] ?? null;
		});
		$cache->method('set')->willReturnCallback(static function (string $key, mixed $value) use (&$stored): bool {
			$stored[$key] = $value;
			return true;
		});
		$factory = $this->createMock(ICacheFactory::class);
		$factory->method('createLocal')->willReturn($cache);
		return $factory;
	}

	/** @return array<string, array{int, string, bool}> */
	public static function filesLocks(): array {
		return [
			// A legacy app's lock: its saves still hold it, and every save of ours would 409.
			'another app' => [ILock::TYPE_APP, 'richdocuments', false],
			'this app' => [ILock::TYPE_APP, 'office', true],
			'another user' => [ILock::TYPE_USER, 'bob', false],
			'the editing user' => [ILock::TYPE_USER, 'alice', true],
		];
	}

	#[DataProvider('filesLocks')]
	public function testAFilesLockHeldElsewhereTakesWriteAway(int $type, string $owner, bool $canWrite): void {
		$this->filesLocks = [$this->filesLock($type, $owner)];

		$data = $this->checkFileInfo(Rights::of(...WopiRight::cases()), $this->userToken());

		$this->assertSame($canWrite, $data['UserCanWrite']);
	}

	public function testPointsAUsersOwnSessionToTheFilesFolder(): void {
		$data = $this->checkFileInfo(Rights::of(...WopiRight::cases()), $this->userToken());

		// On the address the token was issued for, which PostMessageOrigin also uses.
		$this->assertSame('https://cloud.example/index.php/apps/files/files/82?dir=/Reports&openfile=false', $data['BreadcrumbFolderUrl'] ?? null);
		$this->assertSame('Reports', $data['BreadcrumbFolderName'] ?? null);
	}

	public function testGivesAShareSessionNoFileLocation(): void {
		$token = $this->userToken();
		$token->setShareToken('link-token');

		$data = $this->checkFileInfo(Rights::of(...WopiRight::cases()), $token);

		$this->assertArrayNotHasKey('BreadcrumbFolderUrl', $data);
		$this->assertArrayNotHasKey('BreadcrumbFolderName', $data);
	}

	private function userToken(): Wopi {
		$wopi = new Wopi();
		$wopi->setFileid(82);
		$wopi->setOwnerUid('alice');
		$wopi->setEditorUid('alice');
		$wopi->setServerHost('https://cloud.example/');
		return StoredSession::issuedWith($wopi);
	}

	/** For a controller whose PutFile isn't called. */
	private function idleSessionAccess(): WopiSessionAccess {
		return new WopiSessionAccess(
			EditingState::on()->availability(),
			new WopiUserScope($this->createMock(IUserSession::class), new EncryptionMode($this->createMock(IEncryptionManager::class), $this->createMock(IAppConfig::class))),
			new WopiAccessResolver($this->createMock(IRootFolder::class), $this->createMock(IShareManager::class), $this->createMock(IUserManager::class)),
			$this->createMock(ISetupManager::class),
		);
	}

	/**
	 * @return array<string, mixed>
	 */
	private function checkFileInfo(Rights $rights, Wopi $token, string $name = 'report.docx', ?LoggerInterface $logger = null, ?LogThrottle $logThrottle = null): array {
		$file = $this->createMock(File::class);
		$file->method('getId')->willReturn(82);
		$file->method('getName')->willReturn($name);
		$parent = $this->createMock(Folder::class);
		$parent->method('getPath')->willReturn('/alice/files/Reports');
		$parent->method('getName')->willReturn('Reports');
		$file->method('getParent')->willReturn($parent);
		$file->method('getMTime')->willReturn(1700000000);
		$editor = $this->createMock(IUser::class);
		$editor->method('getDisplayName')->willReturn('Alice');
		$lockManager = $this->createMock(ILockManager::class);
		$lockManager->method('getLocks')->willReturnCallback(fn (): array => $this->filesLocks);

		$urlGenerator = $this->createMock(IURLGenerator::class);
		$urlGenerator->method('getWebroot')->willReturn('');
		$urlGenerator->method('linkToRoute')->willReturnCallback(
			static fn (string $route, array $params): string => '/index.php/apps/files/files/' . $params['fileid'] . '?dir=' . $params['dir'] . '&openfile=' . $params['openfile'],
		);
		$userFolder = $this->createMock(Folder::class);
		$userFolder->method('getRelativePath')->willReturnCallback(static fn (string $path): ?string => $path === '/alice/files/Reports' ? '/Reports' : null);
		$rootFolder = $this->createMock(IRootFolder::class);
		$rootFolder->method('getUserFolder')->willReturn($userFolder);
		$location = new WopiFileLocation($urlGenerator, $rootFolder);

		$controller = new WopiController('office', $this->createMock(IRequest::class), $this->createMock(WopiLockMapper::class), $lockManager, $logger ?? $this->createMock(LoggerInterface::class), $this->createMock(IFilenameValidator::class), $this->idleSessionAccess(), $this->createMock(ITempManager::class), $logThrottle ?? new LogThrottle($this->createMock(ICacheFactory::class)), $location, $this->relativeFiles(), $this->keyLoader(), $this->folderLock(), new FilesLockMirror($lockManager, $this->createMock(IRootFolder::class), $this->createMock(WopiLockMapper::class), $this->createMock(LoggerInterface::class), $this->actingAs(), $this->createMock(IFileAccess::class), new LogThrottle($this->createMock(ICacheFactory::class))), new FileVersion($this->createMock(WriteCounts::class)), new SaveLock($this->createMock(WopiLockMapper::class), $this->createMock(Sleeper::class), $this->createMock(LoggerInterface::class)), new ReaderWait($this->createMock(ILockingProvider::class), new Sleeper(), $this->createMock(ITimeFactory::class), $this->createMock(LoggerInterface::class)), new SessionVersions($this->createMock(WopiLockMapper::class), new FileVersion($this->createMock(WriteCounts::class)), $this->createMock(VersionList::class), $this->createMock(IUserSession::class), $this->createMock(LoggerInterface::class), new LogThrottle($this->createMock(ICacheFactory::class))));
		$controller->setRequestContext(new WopiRequestContext($token, $file, $rights, $editor));

		$data = $controller->checkFileInfo()->getData();
		$this->assertIsArray($data);
		return $data;
	}

	private function keyLoader(): EncryptionKeyLoader {
		return new EncryptionKeyLoader($this->createMock(IUserSession::class), $this->createMock(LoggerInterface::class));
	}

	private function folderLock(): FolderLock {
		return new FolderLock($this->createMock(ILockingProvider::class), $this->createMock(Sleeper::class));
	}

	/** A creator for tests that never reach PutRelativeFile. */
	private function relativeFiles(): RelativeFileCreator {
		return new RelativeFileCreator(
			$this->createMock(IRootFolder::class),
			$this->folderLock(),
			$this->createMock(IFilenameValidator::class),
			$this->createMock(WopiTokenIssuer::class),
			$this->createMock(IURLGenerator::class),
			$this->createMock(DiscoveryService::class),
			$this->wopiAddress(),
		);
	}
}
