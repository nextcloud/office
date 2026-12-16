<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Tests\Unit\Listener;

use OCA\Office\Listener\RegisterTemplateCreatorListener;
use OCA\Office\Service\DiscoveryService;
use OCA\Office\Service\NewDocumentTypes;
use OCP\App\IAppManager;
use OCP\EventDispatcher\Event;
use OCP\Files\Template\ITemplateManager;
use OCP\Files\Template\RegisterTemplateCreatorEvent;
use OCP\Files\Template\TemplateFileCreator;
use OCP\IL10N;
use PHPUnit\Framework\TestCase;

final class RegisterTemplateCreatorListenerTest extends TestCase {
	private bool $appEnabled = true;
	/** @var list<string> */
	private array $editable = ['docx', 'xlsx', 'pptx'];

	/**
	 * @return list<string> Extensions of the creators the listener registered
	 */
	private function registered(?Event $event = null): array {
		$appManager = $this->createMock(IAppManager::class);
		$appManager->method('isEnabledForUser')->willReturnCallback(fn (string $app): bool => $app === 'office' && $this->appEnabled);
		$discovery = $this->createMock(DiscoveryService::class);
		$discovery->method('getUrlSrc')->willReturnCallback(
			fn (string $extension): ?string => in_array($extension, $this->editable, true) ? 'http://editor.invalid/edit?' : null,
		);
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnArgument(0);

		$callbacks = [];
		$templateManager = $this->createMock(ITemplateManager::class);
		$templateManager->method('registerTemplateFileCreator')->willReturnCallback(static function (callable $callback) use (&$callbacks): void {
			$callbacks[] = $callback;
		});

		(new RegisterTemplateCreatorListener($appManager, new NewDocumentTypes($discovery, $l10n)))
			->handle($event ?? new RegisterTemplateCreatorEvent($templateManager));

		return array_map(static function (callable $callback): string {
			$creator = $callback();
			self::assertInstanceOf(TemplateFileCreator::class, $creator);
			return $creator->jsonSerialize()['extension'];
		}, $callbacks);
	}

	public function testRegistersACreatorForEachKindTheEditorCanEdit(): void {
		$this->assertSame(['.docx', '.xlsx', '.pptx'], $this->registered());
	}

	public function testRegistersADiagramOnlyWhenTheEditorCanEditOne(): void {
		$this->editable = ['docx', 'xlsx', 'pptx', 'odg'];

		$this->assertSame(['.docx', '.xlsx', '.pptx', '.odg'], $this->registered());
	}

	public function testRegistersNothingWithoutAnEditor(): void {
		$this->editable = [];

		$this->assertSame([], $this->registered());
	}

	public function testRegistersNothingForAUserTheAppIsNotEnabledFor(): void {
		$this->appEnabled = false;

		$this->assertSame([], $this->registered());
	}

	public function testIgnoresOtherEvents(): void {
		$this->assertSame([], $this->registered(new Event()));
	}
}
