<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Tests\Unit\Listener;

use OCA\Office\Db\WindowClaims;
use OCA\Office\Listener\LoadAdditionalScriptsListener;
use OCA\Office\Service\DiscoveryFetchLog;
use OCA\Office\Service\DiscoveryService;
use OCA\Office\Service\EditorServerClient;
use OCA\Office\Tests\Unit\Support\EditingState;
use OCP\AppFramework\Http\Events\BeforeTemplateRenderedEvent;
use OCP\AppFramework\Http\Template\PublicTemplateResponse;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\AppFramework\Services\IInitialState;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Collaboration\Resources\LoadAdditionalScriptsEvent;
use OCP\EventDispatcher\Event;
use OCP\Http\Client\IClientService;
use OCP\IAppConfig;
use OCP\ICacheFactory;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Whether the listener loads the file action is observed through the initial state it
 * provides first; Util::addInitScript() needs a running server and isn't reached here.
 */
final class LoadAdditionalScriptsListenerTest extends TestCase {
	private function loadsFileAction(Event $event, ?EditingState $editing = null): bool {
		$initialState = $this->createMock(IInitialState::class);
		$loaded = false;
		$initialState->method('provideInitialState')->willReturnCallback(static function () use (&$loaded): void {
			$loaded = true;
		});
		$discovery = $this->createMock(DiscoveryService::class);
		$discovery->method('getOpenableMimeTypes')->willReturn([]);

		try {
			(new LoadAdditionalScriptsListener($discovery, $initialState, ($editing ?? EditingState::on())->availability()))->handle($event);
		} catch (\Error) {
			// Util::addInitScript() without a server: the decision was already made.
		}

		return $loaded;
	}

	// PublicTemplateResponse's constructor needs a running server, so it is mocked.
	private function publicPage(string $app, string $template): BeforeTemplateRenderedEvent {
		$response = $this->createMock(PublicTemplateResponse::class);
		$response->method('getApp')->willReturn($app);
		$response->method('getTemplateName')->willReturn($template);

		return new BeforeTemplateRenderedEvent(false, $response);
	}

	public function testFilesApp(): void {
		$this->assertTrue($this->loadsFileAction(new LoadAdditionalScriptsEvent()));
	}

	public function testPublicSharePage(): void {
		$this->assertTrue($this->loadsFileAction($this->publicPage('files', 'index')));
	}

	public function testNotOnOtherPublicPages(): void {
		$this->assertFalse($this->loadsFileAction($this->publicPage('files_sharing', 'authenticate')));
		$this->assertFalse($this->loadsFileAction($this->publicPage('files', 'other')));
		$this->assertFalse($this->loadsFileAction($this->publicPage('other_app', 'index')));
	}

	public function testNotWhileEditingIsOff(): void {
		$this->assertFalse($this->loadsFileAction(new LoadAdditionalScriptsEvent(), EditingState::off()));
		$this->assertFalse($this->loadsFileAction($this->publicPage('files', 'index'), EditingState::off()));
	}

	public function testNotBeforeTheSwitch(): void {
		$notSwitched = EditingState::on();
		$notSwitched->officeConfig = ['wopi_url' => 'https://editor.example'];

		$this->assertFalse($this->loadsFileAction(new LoadAdditionalScriptsEvent(), $notSwitched));
	}

	public function testNotTwiceOnTheLoggedInFilesPage(): void {
		// The logged-in Files page already gets it through LoadAdditionalScriptsEvent.
		$this->assertFalse($this->loadsFileAction(new BeforeTemplateRenderedEvent(true, new TemplateResponse('files', 'index'))));
	}

	public function testNotOnUnrelatedEvents(): void {
		$this->assertFalse($this->loadsFileAction(new Event()));
	}

	/**
	 * The mimetypes the Files page offers the action for, from a real DiscoveryService over
	 * this app config.
	 *
	 * @param array<string, mixed> $config
	 * @return mixed
	 */
	private function offeredMimes(array $config): mixed {
		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('getValueString')->willReturnCallback(
			static fn (string $app, string $key, string $default = ''): string => is_string($config[$key] ?? null) ? $config[$key] : $default,
		);
		$appConfig->method('getValueArray')->willReturnCallback(
			static fn (string $app, string $key, array $default = []): array => is_array($config[$key] ?? null) ? $config[$key] : $default,
		);
		$clientService = $this->createMock(IClientService::class);
		// Files pages never fetch discovery.
		$clientService->expects($this->never())->method('newClient');
		$discovery = new DiscoveryService(
			new EditorServerClient($clientService, $appConfig, $this->createMock(LoggerInterface::class)),
			$this->createMock(ICacheFactory::class),
			$appConfig,
			$this->createMock(LoggerInterface::class),
			$this->createMock(ITimeFactory::class),
			$this->createMock(WindowClaims::class),
			new DiscoveryFetchLog($appConfig, $this->createMock(ITimeFactory::class), $this->createMock(LoggerInterface::class)),
		);

		$offered = null;
		$initialState = $this->createMock(IInitialState::class);
		$initialState->method('provideInitialState')->willReturnCallback(static function (string $key, mixed $value) use (&$offered): void {
			if ($key === 'supported-mimes') {
				$offered = $value;
			}
		});

		try {
			(new LoadAdditionalScriptsListener($discovery, $initialState, EditingState::on()->availability()))->handle(new LoadAdditionalScriptsEvent());
		} catch (\Error) {
			// Util::addInitScript() without a server, after the initial state.
		}

		return $offered;
	}

	public function testOffersTheDocumentFormatsBeforeDiscoveryIsStored(): void {
		// The editor configured with occ, or the install fetch failed: opening a file fetches.
		$offered = $this->offeredMimes(['wopi_url' => 'http://eo']);

		$this->assertIsArray($offered);
		$this->assertContains('application/vnd.openxmlformats-officedocument.wordprocessingml.document', $offered);
		$this->assertContains('application/vnd.oasis.opendocument.text', $offered);
	}

	public function testOffersTheStoredListOnceDiscoveryIsStored(): void {
		$this->assertSame(['text/plain'], $this->offeredMimes([
			'wopi_url' => 'http://eo',
			'supported_mimes' => ['url' => 'http://eo', 'mimes' => ['text/plain']],
		]));
	}

	public function testOffersNothingWithoutAnEditor(): void {
		$this->assertSame([], $this->offeredMimes([]));
	}
}
