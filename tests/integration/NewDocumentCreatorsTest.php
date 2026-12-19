<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Tests\Integration;

use OC\Files\Template\TemplateManager;
use OCA\Office\AppInfo\Application;
use OCA\Office\Service\DiscoveryService;
use OCP\Files\File;
use OCP\Files\Template\TemplateFileCreator;
use OCP\IAppConfig;
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\Server;

/**
 * "New" in Files, through the server's own template manager: which of this app's creators
 * it lists, and what a document created from one holds. The stub editor's discovery has
 * edit actions for docx, odt and ods only.
 */
final class NewDocumentCreatorsTest extends IntegrationTestCase {
	protected function setUp(): void {
		parent::setUp();
		$user = Server::get(IUserManager::class)->get(static::TEST_USER);
		$this->assertNotNull($user);
		Server::get(IUserSession::class)->setUser($user);
	}

	protected function tearDown(): void {
		Server::get(IUserSession::class)->setUser(null);
		parent::tearDown();
	}

	/**
	 * The shared template manager registers its creators once per process, so each check
	 * gets a new one, built for the user now logged in.
	 */
	private function templateManager(): TemplateManager {
		/** @var TemplateManager */
		return \OC::$server->resolve(TemplateManager::class);
	}

	/** @return list<string> */
	private function officeCreatorExtensions(): array {
		$extensions = [];
		/** @var TemplateFileCreator $creator */
		foreach ($this->templateManager()->listCreators() as $creator) {
			$description = $creator->jsonSerialize();
			if ($description['app'] === Application::APP_ID) {
				$extensions[] = $description['extension'];
			}
		}
		return $extensions;
	}

	public function testListsACreatorOnlyForWhatTheEditorCanEdit(): void {
		$this->assertSame(['.docx'], $this->officeCreatorExtensions());
	}

	public function testListsNoCreatorWithoutAnEditor(): void {
		$appConfig = Server::get(IAppConfig::class);
		$discovery = Server::get(DiscoveryService::class);
		$appConfig->setValueString(Application::APP_ID, 'wopi_url', '');
		$discovery->resetCache();
		try {
			$this->assertSame([], $this->officeCreatorExtensions());
		} finally {
			$appConfig->setValueString(Application::APP_ID, 'wopi_url', static::$editor->url);
			$discovery->resetCache();
			$this->assertTrue($discovery->refresh(force: true), 'discovery from the stub editor');
		}
	}

	/**
	 * Before the background job first stores discovery, the formats an editor is assumed to
	 * edit are offered; opening the new file fetches discovery.
	 */
	public function testListsTheFallbackKindsBeforeDiscoveryIsStored(): void {
		$discovery = Server::get(DiscoveryService::class);
		$discovery->resetCache();
		try {
			$this->assertSame(['.docx', '.xlsx', '.pptx'], $this->officeCreatorExtensions());
		} finally {
			$this->assertTrue($discovery->refresh(force: true), 'discovery from the stub editor');
		}
	}

	public function testANewDocumentStartsFromTheEmptyTemplate(): void {
		if (static::$userFolder->nodeExists('New document.docx')) {
			static::$userFolder->get('New document.docx')->delete();
		}

		$this->templateManager()->createFromTemplate('/New document.docx');

		$created = static::$userFolder->get('New document.docx');
		$this->assertInstanceOf(File::class, $created);
		$this->assertSame(
			file_get_contents(__DIR__ . '/../../emptyTemplates/template.docx'),
			$created->getContent(),
		);
	}
}
