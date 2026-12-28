<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Tests\Unit\Middleware;

use OCA\Office\Controller\SettingsController;
use OCA\Office\Controller\WopiController;
use OCA\Office\Db\Wopi;
use OCA\Office\Db\WopiLockMapper;
use OCA\Office\Db\WopiMapper;
use OCA\Office\Db\WriteCounts;
use OCA\Office\Exception\ExpiredTokenException;
use OCA\Office\Exception\UnknownTokenException;
use OCA\Office\Exception\WopiRequestRefused;
use OCA\Office\Http\AccessTokenReader;
use OCA\Office\Middleware\Attribute\WopiEndpoint;
use OCA\Office\Middleware\Attribute\WopiOverrideEndpoint;
use OCA\Office\Middleware\WopiGateMiddleware;
use OCA\Office\Middleware\WopiProofMiddleware;
use OCA\Office\Service\DiscoveryService;
use OCA\Office\Service\EncryptionKeyLoader;
use OCA\Office\Service\EncryptionMode;
use OCA\Office\Service\FilesLockMirror;
use OCA\Office\Service\FileVersion;
use OCA\Office\Service\FolderLock;
use OCA\Office\Service\KnownEditor;
use OCA\Office\Service\LogThrottle;
use OCA\Office\Service\ReaderWait;
use OCA\Office\Service\RelativeFileCreator;
use OCA\Office\Service\SaveLock;
use OCA\Office\Service\SessionVersions;
use OCA\Office\Service\Sleeper;
use OCA\Office\Service\VersionList;
use OCA\Office\Service\WopiAccessResolver;
use OCA\Office\Service\WopiFileLocation;
use OCA\Office\Service\WopiProofVerifier;
use OCA\Office\Service\WopiRequestProof;
use OCA\Office\Service\WopiSessionAccess;
use OCA\Office\Service\WopiTokenIssuer;
use OCA\Office\Service\WopiTokenLookup;
use OCA\Office\Service\WopiUserScope;
use OCA\Office\Tests\Unit\Support\EditingState;
use OCA\Office\Tests\Unit\Support\LoggedErrorKind;
use OCA\Office\Tests\Unit\Support\MemoryCache;
use OCA\Office\Tests\Unit\Support\RightsList;
use OCA\Office\Tests\Unit\Support\RoutedRequest;
use OCA\Office\Tests\Unit\Support\StoredSession;
use OCA\Office\Tests\Unit\Support\WopiAddresses;
use OCA\Office\Wopi\WopiOverride;
use OCA\Office\Wopi\WopiRequestContext;
use OCA\Office\Wopi\WopiRight;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\Response;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Encryption\IManager as IEncryptionManager;
use OCP\Files\Cache\IFileAccess;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IFilenameValidator;
use OCP\Files\IRootFolder;
use OCP\Files\ISetupManager;
use OCP\Files\Lock\ILockManager;
use OCP\Files\Mount\IMountPoint;
use OCP\Files\NotFoundException;
use OCP\Files\NotPermittedException;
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
use OCP\User\Exceptions\UserNotFoundException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;

final class WopiGateMiddlewareTest extends TestCase {
	use WopiAddresses;

	/** @var array<string, string> */
	private array $headers = [];
	/** @var array<string, mixed> */
	private array $params = ['access_token' => 'tok123', 'fileId' => '82_ocinst'];
	/** @var ?array<string, string> The route's parameters, when they differ from the merged ones. */
	private ?array $routeParams = null;
	private IRequest&MockObject $request;
	private WopiMapper&MockObject $wopiMapper;
	private IRootFolder&MockObject $rootFolder;
	private LoggerInterface&MockObject $logger;
	private LogThrottle $logThrottle;
	private File&MockObject $file;
	/** @var array<int, File&MockObject> the files the editor's folder finds, by id */
	private array $files = [];
	private bool $updateable = true;
	private WopiTokenLookup $tokenLookup;
	private WopiGateMiddleware $gate;
	private EditingState $editing;

	protected function setUp(): void {
		$this->editing = EditingState::on();
		$throttleCaches = $this->createMock(ICacheFactory::class);
		$throttleCaches->method('createLocal')->willReturn(new MemoryCache());
		$this->logThrottle = new LogThrottle($throttleCaches);
		$this->routeParams = null;
		$this->request = $this->createMock(RoutedRequest::class);
		// What the route matched, and the request's parameters: the same unless a test says so.
		$this->request->method('__get')->willReturnCallback(fn (string $name): ?array => $name === 'urlParams' ? $this->routeParams ?? $this->params : null);
		$this->request->method('getHeader')->willReturnCallback(fn (string $name): string => $this->headers[$name] ?? '');
		$this->request->method('getParam')->willReturnCallback(fn (string $name, mixed $default = null): mixed => $this->params[$name] ?? $default);

		$this->wopiMapper = $this->createMock(WopiMapper::class);
		$this->logger = $this->createMock(LoggerInterface::class);

		$this->file = $this->fileWithId(82);
		$userFolder = $this->createMock(Folder::class);
		$userFolder->method('getById')->willReturnCallback(fn (int $id): array => isset($this->files[$id]) ? [$this->files[$id]] : []);
		$this->rootFolder = $this->createMock(IRootFolder::class);
		$this->rootFolder->method('getUserFolder')->willReturn($userFolder);

		$users = $this->createMock(IUserManager::class);
		$users->method('get')->willReturnCallback(function (string $uid): IUser {
			$user = $this->createMock(IUser::class);
			$user->method('getUID')->willReturn($uid);
			$user->method('isEnabled')->willReturn(true);
			return $user;
		});
		$userScope = new WopiUserScope($this->createMock(IUserSession::class), new EncryptionMode($this->createMock(IEncryptionManager::class), $this->createMock(IAppConfig::class)));

		$accessToken = new AccessTokenReader($this->request);
		$this->tokenLookup = new WopiTokenLookup($accessToken, $this->wopiMapper);
		$this->gate = new WopiGateMiddleware(
			$this->request,
			$accessToken,
			$this->tokenLookup,
			new WopiSessionAccess($this->editing->availability(), $userScope, new WopiAccessResolver($this->rootFolder, $this->createMock(IShareManager::class), $users), $this->createMock(ISetupManager::class)),
			$this->wopiAddress(),
			$this->logger,
			$this->logThrottle,
		);
	}

	private function fileWithId(int $id): File&MockObject {
		$file = $this->createMock(File::class);
		$file->method('getId')->willReturn($id);
		$file->method('isReadable')->willReturn(true);
		$file->method('isUpdateable')->willReturnCallback(fn (): bool => $this->updateable);
		$file->method('getStorage')->willReturn($this->createMock(IStorage::class));
		$file->method('getInternalPath')->willReturn('files/report-' . $id . '.docx');
		$file->method('getMountPoint')->willReturn($this->createMock(IMountPoint::class));
		$parent = $this->createMock(Folder::class);
		$parent->method('isCreatable')->willReturn(true);
		$file->method('getParent')->willReturn($parent);
		$this->files[$id] = $file;
		return $file;
	}

	/** @param array<string, mixed> $overrides */
	private function token(array $overrides = []): Wopi {
		$wopi = new Wopi();
		$wopi->setFileid($overrides['fileid'] ?? 82);
		$wopi->setOwnerUid('alice');
		$wopi->setEditorUid('alice');
		StoredSession::issuedWith($wopi, $overrides['canwrite'] ?? true, $overrides['hideDownload'] ?? false);
		$this->wopiMapper->method('getWopiForToken')->willReturn($wopi);

		return $wopi;
	}

	/** For a controller whose PutFile isn't called. */
	private function idleSessionAccess(): WopiSessionAccess {
		return new WopiSessionAccess(
			$this->editing->availability(),
			new WopiUserScope($this->createMock(IUserSession::class), new EncryptionMode($this->createMock(IEncryptionManager::class), $this->createMock(IAppConfig::class))),
			new WopiAccessResolver($this->createMock(IRootFolder::class), $this->createMock(IShareManager::class), $this->createMock(IUserManager::class)),
			$this->createMock(ISetupManager::class),
		);
	}

	private function controller(): WopiController {
		return new WopiController('office', $this->request, $this->createMock(WopiLockMapper::class), $this->createMock(ILockManager::class), $this->logger, $this->createMock(IFilenameValidator::class), $this->idleSessionAccess(), $this->createMock(ITempManager::class), $this->logThrottle, $this->fileLocation(), $this->relativeFiles(), $this->keyLoader(), $this->folderLock(), $this->idleFilesLock(), new FileVersion($this->createMock(WriteCounts::class)), new SaveLock($this->createMock(WopiLockMapper::class), $this->createMock(Sleeper::class), $this->createMock(LoggerInterface::class)), new ReaderWait($this->createMock(ILockingProvider::class), new Sleeper(), $this->createMock(ITimeFactory::class), $this->logger), $this->sessionVersions());
	}

	/**
	 * The status the gate answers, or 0 when it lets the request through.
	 */
	private function gateStatus(string $method, ?WopiController $controller = null): int {
		$controller ??= $this->controller();
		try {
			$this->gate->beforeController($controller, $method);
			return 0;
		} catch (\Exception $e) {
			$response = $this->gate->afterException($controller, $method, $e);
			$this->assertInstanceOf(JSONResponse::class, $response);
			$this->assertSame([], $response->getData(), 'a refusal carries no body');
			return $response->getStatus();
		}
	}

	private function context(WopiController $controller): WopiRequestContext {
		$context = (new \ReflectionProperty(WopiController::class, 'context'))->getValue($controller);
		$this->assertInstanceOf(WopiRequestContext::class, $context);
		return $context;
	}

	/** @return array<string, array{string, array<string, string>}> */
	public static function endpoints(): array {
		return [
			'CheckFileInfo' => ['checkFileInfo', []],
			'GetFile' => ['getFile', []],
			'PutFile' => ['putFile', ['X-WOPI-Override' => 'PUT']],
			'LOCK' => ['executeOperation', ['X-WOPI-Override' => 'LOCK']],
		];
	}

	// --- the status table, per endpoint ---

	/** @param array<string, string> $headers */
	#[DataProvider('endpoints')]
	public function testAValidTokenIsLetThrough(string $method, array $headers): void {
		$this->headers = $headers;
		$this->token();

		$this->assertSame(0, $this->gateStatus($method));
	}

	/** @param array<string, string> $headers */
	#[DataProvider('endpoints')]
	public function testNoTokenIs401(string $method, array $headers): void {
		$this->headers = $headers;
		$this->params = ['fileId' => '82_ocinst'];
		$this->wopiMapper->expects($this->never())->method('getWopiForToken');

		$this->assertSame(Http::STATUS_UNAUTHORIZED, $this->gateStatus($method));
	}

	/** @param array<string, string> $headers */
	#[DataProvider('endpoints')]
	public function testUnknownTokenIs401(string $method, array $headers): void {
		$this->headers = $headers;
		$this->wopiMapper->method('getWopiForToken')->willThrowException(new UnknownTokenException('unknown'));

		$this->assertSame(Http::STATUS_UNAUTHORIZED, $this->gateStatus($method));
	}

	/** @param array<string, string> $headers */
	#[DataProvider('endpoints')]
	public function testExpiredTokenIs401(string $method, array $headers): void {
		$this->headers = $headers;
		$this->wopiMapper->method('getWopiForToken')->willThrowException(new ExpiredTokenException('expired'));

		$this->assertSame(Http::STATUS_UNAUTHORIZED, $this->gateStatus($method));
	}

	/** @param array<string, string> $headers */
	#[DataProvider('endpoints')]
	public function testTokenForAnotherFileIs404(string $method, array $headers): void {
		$this->headers = $headers;
		$this->fileWithId(83);
		$this->token(['fileid' => 83]);
		$this->params['fileId'] = '83_ocinst';
		$this->assertSame(0, $this->gateStatus($method), 'the token is good for its own file');

		// The token's file still resolves, so only the gate's file id check can refuse this.
		$this->params['fileId'] = '82_ocinst';
		$this->assertSame(Http::STATUS_NOT_FOUND, $this->gateStatus($method));
	}

	/** @param array<string, string> $headers */
	#[DataProvider('endpoints')]
	public function testARouteIdThatOnlyCastsToTheTokensIs404(string $method, array $headers): void {
		$this->headers = $headers;
		$this->params['fileId'] = '082_ocinst';
		$this->token();

		$this->assertSame(Http::STATUS_NOT_FOUND, $this->gateStatus($method));
	}

	/** @return array<string, array{string}> */
	public static function otherAddresses(): array {
		return [
			'the bare file id' => ['82'],
			'no instance id' => ['82_'],
			'another server' => ['82_ocother'],
			'more after the instance id' => ['82_ocinstx'],
			'a third part' => ['82_ocinst_1'],
			'no separator' => ['82ocinst'],
			'another spelling of the number' => ['082_ocinst'],
			'another file' => ['83_ocinst'],
			'another letter case' => ['82_OCINST'],
		];
	}

	#[DataProvider('otherAddresses')]
	public function testOnlyTheFilesOwnAddressIsLetThrough(string $routeId): void {
		$this->token();
		$this->params['fileId'] = $routeId;

		foreach (self::endpoints() as $name => [$method, $headers]) {
			$this->headers = $headers;
			$this->assertSame(Http::STATUS_NOT_FOUND, $this->gateStatus($method), $name);
		}
	}

	/** The controller is given the parameter; the address names the route. Each has to be exact on its own. */
	#[DataProvider('otherAddresses')]
	public function testNeitherTheRouteNorTheParameterMayDiffer(string $other): void {
		$this->token();

		foreach ([[$other, '82_ocinst'], ['82_ocinst', $other]] as [$route, $parameter]) {
			$this->routeParams = ['fileId' => $route];
			$this->params['fileId'] = $parameter;
			$this->assertSame(Http::STATUS_NOT_FOUND, $this->gateStatus('checkFileInfo'), "route $route, parameter $parameter");
		}
	}

	public function testARequestWithoutARouteParameterIs404(): void {
		$this->token();
		$this->routeParams = [];

		$this->assertSame(Http::STATUS_NOT_FOUND, $this->gateStatus('checkFileInfo'));
	}

	public function testAParameterThatIsNotTextIs404WithoutAWarning(): void {
		$this->token();
		$this->routeParams = ['fileId' => '82_ocinst'];
		$this->params['fileId'] = ['82_ocinst'];

		$this->assertSame(Http::STATUS_NOT_FOUND, $this->gateStatus('checkFileInfo'));
	}

	public function testAnUnknownTokenIs401WhateverAddressItNames(): void {
		$this->params['fileId'] = '82';
		$this->wopiMapper->method('getWopiForToken')->willThrowException(new UnknownTokenException('unknown'));

		$this->assertSame(Http::STATUS_UNAUTHORIZED, $this->gateStatus('checkFileInfo'));
	}

	public function testAServerWithoutAnInstanceIdIs500AndSaysSoInTheLog(): void {
		$this->token();
		$this->setUpGateWith($this->rootFolder, instanceId: '');
		$this->logger->expects($this->once())->method('log')
			->with(LogLevel::ERROR, $this->anything(), $this->callback(
				static fn (array $context): bool => str_contains((string)$context['exception']?->getMessage(), 'instanceid'),
			));

		$this->assertSame(Http::STATUS_INTERNAL_SERVER_ERROR, $this->gateStatus('checkFileInfo'));
	}

	/** @return array<string, array{\Throwable}> */
	public static function noAccess(): array {
		return [
			'file gone' => [new NotFoundException('gone')],
			'not permitted' => [new NotPermittedException('no')],
			'no such user' => [new UserNotFoundException('none')],
		];
	}

	#[DataProvider('noAccess')]
	public function testNoAccessIs404OnEveryEndpoint(\Throwable $failure): void {
		$this->rootFolder = $this->createMock(IRootFolder::class);
		$this->rootFolder->method('getUserFolder')->willThrowException($failure);
		$this->setUpGateWith($this->rootFolder);
		$this->token();

		foreach (self::endpoints() as $name => [$method, $headers]) {
			$this->headers = $headers;
			$this->assertSame(Http::STATUS_NOT_FOUND, $this->gateStatus($method), $name);
		}
	}

	public function testAnUnexpectedFailureIsLoggedAndAnswered500WithoutDetail(): void {
		$this->rootFolder = $this->createMock(IRootFolder::class);
		$this->rootFolder->method('getUserFolder')->willThrowException(new \RuntimeException('storage exploded'));
		$this->setUpGateWith($this->rootFolder);
		$this->token();
		$this->logger->expects($this->once())->method('log')->with(
			LogLevel::ERROR,
			$this->anything(),
			$this->callback(static fn (array $context): bool => ($context['exception'] ?? null) instanceof \RuntimeException),
		);

		$this->assertSame(Http::STATUS_INTERNAL_SERVER_ERROR, $this->gateStatus('checkFileInfo'));
	}

	public function testADisabledEditorIsRefusedBeforeTheGateActsAsThem(): void {
		$users = $this->createMock(IUserManager::class);
		$users->method('get')->willReturnCallback(function (string $uid): IUser {
			$user = $this->createMock(IUser::class);
			$user->method('getUID')->willReturn($uid);
			$user->method('isEnabled')->willReturn(false);
			return $user;
		});
		$actedAs = [];
		$userSession = $this->createMock(IUserSession::class);
		$userSession->method('setVolatileActiveUser')->willReturnCallback(static function (?IUser $user) use (&$actedAs): void {
			$actedAs[] = $user?->getUID();
		});
		$this->gate = new WopiGateMiddleware(
			$this->request,
			new AccessTokenReader($this->request),
			$this->tokenLookup,
			new WopiSessionAccess($this->editing->availability(), new WopiUserScope($userSession, new EncryptionMode($this->createMock(IEncryptionManager::class), $this->createMock(IAppConfig::class))), new WopiAccessResolver($this->rootFolder, $this->createMock(IShareManager::class), $users), $this->createMock(ISetupManager::class)),
			$this->wopiAddress(),
			$this->logger,
			$this->logThrottle,
		);
		$this->token();

		$this->assertSame(Http::STATUS_NOT_FOUND, $this->gateStatus('checkFileInfo'));
		$this->assertSame([], $actedAs, 'the gate acted as a disabled editor');
	}

	public function testUnavailableStorageIs503(): void {
		$this->rootFolder = $this->createMock(IRootFolder::class);
		$this->rootFolder->method('getUserFolder')->willThrowException(
			// Its constructor needs the server's translations; the gate only looks at its class.
			(new \ReflectionClass(StorageNotAvailableException::class))->newInstanceWithoutConstructor(),
		);
		$this->setUpGateWith($this->rootFolder);
		$this->token();
		// Without the exception, which holds paths of users' files.
		$this->logger->expects($this->once())->method('log')->with(
			LogLevel::WARNING,
			$this->anything(),
			LoggedErrorKind::with(['fileId' => 82, 'status' => 503, 'reason' => 'Storage not available'], StorageNotAvailableException::class),
		);

		$this->assertSame(Http::STATUS_SERVICE_UNAVAILABLE, $this->gateStatus('checkFileInfo'));
	}

	/** @return array<string, array{string, string, int}> */
	public static function refusalLogLevels(): array {
		return [
			'no token' => ['no token', LogLevel::DEBUG, Http::STATUS_UNAUTHORIZED],
			'unknown token' => ['unknown token', LogLevel::DEBUG, Http::STATUS_UNAUTHORIZED],
			'token for another file' => ['another file', LogLevel::WARNING, Http::STATUS_NOT_FOUND],
			'file gone' => ['file gone', LogLevel::INFO, Http::STATUS_NOT_FOUND],
			'right missing' => ['right missing', LogLevel::INFO, Http::STATUS_FORBIDDEN],
			'unsupported override' => ['unsupported override', LogLevel::INFO, Http::STATUS_NOT_IMPLEMENTED],
			'storage unavailable' => ['storage unavailable', LogLevel::WARNING, Http::STATUS_SERVICE_UNAVAILABLE],
			'unexpected failure' => ['unexpected', LogLevel::ERROR, Http::STATUS_INTERNAL_SERVER_ERROR],
		];
	}

	#[DataProvider('refusalLogLevels')]
	public function testEachRefusalIsLoggedAtItsLevel(string $refusal, string $level, int $status): void {
		$method = 'checkFileInfo';
		$failure = match ($refusal) {
			'file gone' => new NotFoundException('gone'),
			// Its constructor needs the server's translations; the gate only looks at its class.
			'storage unavailable' => (new \ReflectionClass(StorageNotAvailableException::class))->newInstanceWithoutConstructor(),
			'unexpected' => new \RuntimeException('storage exploded'),
			default => null,
		};
		if ($failure !== null) {
			$this->rootFolder = $this->createMock(IRootFolder::class);
			$this->rootFolder->method('getUserFolder')->willThrowException($failure);
			$this->setUpGateWith($this->rootFolder);
		}
		switch ($refusal) {
			case 'no token':
				unset($this->params['access_token']);
				break;
			case 'unknown token':
				$this->wopiMapper->method('getWopiForToken')->willThrowException(new UnknownTokenException('Could not find token.'));
				break;
			case 'another file':
				$this->fileWithId(83);
				$this->token(['fileid' => 83]);
				break;
			case 'right missing':
				$this->updateable = false;
				$this->token();
				$method = 'putFile';
				break;
			case 'unsupported override':
				$this->headers = ['X-WOPI-Override' => 'PUT_USER_INFO'];
				$this->token();
				$method = 'executeOperation';
				break;
			default:
				$this->token();
		}
		$this->logger->expects($this->once())->method('log')->with($level, $this->stringContains('WOPI request'), $this->anything());

		$this->assertSame($status, $this->gateStatus($method));
	}

	/** @return array<string, array{WopiRequestRefused, string}> */
	public static function refusalsLoggedOnEveryRequest(): array {
		return [
			// Every autosave of every open editor during a storage outage.
			'storage unavailable' => [WopiRequestRefused::unavailable('Storage not available', new \RuntimeException('offline')), LogLevel::DEBUG],
			'token for another file' => [WopiRequestRefused::anotherFilesToken('Token is for another file', 82), LogLevel::DEBUG],
			// An unexpected failure is logged each time.
			'unexpected failure' => [WopiRequestRefused::failed(new \RuntimeException('storage exploded')), LogLevel::ERROR],
		];
	}

	/**
	 * Each log line of a WOPI request carries its URL, and with it the access token of editors that send it
	 * there: a warning a caller can repeat is logged once in five minutes, and its repeats at debug.
	 */
	#[DataProvider('refusalsLoggedOnEveryRequest')]
	public function testARepeatedWarningIsLoggedAtDebug(WopiRequestRefused $refusal, string $repeatedAt): void {
		$levels = [];
		$this->logger->method('log')->willReturnCallback(static function (string $level) use (&$levels): void {
			$levels[] = $level;
		});

		$this->gate->afterException($this->controller(), 'checkFileInfo', $refusal);
		$this->gate->afterException($this->controller(), 'checkFileInfo', $refusal);

		$this->assertSame([$refusal->level, $repeatedAt], $levels);
	}

	/**
	 * The throttle holds a warning per status and file: a second storage going offline, or a token tried
	 * on one file after another, is still a warning.
	 */
	public function testAWarningForAnotherFileOrStatusIsNotHeldBack(): void {
		$levels = [];
		$this->logger->method('log')->willReturnCallback(static function (string $level) use (&$levels): void {
			$levels[] = $level;
		});
		$refuse = function (string $fileId, WopiRequestRefused $refusal): void {
			$this->params['fileId'] = $fileId;
			$this->gate->afterException($this->controller(), 'checkFileInfo', $refusal);
		};

		$refuse('82', WopiRequestRefused::unavailable('Storage not available', new \RuntimeException('offline')));
		$refuse('83', WopiRequestRefused::unavailable('Storage not available', new \RuntimeException('offline')));
		$refuse('84', WopiRequestRefused::anotherFilesToken('Token is for another file', 82));
		$refuse('84', WopiRequestRefused::anotherFilesToken('Token is for another file', 85));

		$this->assertSame([LogLevel::WARNING, LogLevel::WARNING, LogLevel::WARNING, LogLevel::WARNING], $levels);
	}

	public function testOnlyAFileInUseTellsTheEditorWhenToTryAgain(): void {
		$busy = $this->gate->afterException($this->controller(), 'putFile', WopiRequestRefused::busy('The file is in use', new LockedException('files/report.docx')));
		$offline = $this->gate->afterException($this->controller(), 'putFile', WopiRequestRefused::unavailable('Storage not available', new \RuntimeException('offline')));

		$this->assertSame(Http::STATUS_SERVICE_UNAVAILABLE, $busy->getStatus());
		// Response::getHeaders() needs a running server.
		$headers = new \ReflectionProperty(Response::class, 'headers');
		$this->assertSame('5', $headers->getValue($busy)['Retry-After'] ?? null);
		$this->assertArrayNotHasKey('X-WOPI-Lock', $headers->getValue($busy), 'it is no lock conflict');
		$this->assertArrayNotHasKey('Retry-After', $headers->getValue($offline));
	}

	/** The file a caller names is theirs to choose: one token tried on file after file is one warning, not one each. */
	public function testATokenTriedOnFileAfterFileIsOneWarning(): void {
		$levels = [];
		$this->logger->method('log')->willReturnCallback(static function (string $level) use (&$levels): void {
			$levels[] = $level;
		});
		$this->token();

		foreach (['83', '84', '85'] as $fileId) {
			$this->params['fileId'] = $fileId;
			$this->assertSame(Http::STATUS_NOT_FOUND, $this->gateStatus('checkFileInfo'));
		}

		$this->assertSame([LogLevel::WARNING, LogLevel::DEBUG, LogLevel::DEBUG], $levels);
	}

	/** The route's fileId is the caller's text until it is cast: a refusal logs only the number. */
	public function testARefusalLogsTheFileIdAsANumber(): void {
		$this->token();
		$this->params['fileId'] = "82\nforged log line";
		$this->logger->expects($this->once())->method('log')
			->with(LogLevel::WARNING, $this->anything(), $this->callback(static fn (array $context): bool => $context['fileId'] === 82));

		$this->assertSame(Http::STATUS_NOT_FOUND, $this->gateStatus('checkFileInfo'));
	}

	/** The number stays readable in the log whatever follows it in the route. */
	public function testARefusedAddressIsLoggedByItsFileNumber(): void {
		$this->token();
		$this->params['fileId'] = '82_ocother';
		$this->logger->expects($this->once())->method('log')
			->with(LogLevel::WARNING, $this->anything(), $this->callback(static fn (array $context): bool => $context['fileId'] === 82));

		$this->assertSame(Http::STATUS_NOT_FOUND, $this->gateStatus('checkFileInfo'));
	}

	private function setUpGateWith(IRootFolder $rootFolder, string $instanceId = 'ocinst'): void {
		$users = $this->createMock(IUserManager::class);
		$users->method('get')->willReturnCallback(function (string $uid): IUser {
			$user = $this->createMock(IUser::class);
			$user->method('getUID')->willReturn($uid);
			$user->method('isEnabled')->willReturn(true);
			return $user;
		});
		$this->gate = new WopiGateMiddleware(
			$this->request,
			new AccessTokenReader($this->request),
			$this->tokenLookup,
			new WopiSessionAccess($this->editing->availability(), new WopiUserScope($this->createMock(IUserSession::class), new EncryptionMode($this->createMock(IEncryptionManager::class), $this->createMock(IAppConfig::class))), new WopiAccessResolver($rootFolder, $this->createMock(IShareManager::class), $users), $this->createMock(ISetupManager::class)),
			$this->wopiAddress(instanceId: $instanceId),
			$this->logger,
			$this->logThrottle,
		);
	}

	// --- rights ---

	public function testMissingRightIs403(): void {
		$this->updateable = false;
		$this->token();

		$this->assertSame(Http::STATUS_FORBIDDEN, $this->gateStatus('putFile'));
		$this->headers = ['X-WOPI-Override' => 'LOCK'];
		$this->assertSame(Http::STATUS_FORBIDDEN, $this->gateStatus('executeOperation'));
		$this->headers = [];
		$this->assertSame(0, $this->gateStatus('checkFileInfo'));
	}

	public function testATokenIssuedReadOnlyStaysReadOnly(): void {
		$this->token(['canwrite' => false]);
		$controller = $this->controller();

		$this->assertSame(Http::STATUS_FORBIDDEN, $this->gateStatus('putFile'));
		$this->assertSame(0, $this->gateStatus('checkFileInfo', $controller));
		$this->assertFalse($this->context($controller)->rights->has(WopiRight::Write));
	}

	/** @return array<string, array{?string}> */
	public static function ceilingsThatGrantNothing(): array {
		return [
			'none stored' => [null],
			'an empty list' => [''],
			'only names no right carries' => ['read,Admin'],
		];
	}

	/** The stored ceiling is an allow-list: a session whose list names no right may not even read. */
	#[DataProvider('ceilingsThatGrantNothing')]
	public function testASessionWhoseCeilingNamesNoRightIsRefused(?string $ceiling): void {
		$this->token()->setRightsCeiling($ceiling);

		$this->assertSame(Http::STATUS_FORBIDDEN, $this->gateStatus('checkFileInfo'));
		$this->assertSame(Http::STATUS_FORBIDDEN, $this->gateStatus('getFile'));
	}

	/** @return array<string, array{bool, int, bool}> */
	public static function renameByToken(): array {
		return [
			'issued with write' => [true, 0, true],
			'issued read-only' => [false, Http::STATUS_FORBIDDEN, false],
		];
	}

	/**
	 * Today's permissions allow the rename in both cases, as when a share is widened after the token
	 * was issued; only the token's ceiling can keep it out.
	 */
	#[DataProvider('renameByToken')]
	public function testATokenIssuedReadOnlyNeverGainsRename(bool $canWrite, int $renameStatus, bool $hasRename): void {
		$this->token(['canwrite' => $canWrite]);

		$this->headers = ['X-WOPI-Override' => 'RENAME_FILE'];
		$this->assertSame($renameStatus, $this->gateStatus('executeOperation'));

		$this->headers = [];
		$controller = $this->controller();
		$this->assertSame(0, $this->gateStatus('checkFileInfo', $controller));
		$this->assertSame($hasRename, $this->context($controller)->rights->has(WopiRight::Rename));
	}

	public function testATokenIssuedWithoutDownloadStaysWithoutIt(): void {
		$this->token(['hideDownload' => true]);
		$controller = $this->controller();

		$this->assertSame(0, $this->gateStatus('checkFileInfo', $controller));
		$this->assertSame([WopiRight::Read, WopiRight::Write, WopiRight::Rename], RightsList::of($this->context($controller)->rights));
	}

	/**
	 * No endpoint reports Download today, so it's asked for here by an endpoint made up for the test:
	 * the token's ceiling has to hold for any right an endpoint asks for.
	 *
	 * @return array<string, array{bool, list<WopiRight>}>
	 */
	public static function downloadByToken(): array {
		return [
			'issued with download' => [false, [WopiRight::Read, WopiRight::Download]],
			'issued without download' => [true, [WopiRight::Read]],
		];
	}

	/** @param list<WopiRight> $rights */
	#[DataProvider('downloadByToken')]
	public function testDownloadIsNeverMoreThanTheTokenWasIssuedWith(bool $hideDownload, array $rights): void {
		$this->token(['hideDownload' => $hideDownload]);
		$controller = new class('office', $this->request, $this->createMock(WopiLockMapper::class), $this->createMock(ILockManager::class), $this->logger, $this->createMock(IFilenameValidator::class), $this->idleSessionAccess(), $this->createMock(ITempManager::class), $this->logThrottle, $this->fileLocation(), $this->relativeFiles(), $this->keyLoader(), $this->folderLock(), $this->idleFilesLock(), new FileVersion($this->createMock(WriteCounts::class)), new SaveLock($this->createMock(WopiLockMapper::class), $this->createMock(Sleeper::class), $this->createMock(LoggerInterface::class)), new ReaderWait($this->createMock(ILockingProvider::class), new Sleeper(), $this->createMock(ITimeFactory::class), $this->logger), $this->sessionVersions()) extends WopiController {
			#[WopiEndpoint(requires: WopiRight::Read, reports: [WopiRight::Download])]
			public function reportsDownload(int $fileId): JSONResponse {
				return new JSONResponse([]);
			}
		};

		$this->assertSame(0, $this->gateStatus('reportsDownload', $controller));
		$this->assertSame($rights, RightsList::of($this->context($controller)->rights));
	}

	/** @return array<string, array{string, int}> */
	public static function overridesForAReadOnlySession(): array {
		return [
			'LOCK' => ['LOCK', Http::STATUS_FORBIDDEN],
			'REFRESH_LOCK' => ['REFRESH_LOCK', Http::STATUS_FORBIDDEN],
			'RENAME_FILE' => ['RENAME_FILE', Http::STATUS_FORBIDDEN],
			'UNLOCK' => ['UNLOCK', Http::STATUS_FORBIDDEN],
			'GET_LOCK' => ['GET_LOCK', 0],
		];
	}

	#[DataProvider('overridesForAReadOnlySession')]
	public function testEachOverrideNeedsItsRight(string $override, int $status): void {
		$this->updateable = false;
		$this->token();
		$this->headers = ['X-WOPI-Override' => $override];

		$this->assertSame($status, $this->gateStatus('executeOperation'));
	}

	/** As the spec: where CheckFileInfo says UserCanNotWriteRelative, PutRelativeFile is 501, not 403. */
	public function testASessionThatMayNotSaveACopyGets501(): void {
		$this->token(['hideDownload' => true]);
		$this->headers = ['X-WOPI-Override' => 'PUT_RELATIVE'];

		$this->assertSame(Http::STATUS_NOT_IMPLEMENTED, $this->gateStatus('executeOperation'));
	}

	public function testTheContextCarriesTheOverride(): void {
		$this->token();
		$this->headers = ['X-WOPI-Override' => 'GET_LOCK'];
		$controller = $this->controller();

		$this->assertSame(0, $this->gateStatus('executeOperation', $controller));
		$this->assertSame(WopiOverride::GetLock, $this->context($controller)->override);
		$this->assertSame($this->file, $this->context($controller)->file);
	}

	public function testAnUnsupportedOverrideIs501OnceTheTokenChecksOut(): void {
		$this->headers = ['X-WOPI-Override' => 'PUT_USER_INFO'];
		$this->token();
		$this->assertSame(Http::STATUS_NOT_IMPLEMENTED, $this->gateStatus('executeOperation'));
	}

	public function testAnUnsupportedOverrideWithAnUnknownTokenIs401(): void {
		$this->headers = ['X-WOPI-Override' => 'PUT_USER_INFO'];
		$this->wopiMapper->method('getWopiForToken')->willThrowException(new UnknownTokenException('unknown'));
		$this->assertSame(Http::STATUS_UNAUTHORIZED, $this->gateStatus('executeOperation'));
	}

	// --- while editing in Nextcloud Office is off (a legacy app enabled again: the rollback) ---

	/** @return array<string, array{string, array<string, string>, int}> */
	public static function changesWhileEditingIsOff(): array {
		return [
			'PutFile' => ['putFile', ['X-WOPI-Override' => 'PUT'], Http::STATUS_FORBIDDEN],
			'LOCK' => ['executeOperation', ['X-WOPI-Override' => 'LOCK'], Http::STATUS_FORBIDDEN],
			'REFRESH_LOCK' => ['executeOperation', ['X-WOPI-Override' => 'REFRESH_LOCK'], Http::STATUS_FORBIDDEN],
			'RENAME_FILE' => ['executeOperation', ['X-WOPI-Override' => 'RENAME_FILE'], Http::STATUS_FORBIDDEN],
			// Changes no file, and a lock left behind would refuse the next session's LOCK until it expired.
			'UNLOCK' => ['executeOperation', ['X-WOPI-Override' => 'UNLOCK'], 0],
		];
	}

	/** @param array<string, string> $headers */
	#[DataProvider('changesWhileEditingIsOff')]
	public function testWhileEditingIsOffASessionCanNotChangeTheFile(string $method, array $headers, int $status): void {
		$this->editing->enabledApps = ['richdocuments'];
		$this->token();
		$this->headers = $headers;

		$this->assertSame($status, $this->gateStatus($method));
	}

	/** @return array<string, array{bool, bool}> whether the file is updateable, whether the token may write */
	public static function readOnlySessions(): array {
		return [
			'read-only file' => [false, true],
			'read-only token' => [true, false],
		];
	}

	#[DataProvider('readOnlySessions')]
	public function testWhileEditingIsOffAReadOnlySessionStillCanNotUnlock(bool $updateable, bool $tokenMayWrite): void {
		$this->editing->enabledApps = ['richdocuments'];
		$this->updateable = $updateable;
		$this->token(['canwrite' => $tokenMayWrite]);
		$this->headers = ['X-WOPI-Override' => 'UNLOCK'];

		$this->assertSame(Http::STATUS_FORBIDDEN, $this->gateStatus('executeOperation'));
	}

	/** Save As writes a new file: as the spec, where UserCanNotWriteRelative is reported, 501. */
	public function testWhileEditingIsOffASessionCanNotSaveACopy(): void {
		$this->editing->enabledApps = ['richdocuments'];
		$this->token();
		$this->headers = ['X-WOPI-Override' => 'PUT_RELATIVE'];

		$this->assertSame(Http::STATUS_NOT_IMPLEMENTED, $this->gateStatus('executeOperation'));
	}

	public function testWhileEditingIsOffASessionStillReadsAndIsToldItCanNotWrite(): void {
		$this->editing->enabledApps = ['richdocuments'];
		$this->token();
		$controller = $this->controller();

		$this->assertSame(0, $this->gateStatus('checkFileInfo', $controller));
		$rights = $this->context($controller)->rights;
		$this->assertTrue($rights->has(WopiRight::Read));
		$this->assertFalse($rights->has(WopiRight::Write), 'CheckFileInfo answers UserCanWrite: false');
		$this->assertFalse($rights->has(WopiRight::Rename));
		$this->assertFalse($rights->has(WopiRight::WriteRelative), 'CheckFileInfo answers UserCanNotWriteRelative: true');
		$this->assertSame(0, $this->gateStatus('getFile'));
	}

	public function testWhileEditingIsOnASessionKeepsItsWrite(): void {
		$this->token();
		$controller = $this->controller();

		$this->assertSame(0, $this->gateStatus('checkFileInfo', $controller));
		$this->assertTrue($this->context($controller)->rights->has(WopiRight::Write));
	}

	// --- fails closed ---

	public function testAMethodWithoutAnEndpointAttributeIsRefused(): void {
		$this->token();
		$controller = new class('office', $this->request, $this->createMock(WopiLockMapper::class), $this->createMock(ILockManager::class), $this->logger, $this->createMock(IFilenameValidator::class), $this->idleSessionAccess(), $this->createMock(ITempManager::class), $this->logThrottle, $this->fileLocation(), $this->relativeFiles(), $this->keyLoader(), $this->folderLock(), $this->idleFilesLock(), new FileVersion($this->createMock(WriteCounts::class)), new SaveLock($this->createMock(WopiLockMapper::class), $this->createMock(Sleeper::class), $this->createMock(LoggerInterface::class)), new ReaderWait($this->createMock(ILockingProvider::class), new Sleeper(), $this->createMock(ITimeFactory::class), $this->logger), $this->sessionVersions()) extends WopiController {
			public function unguarded(int $fileId): JSONResponse {
				return new JSONResponse(['reached' => $fileId]);
			}
		};
		$this->logger->expects($this->once())->method('error')->with(
			$this->stringContains('{method}'),
			$this->equalTo(['method' => 'unguarded']),
		);

		$this->assertSame(Http::STATUS_FORBIDDEN, $this->gateStatus('unguarded', $controller));
	}

	public function testEveryRoutedWopiMethodCarriesExactlyOneEndpointAttribute(): void {
		$routed = [];
		foreach ((new \ReflectionClass(WopiController::class))->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
			if ($method->getAttributes(FrontpageRoute::class) === []) {
				continue;
			}
			$routed[] = $method->getName();
			$count = count($method->getAttributes(WopiEndpoint::class)) + count($method->getAttributes(WopiOverrideEndpoint::class));
			$this->assertSame(1, $count, $method->getName());
		}
		$this->assertSame(['checkFileInfo', 'getFile', 'putFile', 'executeOperation'], $routed);
	}

	public function testOtherControllersAreLeftAlone(): void {
		$this->wopiMapper->expects($this->never())->method('getWopiForToken');

		$this->gate->beforeController($this->createMock(SettingsController::class), 'index');
		$this->addToAssertionCount(1);
	}

	// --- one lookup per request ---

	public function testTheProofCheckAndTheGateShareOneTokenLookup(): void {
		$wopi = new Wopi();
		$wopi->setFileid(82);
		$wopi->setEditorUid('alice');
		StoredSession::issuedWith($wopi);
		$this->wopiMapper->expects($this->once())->method('getWopiForToken')->willReturn($wopi);
		// The editor signs, but no keys are cached: the proof check looks the token up before it refreshes.
		$this->headers = ['X-WOPI-Proof' => 'proof'];
		$discovery = $this->createMock(DiscoveryService::class);
		$discovery->method('knownEditor')->willReturn(new KnownEditor(null));
		$discovery->expects($this->once())->method('refreshKnownEditor')->willReturn(new KnownEditor(null));
		$cacheFactory = $this->createMock(ICacheFactory::class);
		$cacheFactory->method('createLocal')->willReturn(new MemoryCache());
		$proof = new WopiProofMiddleware($this->request, $discovery, new WopiProofVerifier($this->createMock(ITimeFactory::class)), $this->createMock(IURLGenerator::class), $this->logger, new LogThrottle($cacheFactory), new AccessTokenReader($this->request), $this->tokenLookup, new WopiRequestProof());
		$controller = $this->controller();

		$proof->beforeController($controller, 'checkFileInfo');
		$this->assertSame(0, $this->gateStatus('checkFileInfo', $controller));
	}

	public function testARefusalFromElsewhereIsNotTheGatesToAnswer(): void {
		$this->expectException(\RuntimeException::class);
		$this->gate->afterException($this->controller(), 'checkFileInfo', new \RuntimeException('not ours'));
	}

	public function testRefusalsAreOnlyEverTheTableStatuses(): void {
		$statuses = [];
		foreach (['unauthorized', 'notFound'] as $factory) {
			$statuses[] = WopiRequestRefused::$factory('reason')->status;
		}
		$statuses[] = WopiRequestRefused::anotherFilesToken('reason', 82)->status;
		foreach (['forbidden', 'notImplemented'] as $factory) {
			$statuses[] = WopiRequestRefused::$factory('reason')->status;
		}
		$statuses[] = WopiRequestRefused::unavailable('reason', new \RuntimeException())->status;
		$statuses[] = WopiRequestRefused::busy('reason', new LockedException('path'))->status;
		$statuses[] = WopiRequestRefused::failed(new \RuntimeException())->status;

		$this->assertSame([401, 404, 404, 403, 501, 503, 503, 500], $statuses);
	}

	/** A file location service that finds no folder, so CheckFileInfo sends no location. */
	/** Files locking off, as without files_lock. */
	private function idleFilesLock(): FilesLockMirror {
		return new FilesLockMirror($this->createMock(ILockManager::class), $this->createMock(IRootFolder::class), $this->createMock(WopiLockMapper::class), $this->logger, $this->createMock(IUserSession::class), $this->createMock(IFileAccess::class), $this->logThrottle);
	}

	private function fileLocation(): WopiFileLocation {
		$rootFolder = $this->createMock(IRootFolder::class);
		$rootFolder->method('getUserFolder')->willReturn($this->createMock(Folder::class));
		return new WopiFileLocation($this->createMock(IURLGenerator::class), $rootFolder);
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

	private function sessionVersions(): SessionVersions {
		return new SessionVersions($this->createMock(WopiLockMapper::class), new FileVersion($this->createMock(WriteCounts::class)), $this->createMock(VersionList::class), $this->createMock(IUserSession::class), $this->logger, $this->logThrottle);
	}
}
