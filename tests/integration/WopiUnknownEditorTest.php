<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Tests\Integration;

use GuzzleHttp\Client;
use OCA\Office\AppInfo\Application;
use OCA\Office\Db\WindowClaims;
use OCA\Office\Service\DiscoveryFetchLog;
use OCA\Office\Service\DiscoveryService;
use OCA\Office\Service\EditorServerClient;
use OCA\Office\Service\EditorSettingsWriter;
use OCP\Files\IMimeTypeDetector;
use OCP\Http\Client\IClient;
use OCP\Http\Client\IClientService;
use OCP\Http\Client\IResponse;
use OCP\IAppConfig;
use OCP\ICacheFactory;
use OCP\IDBConnection;
use OCP\Server;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\LoggerInterface;

/**
 * WOPI requests are answered only while discovery is stored for the configured editor server:
 * without it, it isn't known whose requests they are or whether that editor signs them.
 */
class WopiUnknownEditorTest extends IntegrationTestCase {
	// Nothing listens on the discard port.
	private const string NOT_ANSWERING = 'http://127.0.0.1:9';

	private Client $unsigned;
	private ?StubEditor $other = null;
	private int $fileId;
	private string $token;
	private string $path;

	protected function setUp(): void {
		$this->unsigned = new Client(['base_uri' => self::baseUrl(), 'http_errors' => false]);
		// Empty, so an editor may save it without a lock.
		$file = $this->createTestFile('unknown-editor.docx', '');
		$this->fileId = $file->getId();
		$this->token = $this->generateToken($file)->token();
		$this->path = $this->wopiFilesUrl($this->fileId, $this->token);
	}

	protected function tearDown(): void {
		static::$editor->serveDiscovery(true);
		static::$editor->signDiscovery(true);
		$appConfig = Server::get(IAppConfig::class);
		$appConfig->setValueString(Application::APP_ID, 'wopi_url', static::$editor->url);
		$discovery = Server::get(DiscoveryService::class);
		$discovery->resetCache();
		self::assertTrue($discovery->refresh(force: true), 'back to the stub editor');
		$this->other?->stop();
		$this->other = null;
		self::waitForWebServerConfig();
	}

	/** What the admin settings and occ office:setup do. */
	private function saveEditorUrl(string $url): void {
		Server::get(EditorSettingsWriter::class)->save($url, '', '', false);
		self::waitForWebServerConfig();
	}

	private function checkFileInfo(?StubEditor $signer): ResponseInterface {
		return $this->unsigned->get($this->path, [
			'headers' => $signer?->proofHeaders($this->token, self::baseUrl() . $this->path) ?? [],
		]);
	}

	private function putFile(?StubEditor $signer): ResponseInterface {
		$path = $this->wopiContentsUrl($this->fileId, $this->token);

		return $this->unsigned->post($path, [
			'headers' => ($signer?->proofHeaders($this->token, self::baseUrl() . $path) ?? []) + ['X-WOPI-Override' => 'PUT'],
			'body' => 'replaced',
		]);
	}

	private function assertRefused(ResponseInterface $response): void {
		$this->assertSame(503, $response->getStatusCode());
		// Office's refusal answers with an empty list; another 503 doesn't.
		$this->assertSame('[]', (string)$response->getBody());
	}

	private function assertEveryRequestRefused(): void {
		$this->assertRefused($this->checkFileInfo(static::$editor));
		$this->assertRefused($this->checkFileInfo(null));
		$this->assertRefused($this->putFile(static::$editor));
		$this->assertRefused($this->putFile(null));
		$this->assertSame('', static::$userFolder->get('unknown-editor.docx')->getContent(), 'nothing was saved');
	}

	public function testRefusesEveryRequestAfterTheAddressChangedToOneThatDoesNotAnswer(): void {
		$this->saveEditorUrl(self::NOT_ANSWERING);

		$this->assertEveryRequestRefused();
	}

	public function testRefusesEveryRequestWithNoAddress(): void {
		$this->saveEditorUrl('');

		$this->assertEveryRequestRefused();
	}

	public function testRefusesThePreviousEditorWhenOnlyTheAddressValueChanged(): void {
		Server::get(IAppConfig::class)->setValueString(Application::APP_ID, 'wopi_url', self::NOT_ANSWERING);
		self::waitForWebServerConfig();

		$this->assertRefused($this->checkFileInfo(static::$editor));
		$this->assertRefused($this->putFile(static::$editor));
	}

	public function testAnswersTheNewEditorOnceItsDiscoveryIsRead(): void {
		$this->other = StubEditor::start();
		$this->saveEditorUrl($this->other->url);

		$this->assertSame(200, $this->checkFileInfo($this->other)->getStatusCode());
		$this->assertSame(500, $this->checkFileInfo(static::$editor)->getStatusCode());
	}

	public function testAnswersAnEditorWithoutProofKeys(): void {
		static::$editor->signDiscovery(false);
		$discovery = Server::get(DiscoveryService::class);
		$discovery->resetCache();
		$this->assertTrue($discovery->refresh(force: true));
		self::waitForWebServerConfig();

		$this->assertSame(200, $this->checkFileInfo(null)->getStatusCode());
	}

	public function testAnswersAnUnsignedEditorSetOnlyByItsAddressValue(): void {
		$this->other = StubEditor::start();
		$this->other->signDiscovery(false);
		Server::get(IAppConfig::class)->setValueString(Application::APP_ID, 'wopi_url', $this->other->url);

		$this->assertTrue(Server::get(DiscoveryService::class)->refresh(force: true));
		self::waitForWebServerConfig();

		$this->assertSame(200, $this->checkFileInfo(null)->getStatusCode());
	}

	public function testKeepsAnsweringAKnownEditorWhenReadingItsDiscoveryFails(): void {
		static::$editor->serveDiscovery(false);
		$this->assertFalse(Server::get(DiscoveryService::class)->refresh(force: true));
		self::waitForWebServerConfig();

		$this->assertSame(200, $this->checkFileInfo(static::$editor)->getStatusCode());
		$this->assertSame(200, $this->putFile(static::$editor)->getStatusCode());
	}

	/** The save is another process's: it goes past this one's config cache, straight to the database. */
	public function testDiscardsDiscoveryFromAnAddressSavedOverWhileItWasRead(): void {
		$appConfig = Server::get(IAppConfig::class);
		$before = $appConfig->getValueString(Application::APP_ID, 'proof_keys');

		$client = $this->createMock(IClient::class);
		$client->method('get')->willReturnCallback(function (): IResponse {
			$query = Server::get(IDBConnection::class)->getQueryBuilder();
			$query->update('appconfig')
				->set('configvalue', $query->createNamedParameter(self::NOT_ANSWERING))
				->where($query->expr()->eq('appid', $query->createNamedParameter(Application::APP_ID)))
				->andWhere($query->expr()->eq('configkey', $query->createNamedParameter('wopi_url')))
				->executeStatement();

			$body = fopen('php://memory', 'r+');
			fwrite($body, '<wopi-discovery><net-zone/><proof-key modulus="Q3Vy" exponent="AQAB"/></wopi-discovery>');
			rewind($body);
			$response = $this->createMock(IResponse::class);
			$response->method('getBody')->willReturn($body);
			return $response;
		});
		$clients = $this->createMock(IClientService::class);
		$clients->method('newClient')->willReturn($client);
		$discovery = new DiscoveryService(
			new EditorServerClient($clients, $appConfig, Server::get(LoggerInterface::class)),
			Server::get(ICacheFactory::class),
			$appConfig,
			Server::get(LoggerInterface::class),
			Server::get(WindowClaims::class),
			Server::get(DiscoveryFetchLog::class),
			Server::get(IMimeTypeDetector::class),
		);

		$this->assertFalse($discovery->refresh(force: true));

		$this->assertSame($before, $appConfig->getValueString(Application::APP_ID, 'proof_keys'));
		$this->assertFalse($discovery->isAvailable());
	}

	/** @return array<string, array{bool}> */
	public static function previousEditors(): array {
		return ['one that signs' => [true], 'one that does not sign' => [false]];
	}

	/**
	 * A web server can hold the config it loaded for a few seconds: here the request has read the
	 * new address before the new editor's discovery is stored, and reads the rest after.
	 */
	#[DataProvider('previousEditors')]
	public function testARequestHoldingOlderConfigUsesTheNewEditorsKeys(bool $previousSigns): void {
		$discovery = Server::get(DiscoveryService::class);
		$appConfig = Server::get(IAppConfig::class);
		if (!$previousSigns) {
			static::$editor->signDiscovery(false);
			$discovery->resetCache();
			$this->assertTrue($discovery->refresh(force: true));
		}
		$this->other = StubEditor::start();
		$appConfig->setValueString(Application::APP_ID, 'wopi_url', $this->other->url);
		$requestConfig = self::anotherProcessesConfig();
		$requestConfig->getValueString(Application::APP_ID, 'wopi_url');

		$this->assertTrue($discovery->refresh(force: true, acceptUnsigned: true));

		$request = new DiscoveryService(
			Server::get(EditorServerClient::class),
			Server::get(ICacheFactory::class),
			$requestConfig,
			Server::get(LoggerInterface::class),
			Server::get(WindowClaims::class),
			Server::get(DiscoveryFetchLog::class),
			Server::get(IMimeTypeDetector::class),
		);
		$this->assertTrue($request->isAvailable());
		$keys = $request->getProofKeys();
		$this->assertNotNull($keys);
		$this->assertEquals($discovery->getProofKeys(), $keys);
	}

	/** App config loses an update of a row that another process has deleted meanwhile. */
	public function testAChangeOfEditorKeepsWhatAnotherProcessWritesNext(): void {
		$other = self::anotherProcessesConfig();
		$other->getValueString(Application::APP_ID, 'proof_keys');

		Server::get(DiscoveryService::class)->resetCache();
		$other->setValueString(Application::APP_ID, 'proof_keys', "http://editor\nnone");

		$other->clearCache();
		$this->assertSame("http://editor\nnone", $other->getValueString(Application::APP_ID, 'proof_keys'));
	}

	/** App config with its own cache, as another PHP process has. */
	private static function anotherProcessesConfig(): IAppConfig {
		$config = clone Server::get(IAppConfig::class);
		$config->clearCache();

		return $config;
	}

	public function testAnUnknownTokenIsStill401(): void {
		$this->saveEditorUrl(self::NOT_ANSWERING);

		$response = $this->unsigned->get($this->wopiFilesUrl($this->fileId, 'not-a-token-this-server-issued'));

		$this->assertSame(401, $response->getStatusCode());
	}
}
