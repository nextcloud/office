<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Tests\Unit;

use OCA\Office\Capabilities;
use OCA\Office\Service\DiscoveryService;
use OCA\Office\Service\NewDocumentTypes;
use OCA\Office\Tests\Unit\Support\EditingState;
use OCP\App\IAppManager;
use OCP\Capabilities\IInitialStateExcludedCapability;
use OCP\IL10N;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\TestCase;

final class CapabilitiesTest extends TestCase {
	private bool $loggedIn = true;
	private bool $appEnabled = true;
	private EditingState $editing;
	/** @var list<string> */
	private array $editable = ['docx', 'xlsx', 'pptx'];
	private const array MIMES = [
		'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
		'application/vnd.oasis.opendocument.text',
	];

	protected function setUp(): void {
		$this->editing = EditingState::on();
	}

	/** @return array<string, mixed> */
	private function capabilities(): array {
		$appManager = $this->createMock(IAppManager::class);
		$appManager->method('isEnabledForUser')->willReturnCallback(fn (string $app): bool => $app === 'office' && $this->appEnabled);
		$appManager->method('getAppVersion')->willReturnCallback(static fn (string $app): string => $app === 'office' ? '2.0.0-dev.6' : '');
		$userSession = $this->createMock(IUserSession::class);
		$userSession->method('getUser')->willReturn($this->loggedIn ? $this->createMock(IUser::class) : null);
		$discovery = $this->createMock(DiscoveryService::class);
		$discovery->method('getOpenableMimeTypes')->willReturn(self::MIMES);
		$discovery->method('getEditableExtensions')->willReturnCallback(fn (): array => $this->editable);
		// The capability is built into every page load: it never asks the editor.
		$discovery->expects($this->never())->method('refresh');
		$discovery->expects($this->never())->method('ensureAvailable');
		$discovery->expects($this->never())->method('refreshKnownEditor');

		return $this->capabilityObject($appManager, $userSession, $discovery)->getCapabilities();
	}

	private function capabilityObject(?IAppManager $appManager = null, ?IUserSession $userSession = null, ?DiscoveryService $discovery = null): Capabilities {
		$discovery ??= $this->createMock(DiscoveryService::class);
		return new Capabilities(
			$appManager ?? $this->createMock(IAppManager::class),
			$userSession ?? $this->createMock(IUserSession::class),
			$this->editing->availability(),
			$discovery,
			new NewDocumentTypes($discovery, $this->createMock(IL10N::class)),
		);
	}

	public function testPublishesExactlyTheMinimalFields(): void {
		$this->assertSame([
			'office' => [
				'version' => '2.0.0-dev.6',
				'mimetypes' => self::MIMES,
				'mimetypesNoDefaultOpen' => [],
				'direct_editing' => false,
				'templates' => true,
			],
		], $this->capabilities());
	}

	public function testNoTemplatesWhenTheEditorEditsNoKindItCreates(): void {
		$this->editable = ['doc'];
		$this->assertFalse($this->capabilities()['office']['templates']);
	}

	public function testNothingForAUserOutsideTheAppsGroups(): void {
		$this->appEnabled = false;
		$this->assertSame([], $this->capabilities());
	}

	/** Clients may take the block's presence to mean office can open files. */
	public function testNothingWithoutAnEditorServer(): void {
		$this->editing->officeConfig['wopi_url'] = '';
		$this->assertSame([], $this->capabilities());
	}

	public function testNothingBeforeTheSwitchToOfficeIsMade(): void {
		unset($this->editing->officeConfig['editing_activated']);
		$this->assertSame([], $this->capabilities());
	}

	public function testNothingWhileALegacyAppIsEnabled(): void {
		$this->editing->enabledApps = ['richdocuments'];
		$this->assertSame([], $this->capabilities());
	}

	/** Every page's initial state would carry it, and no page reads it there: clients ask OCS. */
	public function testIsLeftOutOfEveryPagesInitialState(): void {
		$this->assertInstanceOf(IInitialStateExcludedCapability::class, $this->capabilityObject());
	}

	public function testNothingWithoutAUser(): void {
		$this->loggedIn = false;
		$this->assertSame([], $this->capabilities());
	}
}
