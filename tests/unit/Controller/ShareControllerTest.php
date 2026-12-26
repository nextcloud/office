<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Tests\Unit\Controller;

use OCA\Office\Controller\ShareController;
use OCA\Office\Db\Wopi;
use OCA\Office\Http\AccessTokenReader;
use OCA\Office\Http\EditWarningResponder;
use OCA\Office\Service\DiscoveryService;
use OCA\Office\Service\EditorActionChooser;
use OCA\Office\Service\EditorLaunchSettingsResolver;
use OCA\Office\Service\IssuedToken;
use OCA\Office\Service\WopiTokenIssuer;
use OCA\Office\Tests\Unit\Support\EditingState;
use OCA\Office\Tests\Unit\Support\WopiAddresses;
use OCP\App\IAppManager;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\RedirectResponse;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\AppFramework\PublicShareController;
use OCP\AppFramework\Services\IInitialState;
use OCP\Config\IUserConfig;
use OCP\Constants;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\Node;
use OCP\Files\NotFoundException;
use OCP\Files\NotPermittedException;
use OCP\IConfig;
use OCP\IRequest;
use OCP\ISession;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\IUserSession;
use OCP\L10N\IFactory;
use OCP\Share\IManager as IShareManager;
use OCP\Share\IShare;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

final class ShareControllerTest extends TestCase {
	use WopiAddresses;

	/** @var array<string, mixed> What the controller provided as initial state, by key. */
	private array $initialState = [];
	private IShare&MockObject $share;
	private Node $node;
	private ?string $urlsrc = 'http://eo-internal/hosting/wopi/word/edit?<rs=DC_LLCC&>';
	private bool $discoveryAvailable = true;
	private string $fileName = 'report.docx';
	private bool $updateable = false;
	/** The type the editor's actions were looked up for. */
	private ?string $askedExtension = null;
	private bool $phone = false;
	/** auto_logout as stored, or null for unset. */
	private mixed $autoLogout = true;
	private int $permissions = Constants::PERMISSION_READ;
	private ISession&MockObject $session;
	private IUserSession&MockObject $userSession;
	private WopiTokenIssuer&MockObject $tokenIssuer;
	private DiscoveryService&MockObject $discoveryService;
	private ShareController $controller;
	/** @var ?array{string, array<string, mixed>} The route the WOPI address was built from. */
	private ?array $addressed = null;
	private EditingState $editing;
	private IShareManager&MockObject $shareManager;

	protected function setUp(): void {
		$file = $this->createMock(File::class);
		$file->method('getId')->willReturn(82);
		$file->method('getName')->willReturnCallback(fn (): string => $this->fileName);
		$file->method('isUpdateable')->willReturnCallback(fn (): bool => $this->updateable);
		$this->node = $file;

		$this->share = $this->createMock(IShare::class);
		$this->share->method('getId')->willReturn('7');
		$this->share->method('getToken')->willReturn('shareTok');
		$this->share->method('getPermissions')->willReturnCallback(fn (): int => $this->permissions);
		$this->share->method('getShareOwner')->willReturn('alice');
		$this->share->method('getNode')->willReturnCallback(fn (): Node => $this->node);

		$this->shareManager = $shareManager = $this->createMock(IShareManager::class);
		$this->editing = EditingState::on();
		// Case-insensitive, as a database collation can be: a URL may spell the token unlike the share does.
		$shareManager->method('getShareByToken')->willReturnCallback(function (string $token): IShare {
			if (strtolower($token) !== 'sharetok') {
				throw new \OCP\Share\Exceptions\ShareNotFound();
			}
			return $this->share;
		});

		$this->session = $this->createMock(ISession::class);
		$this->userSession = $this->createMock(IUserSession::class);
		$this->tokenIssuer = $this->createMock(WopiTokenIssuer::class);

		$urlGenerator = $this->createMock(IURLGenerator::class);
		$urlGenerator->method('linkToRouteAbsolute')->willReturnCallback(function (string $route, array $params): string {
			$this->addressed = [$route, $params];
			return 'http://nc.local/index.php/apps/office/wopi/files/82_ocinst';
		});
		$urlGenerator->method('linkToRoute')->willReturn('/index.php/s/shareTok');

		$this->discoveryService = $this->createMock(DiscoveryService::class);
		$this->discoveryService->method('ensureAvailable')->willReturnCallback(fn (): bool => $this->discoveryAvailable);
		// One discovery read per open serves the support check and the choice of action.
		$this->discoveryService->expects($this->atMost(1))->method('getUrlSrcs')->willReturnCallback(function (string $extension): array {
			$this->askedExtension = $extension;
			return $this->urlsrc === null ? [] : [
				'edit' => $this->urlsrc,
				'view' => str_replace('/edit?', '/view?', $this->urlsrc),
				'mobileEdit' => str_replace('/edit?', '/edit?mobile=1&', $this->urlsrc),
				'mobileView' => str_replace('/edit?', '/view?mobile=1&', $this->urlsrc),
			];
		});

		$this->controller = new ShareController(
			'office',
			$this->createMock(IRequest::class),
			$shareManager,
			$this->session,
			$this->userSession,
			$this->tokenIssuer,
			$this->discoveryService,
			new EditorLaunchSettingsResolver($this->createMock(IFactory::class), $this->createMock(IUserSession::class), $this->createMock(IUserConfig::class), $this->createMock(IConfig::class), $this->createMock(IAppManager::class)),
			$urlGenerator,
			$this->wopiAddress($urlGenerator),
			$this->createMock(LoggerInterface::class),
			$this->initialStateRecorder(),
			new EditorActionChooser($this->request()),
			$this->systemConfig(),
			$this->editing->availability(),
			$this->editing->responder(),
			new EditWarningResponder($this->initialStateRecorder()),
		);
	}

	/** A logged-in visitor whose own folder doesn't hold the file. */
	private function withoutOwnAccess(): void {
		$this->tokenIssuer->method('nodesForUser')->willReturn([]);
		$this->tokenIssuer->expects($this->never())->method('forUser');
	}

	/** A logged-in visitor who reaches the file through their own folder too. */
	private function ownAccess(bool $updateable, string $name): void {
		$own = $this->createMock(File::class);
		$own->method('getName')->willReturn($name);
		$own->method('isUpdateable')->willReturn($updateable);
		$own->method('isReadable')->willReturn(true);
		$this->tokenIssuer->method('nodesForUser')->with(82)->willReturn([$own]);
	}

	/** A link that allows editing, to a file its owner can write. */
	private function writableLinkTo(string $name): void {
		$this->fileName = $name;
		$this->updateable = true;
		$this->permissions = \OCP\Constants::PERMISSION_READ | \OCP\Constants::PERMISSION_UPDATE;
	}

	private function assertAsked(mixed $response, string $fileName): void {
		$this->assertInstanceOf(TemplateResponse::class, $response);
		$this->assertSame('edit-warning', $response->getTemplateName());
		$this->assertSame(['edit-warning' => ['fileName' => $fileName]], $this->initialState);
	}

	public function testAsksAGuestBeforeEditingATypeSavingCanDamageAndIssuesNothing(): void {
		$this->writableLinkTo('letter.DOTM');
		$this->tokenIssuer->expects($this->never())->method('forShareLink');
		$this->tokenIssuer->expects($this->never())->method('forUser');
		$this->discoveryService->expects($this->never())->method('buildEditorUrl');

		$this->assertAsked($this->controller->openShare('shareTok'), 'letter.DOTM');
	}

	/** @return array<string, array{bool, bool, ?string, bool}> */
	public static function guestOpenings(): array {
		return [
			'edit chosen' => [true, 'edit', true],
			'read-only chosen' => [true, 'view', false],
			'read-only link' => [false, null, false],
			'read-only link, edit in the address' => [false, 'edit', false],
		];
	}

	/** $canWrite is what forShareLink is given: the share's permission, unless read-only was chosen. */
	#[\PHPUnit\Framework\Attributes\DataProvider('guestOpenings')]
	public function testOpensAGuestWithoutAskingAndNeverAddsAWriteRight(bool $linkWrites, ?string $mode, bool $canWrite): void {
		$this->writableLinkTo('letter.dotm');
		if (!$linkWrites) {
			$this->permissions = \OCP\Constants::PERMISSION_READ;
		}
		$this->tokenIssuer->expects($this->once())->method('forShareLink')
			->with(82, 'alice', 'shareTok', null, 'Guest', $canWrite, false)
			->willReturn($this->wopi());
		$this->editorUrlResolves();

		$this->assertInstanceOf(TemplateResponse::class, $this->controller->openShare('shareTok', mode: $mode));
		$this->assertSame(['editor'], array_keys($this->initialState));
	}

	/** The session could write as soon as the file can be written again, so it asks now. */
	public function testAsksAGuestEvenWhileTheFileCannotBeWritten(): void {
		$this->writableLinkTo('letter.dotm');
		$this->updateable = false;
		$this->tokenIssuer->expects($this->never())->method('forShareLink');

		$this->assertAsked($this->controller->openShare('shareTok'), 'letter.dotm');
	}

	/** The warning would say that the file exists and what it is. */
	public function testPendingPasswordComesBeforeTheWarning(): void {
		$this->writableLinkTo('letter.dotm');
		$this->passwordProtected();

		$this->assertInstanceOf(RedirectResponse::class, $this->controller->openShare('shareTok'));
		$this->assertSame([], $this->initialState);
	}

	public function testPendingPasswordComesBeforeTheWarningForALoggedInVisitorWithoutOwnAccess(): void {
		$this->writableLinkTo('letter.dotm');
		$this->loggedInAs('Bob');
		$this->passwordProtected();
		$this->withoutOwnAccess();

		$this->assertInstanceOf(RedirectResponse::class, $this->controller->openShare('shareTok'));
		$this->assertSame([], $this->initialState);
	}

	/** A recipient can rename what was shared with them. Their session is issued through their path. */
	public function testNamesTheFileAsTheVisitorsOwnPathDoes(): void {
		$this->loggedInAs('Bob');
		$this->ownAccess(true, 'renamed by bob.odt');
		$this->tokenIssuer->method('forUser')->willReturn($this->wopi());
		$this->editorUrlResolves();

		$this->controller->openShare('shareTok');

		$this->assertSame('odt', $this->askedExtension);
		$this->assertSame('renamed by bob.odt', $this->initialState['editor']['fileName']);
	}

	/** @return array<string, array{bool, class-string}> */
	public static function failedOwnLookups(): array {
		return [
			'no password' => [false, JSONResponse::class],
			'password pending' => [true, RedirectResponse::class],
		];
	}

	/** @param class-string $answer */
	#[\PHPUnit\Framework\Attributes\DataProvider('failedOwnLookups')]
	public function testAFailedLookupOfTheVisitorsOwnPathDoesNotFallBackToTheLink(bool $passwordPending, string $answer): void {
		$this->loggedInAs('Bob');
		if ($passwordPending) {
			$this->passwordProtected();
		}
		$this->tokenIssuer->method('nodesForUser')->willThrowException(new \RuntimeException('storage gone'));
		$this->tokenIssuer->expects($this->never())->method('forUser');
		$this->tokenIssuer->expects($this->never())->method('forShareLink');

		$response = $this->controller->openShare('shareTok');

		$this->assertInstanceOf($answer, $response);
		if (!$passwordPending) {
			$this->assertSame(Http::STATUS_INTERNAL_SERVER_ERROR, $response->getStatus());
		}
	}

	/** A visitor whose own files can't be reached at all has the link only, like a guest. */
	public function testAVisitorWhoseOwnLookupIsNotPermittedGetsTheLinksSession(): void {
		$this->loggedInAs('Bob');
		$this->tokenIssuer->method('nodesForUser')->willThrowException(new NotPermittedException());
		$this->tokenIssuer->expects($this->never())->method('forUser');
		$this->tokenIssuer->expects($this->once())->method('forShareLink')->willReturn($this->wopi());
		$this->editorUrlResolves();

		$this->assertInstanceOf(TemplateResponse::class, $this->controller->openShare('shareTok'));
	}

	public function testTheVisitorsSessionIsIssuedFromTheOneLookupTheWarningWasDecidedOn(): void {
		$this->loggedInAs('Bob');
		$own = $this->createMock(File::class);
		$own->method('getName')->willReturn('letter.odt');
		$own->method('isReadable')->willReturn(true);
		$own->method('isUpdateable')->willReturn(true);
		$this->tokenIssuer->expects($this->once())->method('nodesForUser')->with(82)->willReturn([$own]);
		$this->tokenIssuer->expects($this->once())->method('forUser')->with(82, false, [$own])->willReturn($this->wopi());
		$this->editorUrlResolves();

		$this->controller->openShare('shareTok');
	}

	/** Their session is their own, so their own rights decide, not the link's. */
	public function testAsksAVisitorWhoMayWriteThroughTheirOwnFolderDespiteAReadOnlyLink(): void {
		$this->writableLinkTo('letter.dotm');
		$this->permissions = \OCP\Constants::PERMISSION_READ;
		$this->loggedInAs('Bob');
		$this->ownAccess(true, 'from alice.dotm');
		$this->tokenIssuer->expects($this->never())->method('forUser');

		$this->assertAsked($this->controller->openShare('shareTok'), 'from alice.dotm');
	}

	public function testDoesNotAskAVisitorWhoMayOnlyReadInTheirOwnFolderDespiteAWritableLink(): void {
		$this->writableLinkTo('letter.dotm');
		$this->loggedInAs('Bob');
		$this->ownAccess(false, 'letter.dotm');
		$this->tokenIssuer->expects($this->once())->method('forUser')->with(82, false)->willReturn($this->wopi());
		$this->editorUrlResolves();

		$this->controller->openShare('shareTok');

		$this->assertSame(['editor'], array_keys($this->initialState));
	}

	public function testReadOnlyChosenReachesAVisitorsOwnSession(): void {
		$this->writableLinkTo('letter.dotm');
		$this->loggedInAs('Bob');
		$this->ownAccess(true, 'letter.dotm');
		$this->tokenIssuer->expects($this->once())->method('forUser')->with(82, true)->willReturn($this->wopi());
		$this->editorUrlResolves();

		$this->assertInstanceOf(TemplateResponse::class, $this->controller->openShare('shareTok', mode: 'view'));
	}

	/** System config whose auto_logout is $this->autoLogout as stored, or the caller's default when unset. */
	private function systemConfig(): IConfig {
		$config = $this->createMock(IConfig::class);
		$config->method('getSystemValue')->willReturnCallback(
			fn (string $key, mixed $default = ''): mixed => $key === 'auto_logout' ? ($this->autoLogout ?? $default) : $default,
		);
		return $config;
	}

	private function wopi(): IssuedToken {
		$wopi = new Wopi();
		$wopi->setServerHost('http://nc.local/');
		$wopi->setExpiry(1700036000);

		return new IssuedToken($wopi, 'tok123');
	}

	private function editorUrlResolves(): void {
		$this->discoveryService->method('buildEditorUrl')
			->willReturn('https://office.example.com:8443/hosting/wopi/word/edit?wopisrc=x&access_token=tok123');
	}

	private function loggedInAs(string $displayName): void {
		$user = $this->createMock(IUser::class);
		$user->method('getDisplayName')->willReturn($displayName);
		$user->method('getUID')->willReturn(strtolower($displayName));
		$this->userSession->method('isLoggedIn')->willReturn(true);
		$this->userSession->method('getUser')->willReturn($user);
	}

	private function passwordProtected(): void {
		$this->share->method('getPassword')->willReturn('hashed-password');
		$this->session->method('get')->willReturn(null);
	}

	/** The session as NC core leaves it once a visitor has entered link passwords at /s/{token}. */
	private function sessionHolds(array $values): void {
		$this->session->method('get')->willReturnCallback(fn (string $key): mixed => $values[$key] ?? null);
	}

	/** A request whose user agent is a phone's when $this->phone says so. */
	private function request(): IRequest {
		$request = $this->createMock(IRequest::class);
		$request->method('isUserAgent')->willReturnCallback(fn (): bool => $this->phone);
		return $request;
	}

	private function initialStateRecorder(): IInitialState {
		$initialState = $this->createMock(IInitialState::class);
		$initialState->method('provideInitialState')->willReturnCallback(function (string $key, mixed $data): void {
			$this->initialState[$key] = $data;
		});
		return $initialState;
	}

	public function testSharedEditorPageAllowsTheEditorUrlOrigin(): void {
		$this->tokenIssuer->method('forShareLink')->willReturn($this->wopi());
		$this->editorUrlResolves();

		$this->discoveryService->method('supportsAccessHeader')->willReturn(true);

		$response = $this->controller->openShare('shareTok');

		$this->assertInstanceOf(TemplateResponse::class, $response);
		$policy = $response->getContentSecurityPolicy()->buildPolicy();
		$this->assertMatchesRegularExpression('#frame-src [^;]*https://office\.example\.com:8443(;| |$)#', $policy);
		$this->assertMatchesRegularExpression('#form-action [^;]*https://office\.example\.com:8443(;| |$)#', $policy);
		$this->assertSame(1700036000000, $this->initialState['editor']['accessTokenTtl']);
		$this->assertSame('https://office.example.com:8443/hosting/wopi/word/edit?wopisrc=x&access_token=tok123', $this->initialState['editor']['editorUrl']);
		$this->assertSame([], $response->getParams(), 'the page data comes from the initial state');
		$this->assertSame(AccessTokenReader::HEADER, $this->initialState['editor']['accessTokenHeader']);
	}

	public function testTheEditorIsGivenTheSharedFilesAddressOnThisServer(): void {
		$this->tokenIssuer->method('forShareLink')->willReturn($this->wopi());
		$this->editorUrlResolves();

		$this->controller->openShare('shareTok');

		$this->assertSame(['office.wopi.checkFileInfo', ['fileId' => '82_ocinst']], $this->addressed);
	}

	public function testSharedEditorPageNamesNoTokenHeaderWhenTheEditorDoesNotAnnounceIt(): void {
		$this->tokenIssuer->method('forShareLink')->willReturn($this->wopi());
		$this->editorUrlResolves();
		$this->discoveryService->method('supportsAccessHeader')->willReturn(false);

		$response = $this->controller->openShare('shareTok');

		$this->assertInstanceOf(TemplateResponse::class, $response);
		$this->assertNull($this->initialState['editor']['accessTokenHeader']);
	}

	public function testUnusableEditorUrlFailsInsteadOfRenderingABlockedPage(): void {
		$this->tokenIssuer->method('forShareLink')->willReturn($this->wopi());
		$this->discoveryService->method('buildEditorUrl')->willReturn('/hosting/wopi/word/edit?access_token=tok123');

		$response = $this->controller->openShare('shareTok');

		$this->assertSame(Http::STATUS_INTERNAL_SERVER_ERROR, $response->getStatus());
	}

	/** @return array<string, array{bool, bool, string}> */
	public static function linkRights(): array {
		return [
			'view only' => [false, false, 'view?'],
			'can edit' => [true, false, 'edit?'],
			'view only, phone' => [false, true, 'view?mobile=1&'],
			'can edit, phone' => [true, true, 'edit?mobile=1&'],
		];
	}

	/** A session that can't write opens the editor's view action, and a phone its mobile editor. */
	#[\PHPUnit\Framework\Attributes\DataProvider('linkRights')]
	public function testOpensTheEditorsActionForWhatTheSessionWasIssuedWith(bool $canWrite, bool $phone, string $page): void {
		$this->phone = $phone;
		$issued = $this->wopi();
		$issued->session->setRightsCeiling(WopiTokenIssuer::ceiling($canWrite, false, throughLink: false)->names());
		$this->tokenIssuer->method('forShareLink')->willReturn($issued);
		$this->discoveryService->expects($this->once())->method('buildEditorUrl')
			->with('http://eo-internal/hosting/wopi/word/' . $page . '<rs=DC_LLCC&>', $this->anything(), 'tok123', $this->anything())
			->willReturn('https://office.example.com:8443/hosting/wopi/word/' . $page . 'wopisrc=x&access_token=tok123');

		$this->assertInstanceOf(TemplateResponse::class, $this->controller->openShare('shareTok'));
	}

	public function testTellsTheSharedPageAGuestIsNotLoggedIn(): void {
		$this->tokenIssuer->method('forShareLink')->willReturn($this->wopi());
		$this->editorUrlResolves();

		$this->assertInstanceOf(TemplateResponse::class, $this->controller->openShare('shareTok'));

		$this->assertFalse($this->initialState['editor']['loggedIn']);
		$this->assertTrue($this->initialState['editor']['autoLogout']);
	}

	public function testTellsTheSharedPageALoggedInVisitorThroughTheLinkIsLoggedIn(): void {
		$this->loggedInAs('Bob');
		$this->withoutOwnAccess();
		$this->tokenIssuer->method('forShareLink')->willReturn($this->wopi());
		$this->editorUrlResolves();

		$this->assertInstanceOf(TemplateResponse::class, $this->controller->openShare('shareTok'));

		$this->assertTrue($this->initialState['editor']['loggedIn']);
	}

	public function testTellsTheSharedPageAutoLogoutIsOffWhenItIsUnset(): void {
		$this->autoLogout = null;
		$this->tokenIssuer->method('forShareLink')->willReturn($this->wopi());
		$this->editorUrlResolves();

		$this->assertInstanceOf(TemplateResponse::class, $this->controller->openShare('shareTok'));

		$this->assertFalse($this->initialState['editor']['autoLogout']);
	}

	public function testLoggedInUserWithOwnAccessGetsTheirOwnToken(): void {
		$this->loggedInAs('Bob');
		$this->ownAccess(true, 'report.docx');
		$this->tokenIssuer->expects($this->once())->method('forUser')->with(82)->willReturn($this->wopi());
		$this->tokenIssuer->expects($this->never())->method('forShareLink');
		$this->editorUrlResolves();

		$this->assertInstanceOf(TemplateResponse::class, $this->controller->openShare('shareTok'));
	}

	public function testLoggedInUserWithoutOwnAccessOpensThroughTheLinkUnderTheirName(): void {
		$this->loggedInAs('Bob');
		$this->withoutOwnAccess();
		$this->tokenIssuer->expects($this->once())->method('forShareLink')
			->with(82, 'alice', 'shareTok', 'bob', 'Bob', false, false)
			->willReturn($this->wopi());
		$this->editorUrlResolves();

		$this->assertInstanceOf(TemplateResponse::class, $this->controller->openShare('shareTok', guestName: 'Someone Else'));
	}

	public function testLoggedInUserWithoutOwnAccessKeepsTheLinksDownloadRestriction(): void {
		$this->loggedInAs('Bob');
		$this->share->method('getHideDownload')->willReturn(true);
		$this->withoutOwnAccess();
		$this->tokenIssuer->expects($this->once())->method('forShareLink')
			->with(82, 'alice', 'shareTok', 'bob', 'Bob', false, true)
			->willReturn($this->wopi());
		$this->editorUrlResolves();

		$this->assertInstanceOf(TemplateResponse::class, $this->controller->openShare('shareTok'));
	}

	public function testLoggedInUserWithoutOwnAccessStillNeedsTheLinkPassword(): void {
		$this->loggedInAs('Bob');
		$this->passwordProtected();
		$this->withoutOwnAccess();
		$this->tokenIssuer->expects($this->never())->method('forShareLink');

		$this->assertInstanceOf(RedirectResponse::class, $this->controller->openShare('shareTok'));
	}

	public function testPendingPasswordHidesWhetherAPathExistsInAFolderShare(): void {
		$this->loggedInAs('Bob');
		$this->passwordProtected();
		$folder = $this->createMock(Folder::class);
		$folder->method('get')->willThrowException(new NotFoundException());
		$this->node = $folder;

		$this->assertInstanceOf(RedirectResponse::class, $this->controller->openShare('shareTok', path: 'secret-plans.docx'));
	}

	public function testPendingPasswordHidesThatTheShareIsUnreadable(): void {
		$this->loggedInAs('Bob');
		$this->passwordProtected();
		$this->permissions = 0;

		$this->assertInstanceOf(RedirectResponse::class, $this->controller->openShare('shareTok'));
	}

	public function testPendingPasswordHidesThatAPathIsNotPermitted(): void {
		$this->loggedInAs('Bob');
		$this->passwordProtected();
		$folder = $this->createMock(Folder::class);
		$folder->method('get')->willThrowException(new NotPermittedException());
		$this->node = $folder;

		$this->assertInstanceOf(RedirectResponse::class, $this->controller->openShare('shareTok', path: 'locked.docx'));
	}

	public function testPendingPasswordHidesTheFileType(): void {
		$this->loggedInAs('Bob');
		$this->passwordProtected();
		$this->withoutOwnAccess();
		$this->urlsrc = null;

		$this->assertInstanceOf(RedirectResponse::class, $this->controller->openShare('shareTok'));
	}

	/** A type the editor has no action for is refused before a session is issued. */
	public function testAFileTypeTheEditorDoesNotOpenIs415(): void {
		$this->urlsrc = null;
		$this->tokenIssuer->expects($this->never())->method('forShareLink');

		$this->assertSame(Http::STATUS_UNSUPPORTED_MEDIA_TYPE, $this->controller->openShare('shareTok')->getStatus());
	}

	public function testUnreachableEditorServerIs503NotUnsupportedType(): void {
		$this->discoveryAvailable = false;

		$this->assertSame(Http::STATUS_SERVICE_UNAVAILABLE, $this->controller->openShare('shareTok')->getStatus());
	}

	public function testPendingPasswordHidesThatTheEditorIsUnreachable(): void {
		$this->loggedInAs('Bob');
		$this->passwordProtected();
		$this->discoveryAvailable = false;

		$this->assertInstanceOf(RedirectResponse::class, $this->controller->openShare('shareTok'));
	}

	public function testMissingPathInAnOpenFolderShareIs404(): void {
		$folder = $this->createMock(Folder::class);
		$folder->method('get')->willThrowException(new NotFoundException());
		$this->node = $folder;

		$this->assertSame(Http::STATUS_NOT_FOUND, $this->controller->openShare('shareTok', path: 'missing.docx')->getStatus());
	}

	public function testLoggedInUserWithOwnAccessSkipsTheLinkPassword(): void {
		$this->loggedInAs('Bob');
		$this->ownAccess(true, 'report.docx');
		$this->passwordProtected();
		$this->tokenIssuer->method('forUser')->willReturn($this->wopi());
		$this->editorUrlResolves();

		$this->assertInstanceOf(TemplateResponse::class, $this->controller->openShare('shareTok'));
	}

	/** @return array<string, array{array<string, string>}> */
	public static function enteredPasswordSessions(): array {
		return [
			'this link only' => [['shareTok' => 'hashed-password']],
			'this link among others' => [['otherTok' => 'other-hash', 'shareTok' => 'hashed-password']],
		];
	}

	/** @param array<string, string> $entered link token => hash of the password the visitor entered for it */
	#[\PHPUnit\Framework\Attributes\DataProvider('enteredPasswordSessions')]
	public function testAnonymousVisitorWhoEnteredTheLinkPasswordGetsIn(array $entered): void {
		$this->userSession->method('isLoggedIn')->willReturn(false);
		$this->share->method('getPassword')->willReturn('hashed-password');
		$this->sessionHolds([PublicShareController::DAV_AUTHENTICATED_FRONTEND => json_encode($entered)]);
		// The session keeps a fingerprint of the password it was opened under, so it ends if that changes.
		$this->tokenIssuer->expects($this->once())->method('forShareLink')
			->with($this->anything(), $this->anything(), $this->anything(), $this->anything(), $this->anything(), $this->anything(), $this->anything(), 'hashed-password')
			->willReturn($this->wopi());
		$this->editorUrlResolves();

		$this->assertInstanceOf(TemplateResponse::class, $this->controller->openShare('shareTok'));
	}

	/**
	 * Core records the entered password under the token as the visitor's URL spelt it at /s/{token}, and the
	 * password page sends them on to the same spelling here.
	 */
	public function testTheEnteredPasswordIsFoundUnderTheTokenTheVisitorUsed(): void {
		$this->userSession->method('isLoggedIn')->willReturn(false);
		$this->share->method('getPassword')->willReturn('hashed-password');
		$this->sessionHolds([PublicShareController::DAV_AUTHENTICATED_FRONTEND => json_encode(['SHARETOK' => 'hashed-password'])]);
		$this->tokenIssuer->method('forShareLink')->willReturn($this->wopi());
		$this->editorUrlResolves();

		$this->assertInstanceOf(TemplateResponse::class, $this->controller->openShare('SHARETOK'));
	}

	/** @return array<string, array{array<string, mixed>}> */
	public static function sessionsWithoutTheCurrentPassword(): array {
		return [
			'a password the link had before' => [[PublicShareController::DAV_AUTHENTICATED_FRONTEND => json_encode(['shareTok' => 'old-hash'])]],
			'another link\'s password' => [[PublicShareController::DAV_AUTHENTICATED_FRONTEND => json_encode(['otherTok' => 'hashed-password'])]],
			'only the share ID, which outlives a password change' => [['public_link_authenticated' => ['7']]],
			'unreadable' => [[PublicShareController::DAV_AUTHENTICATED_FRONTEND => '{']],
		];
	}

	/**
	 * A visitor who entered the link's password before it was changed can't open a new session with the old one.
	 *
	 * @param array<string, mixed> $session
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider('sessionsWithoutTheCurrentPassword')]
	public function testAnonymousVisitorWithoutTheCurrentPasswordIsAskedForIt(array $session): void {
		$this->userSession->method('isLoggedIn')->willReturn(false);
		$this->share->method('getPassword')->willReturn('hashed-password');
		$this->sessionHolds($session);
		$this->tokenIssuer->expects($this->never())->method('forShareLink');

		$this->assertInstanceOf(RedirectResponse::class, $this->controller->openShare('shareTok'));
	}

	public function testAnonymousVisitorNeedsTheLinkPassword(): void {
		$this->userSession->method('isLoggedIn')->willReturn(false);
		$this->passwordProtected();
		$this->tokenIssuer->expects($this->never())->method('forShareLink');

		$this->assertInstanceOf(RedirectResponse::class, $this->controller->openShare('shareTok'));
	}

	public function testUnknownShareTokenCountsAsAGuess(): void {
		$response = $this->controller->openShare('guessed');

		$this->assertSame(Http::STATUS_NOT_FOUND, $response->getStatus());
		$this->assertTrue($response->isThrottled());
		$this->assertSame(['action' => 'officeOpenShare'], $response->getThrottleMetadata());
	}

	public function testOpenShareIsRateLimitedAndBruteForceProtected(): void {
		$method = new \ReflectionMethod(ShareController::class, 'openShare');

		$rateLimit = $method->getAttributes(\OCP\AppFramework\Http\Attribute\AnonRateLimit::class)[0]->newInstance();
		$this->assertSame(30, $rateLimit->getLimit());
		$this->assertSame(60, $rateLimit->getPeriod());

		$bruteForce = $method->getAttributes(\OCP\AppFramework\Http\Attribute\BruteForceProtection::class)[0]->newInstance();
		$this->assertSame('officeOpenShare', $bruteForce->getAction());
	}

	public function testWhileEditingIsOffTheVisitorIsSentToTheSharePageBeforeTheShareIsLookedUp(): void {
		$this->editing->enabledApps = ['officeonline'];
		$this->shareManager->expects($this->never())->method('getShareByToken');
		$this->tokenIssuer->expects($this->never())->method('forShareLink');
		$this->tokenIssuer->expects($this->never())->method('forUser');

		$response = $this->controller->openShare('shareTok');

		$this->assertInstanceOf(RedirectResponse::class, $response);
		$this->assertSame('/index.php/s/shareTok', $response->getRedirectURL());
	}
}
