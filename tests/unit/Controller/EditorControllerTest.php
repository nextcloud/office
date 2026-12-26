<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Tests\Unit\Controller;

use OCA\Office\Controller\EditorController;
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
use OCP\AppFramework\Http\RedirectResponse;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\AppFramework\Services\IInitialState;
use OCP\Config\IUserConfig;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\IConfig;
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\IUserSession;
use OCP\L10N\IFactory;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

final class EditorControllerTest extends TestCase {
	use WopiAddresses;

	/** @var array<string, mixed> What the controller provided as initial state, by key. */
	private array $initialState = [];
	private DiscoveryService&MockObject $discoveryService;
	private bool $discoveryAvailable = true;
	private string $fileName = 'report.docx';
	private bool $updateable = true;
	/** The path the session would be issued through, where it isn't the first one. */
	private ?File $sessionFile = null;
	private int $lookups = 0;
	/** @var ?array<mixed> the paths the session was issued from */
	private ?array $issuedFrom = null;
	/** @var list<array{int, bool}> The sessions issued: file and whether read-only was asked for. */
	private array $issued = [];
	private bool $phone = false;
	/** auto_logout as stored, or null for unset. */
	private mixed $autoLogout = null;
	/** @var array<string, string> */
	private array $urlsrcs = [
		'edit' => 'http://eo-internal/hosting/wopi/word/edit?<rs=DC_LLCC&>',
		'view' => 'http://eo-internal/hosting/wopi/word/view?<rs=DC_LLCC&>',
		'mobileEdit' => 'http://eo-internal/hosting/wopi/word/edit?mobile=1&<rs=DC_LLCC&>',
		'mobileView' => 'http://eo-internal/hosting/wopi/word/view?mobile=1&<rs=DC_LLCC&>',
	];
	private EditorController $controller;
	/** @var ?array{string, array<string, mixed>} The route the WOPI address was built from. */
	private ?array $addressed = null;
	private Wopi $session;
	private EditingState $editing;
	private WopiTokenIssuer&MockObject $tokenIssuer;

	protected function setUp(): void {
		$file = $this->createMock(File::class);
		$file->method('getName')->willReturnCallback(fn (): string => $this->fileName);
		$file->method('isReadable')->willReturn(true);
		$file->method('isUpdateable')->willReturnCallback(fn (): bool => $this->updateable);

		$userFolder = $this->createMock(Folder::class);
		$userFolder->method('getFirstNodeById')->with(82)->willReturn($file);

		$rootFolder = $this->createMock(IRootFolder::class);
		$rootFolder->method('getUserFolder')->with('alice')->willReturn($userFolder);

		$wopi = new Wopi();
		$wopi->setServerHost('http://nc.local/');
		$wopi->setExpiry(1700036000);
		$this->session = $wopi;

		$this->tokenIssuer = $tokenIssuer = $this->createMock(WopiTokenIssuer::class);
		$this->editing = EditingState::on();
		$tokenIssuer->method('nodesForUser')->with(82)->willReturnCallback(function () use ($file): array {
			$this->lookups++;
			return [$this->sessionFile ?? $file];
		});
		$tokenIssuer->method('forUser')->willReturnCallback(function (int $fileId, bool $readOnly = false, ?array $nodes = null) use ($wopi): IssuedToken {
			$this->issued[] = [$fileId, $readOnly];
			$this->issuedFrom = $nodes;
			return new IssuedToken($wopi, 'tok123');
		});

		$urlGenerator = $this->createMock(IURLGenerator::class);
		$urlGenerator->method('linkToRouteAbsolute')->willReturnCallback(function (string $route, array $params): string {
			$this->addressed = [$route, $params];
			return 'http://nc.local/index.php/apps/office/wopi/files/82_ocinst';
		});

		$this->discoveryService = $this->createMock(DiscoveryService::class);
		$this->discoveryService->method('ensureAvailable')->willReturnCallback(fn (): bool => $this->discoveryAvailable);
		// One discovery read per open serves the support check and the choice of action.
		$this->discoveryService->expects($this->atMost(1))->method('getUrlSrcs')->willReturnCallback(fn (): array => $this->urlsrcs);

		$this->controller = new EditorController(
			'office',
			$this->createMock(IRequest::class),
			$rootFolder,
			$tokenIssuer,
			$this->discoveryService,
			new EditorLaunchSettingsResolver($this->createMock(IFactory::class), $this->createMock(IUserSession::class), $this->createMock(IUserConfig::class), $this->createMock(IConfig::class), $this->createMock(IAppManager::class)),
			$this->wopiAddress($urlGenerator),
			$this->createMock(LoggerInterface::class),
			$this->initialStateRecorder(),
			$this->editing->availability(),
			$this->editing->responder(),
			'alice',
			new EditorActionChooser($this->request()),
			$this->systemConfig(),
			new EditWarningResponder($this->initialStateRecorder()),
		);
	}

	/** System config whose auto_logout is $this->autoLogout as stored, or the caller's default when unset. */
	private function systemConfig(): IConfig {
		$config = $this->createMock(IConfig::class);
		$config->method('getSystemValue')->willReturnCallback(
			fn (string $key, mixed $default = ''): mixed => $key === 'auto_logout' ? ($this->autoLogout ?? $default) : $default,
		);
		return $config;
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

	/** @return array<string, array{bool, bool, string}> */
	public static function sessionRights(): array {
		return [
			'read only' => [false, false, 'view?'],
			'can write' => [true, false, 'edit?'],
			'read only, phone' => [false, true, 'view?mobile=1&'],
			'can write, phone' => [true, true, 'edit?mobile=1&'],
		];
	}

	public function testTheSessionIsIssuedFromTheOneLookupTheWarningWasDecidedOn(): void {
		$this->sessionFile = $this->createMock(File::class);
		$this->sessionFile->method('getName')->willReturn('letter.docx');
		$this->sessionFile->method('isReadable')->willReturn(true);
		$this->sessionFile->method('isUpdateable')->willReturn(true);

		$this->controller->open(82);

		$this->assertSame(1, $this->lookups);
		$this->assertSame([$this->sessionFile], $this->issuedFrom);
	}

	/** A session that can't write opens the editor's view action, and a phone its mobile editor. */
	#[\PHPUnit\Framework\Attributes\DataProvider('sessionRights')]
	public function testOpensTheEditorsActionForWhatTheSessionWasIssuedWith(bool $canWrite, bool $phone, string $page): void {
		$this->phone = $phone;
		$this->session->setRightsCeiling(WopiTokenIssuer::ceiling($canWrite, false, throughLink: false)->names());
		$this->discoveryService->expects($this->once())->method('buildEditorUrl')
			->with('http://eo-internal/hosting/wopi/word/' . $page . '<rs=DC_LLCC&>', $this->anything(), 'tok123', $this->anything())
			->willReturn('https://office.example.com:8443/hosting/wopi/word/' . $page . 'wopisrc=x&access_token=tok123');

		$this->assertInstanceOf(TemplateResponse::class, $this->controller->open(82));
	}

	/**
	 * The page renders without core's user layout, so it can't read the user or core's config
	 * itself. auto_logout goes as stored, for the page to read the way core does.
	 */
	public function testTellsThePageTheUserIsLoggedInAndAutoLogoutAsStored(): void {
		// occ config:system:set without --type stores a string
		$this->autoLogout = 'true';
		$this->discoveryService->method('buildEditorUrl')
			->willReturn('https://office.example.com:8443/hosting/wopi/word/edit?wopisrc=x&access_token=tok123');

		$this->assertInstanceOf(TemplateResponse::class, $this->controller->open(82));

		$this->assertTrue($this->initialState['editor']['loggedIn']);
		$this->assertSame('true', $this->initialState['editor']['autoLogout']);
	}

	/** Nothing is opened before the answer: no session, so no token and no editor address. */
	public function testAsksBeforeEditingATypeSavingCanDamageAndIssuesNothing(): void {
		$this->fileName = 'letter.DOTM';
		$this->discoveryService->expects($this->never())->method('buildEditorUrl');

		$response = $this->controller->open(82);

		$this->assertInstanceOf(TemplateResponse::class, $response);
		$this->assertSame('edit-warning', $response->getTemplateName());
		$this->assertSame(TemplateResponse::RENDER_AS_GUEST, $response->getRenderAs());
		$this->assertSame([], $response->getParams());
		$this->assertSame(['edit-warning' => ['fileName' => 'letter.DOTM']], $this->initialState);
		$this->assertSame([], $this->issued);
	}

	/** @return array<string, array{string, ?string, bool}> */
	public static function answeredOrNeverAsked(): array {
		return [
			'read-only chosen' => ['letter.dotm', 'view', true],
			'edit chosen' => ['letter.dotm', 'edit', false],
			'read-only asked for any type' => ['report.docx', 'view', true],
			'another type' => ['report.docx', null, false],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('answeredOrNeverAsked')]
	public function testOpensWithTheAnswerGiven(string $fileName, ?string $mode, bool $readOnly): void {
		$this->fileName = $fileName;
		$this->discoveryService->method('buildEditorUrl')
			->willReturn('https://office.example.com:8443/hosting/wopi/word/edit?wopisrc=x&access_token=tok123');

		$this->assertInstanceOf(TemplateResponse::class, $this->controller->open(82, $mode));

		$this->assertSame([[82, $readOnly]], $this->issued);
		$this->assertArrayHasKey('editor', $this->initialState);
	}

	public function testDoesNotAskSomeoneWhoCannotWrite(): void {
		$this->fileName = 'letter.dotm';
		$this->updateable = false;
		$this->discoveryService->method('buildEditorUrl')
			->willReturn('https://office.example.com:8443/hosting/wopi/word/view?wopisrc=x&access_token=tok123');

		$this->controller->open(82);

		$this->assertSame([[82, false]], $this->issued);
		$this->assertArrayHasKey('editor', $this->initialState);
	}

	/** The same file can reach a user along several paths, under different names. */
	public function testNamesTheFileAsThePathTheSessionIsIssuedThroughDoes(): void {
		$this->sessionFile = $this->createMock(File::class);
		$this->sessionFile->method('getName')->willReturn('renamed by the recipient.docx');
		$this->sessionFile->method('isReadable')->willReturn(true);
		$this->sessionFile->method('isUpdateable')->willReturn(true);
		$this->discoveryService->method('buildEditorUrl')
			->willReturn('https://office.example.com:8443/hosting/wopi/word/edit?wopisrc=x&access_token=tok123');

		$this->controller->open(82);

		$this->assertSame('renamed by the recipient.docx', $this->initialState['editor']['fileName']);
	}

	public function testTheEditorIsGivenTheFilesAddressOnThisServer(): void {
		$this->discoveryService->expects($this->once())->method('buildEditorUrl')
			->with($this->anything(), 'http://nc.local/index.php/apps/office/wopi/files/82_ocinst', 'tok123', $this->anything())
			->willReturn('https://office.example.com:8443/hosting/wopi/word/edit?wopisrc=x&access_token=tok123');

		$this->controller->open(82);

		$this->assertSame(['office.wopi.checkFileInfo', ['fileId' => '82_ocinst']], $this->addressed);
	}

	public function testTellsThePageAutoLogoutIsOffWhenItIsUnset(): void {
		$this->discoveryService->method('buildEditorUrl')
			->willReturn('https://office.example.com:8443/hosting/wopi/word/edit?wopisrc=x&access_token=tok123');

		$this->assertInstanceOf(TemplateResponse::class, $this->controller->open(82));

		$this->assertFalse($this->initialState['editor']['autoLogout']);
	}

	public function testEditorPageAllowsTheEditorUrlOrigin(): void {
		// Deliberately not the urlsrc host: the browser is sent to the rewritten public URL.
		$this->discoveryService->method('buildEditorUrl')
			->willReturn('https://office.example.com:8443/hosting/wopi/word/edit?wopisrc=x&access_token=tok123');

		$this->discoveryService->method('supportsAccessHeader')->willReturn(true);

		$response = $this->controller->open(82);

		$this->assertInstanceOf(TemplateResponse::class, $response);
		$policy = $response->getContentSecurityPolicy()->buildPolicy();
		$this->assertMatchesRegularExpression('#frame-src [^;]*https://office\.example\.com:8443(;| |$)#', $policy);
		$this->assertMatchesRegularExpression('#form-action [^;]*https://office\.example\.com:8443(;| |$)#', $policy);
		$this->assertSame(1700036000000, $this->initialState['editor']['accessTokenTtl']);
		$this->assertSame('https://office.example.com:8443/hosting/wopi/word/edit?wopisrc=x&access_token=tok123', $this->initialState['editor']['editorUrl']);
		$this->assertSame([], $response->getParams(), 'the page data comes from the initial state');
		$this->assertSame(AccessTokenReader::HEADER, $this->initialState['editor']['accessTokenHeader']);
		$this->assertStringNotContainsString('eo-internal', $policy);
	}

	public function testEditorPageNamesNoTokenHeaderWhenTheEditorDoesNotAnnounceIt(): void {
		$this->discoveryService->method('buildEditorUrl')
			->willReturn('https://office.example.com:8443/hosting/wopi/word/edit?wopisrc=x&access_token=tok123');
		$this->discoveryService->method('supportsAccessHeader')->willReturn(false);

		$response = $this->controller->open(82);

		$this->assertInstanceOf(TemplateResponse::class, $response);
		$this->assertNull($this->initialState['editor']['accessTokenHeader']);
	}

	public function testUnusableEditorUrlFailsInsteadOfRenderingABlockedPage(): void {
		$this->discoveryService->method('buildEditorUrl')->willReturn('/hosting/wopi/word/edit?access_token=tok123');

		$response = $this->controller->open(82);

		$this->assertSame(Http::STATUS_INTERNAL_SERVER_ERROR, $response->getStatus());
	}

	public function testUnreachableEditorServerIs503NotUnsupportedType(): void {
		$this->discoveryAvailable = false;

		$response = $this->controller->open(82);

		$this->assertSame(Http::STATUS_SERVICE_UNAVAILABLE, $response->getStatus());
	}

	/** @return array<string, array{array<string, string>}> */
	public static function actionsTheEditorDoesNotOpenAFileWith(): array {
		return [
			'none' => [[]],
			'mobile only' => [['mobileEdit' => 'http://eo-internal/hosting/wopi/word/edit?mobile=1&', 'mobileView' => 'http://eo-internal/hosting/wopi/word/view?mobile=1&']],
		];
	}

	/**
	 * A type the editor has no edit or view action for is refused before a session is issued.
	 *
	 * @param array<string, string> $urlsrcs
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider('actionsTheEditorDoesNotOpenAFileWith')]
	public function testAFileTypeTheEditorDoesNotOpenIs415(array $urlsrcs): void {
		$this->urlsrcs = $urlsrcs;

		$this->assertSame(Http::STATUS_UNSUPPORTED_MEDIA_TYPE, $this->controller->open(82)->getStatus());
	}

	public function testWhileEditingIsOffAUserIsSentToCoreWithoutAToken(): void {
		$this->editing->enabledApps = ['richdocuments'];
		$this->tokenIssuer->expects($this->never())->method('forUser');

		$response = $this->controller->open(82);

		$this->assertInstanceOf(RedirectResponse::class, $response);
		$this->assertSame('/index.php/f/82', $response->getRedirectURL());
	}

	public function testBeforeTheSwitchAUserIsSentToCoreWithoutAToken(): void {
		$this->editing->officeConfig = ['wopi_url' => 'https://editor.example'];
		$this->tokenIssuer->expects($this->never())->method('forUser');

		$response = $this->controller->open(82);

		$this->assertInstanceOf(RedirectResponse::class, $response);
		$this->assertSame('/index.php/f/82', $response->getRedirectURL());
	}

	public function testWhileEditingIsOffAnAdminGetsCoresForbiddenPageWithTheReason(): void {
		$this->editing->enabledApps = ['eurooffice'];
		$this->editing->isAdmin = true;
		$this->tokenIssuer->expects($this->never())->method('forUser');

		$response = $this->controller->open(82);

		$this->assertInstanceOf(TemplateResponse::class, $response);
		$this->assertSame(['core', '403', TemplateResponse::RENDER_AS_GUEST], [$response->getApp(), $response->getTemplateName(), $response->getRenderAs()]);
		$this->assertSame(Http::STATUS_FORBIDDEN, $response->getStatus());
		$this->assertSame(
			'Editing in Nextcloud Office is off while the app eurooffice (Euro-Office connector) is enabled. Disable it to use Nextcloud Office again. The file in Files: https://cloud.example/index.php/f/82',
			$response->getParams()['message'],
		);
	}

	public function testTheDevSettingKeepsEditingOnAlongsideALegacyApp(): void {
		$this->editing->enabledApps = ['richdocuments'];
		$this->editing->devAlongside = true;
		$this->discoveryService->method('buildEditorUrl')->willReturn('https://office.example.com/hosting/wopi/word/edit?access_token=tok123');

		$response = $this->controller->open(82);

		$this->assertInstanceOf(TemplateResponse::class, $response);
		$this->assertSame(['office', 'editor'], [$response->getApp(), $response->getTemplateName()]);
	}
}
