<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Tests\Unit\Service;

use OCA\Office\Db\WindowClaims;
use OCA\Office\Service\DiscoveryFetchLog;
use OCA\Office\Service\DiscoveryFetchProblem;
use OCA\Office\Service\DiscoveryFetchState;
use OCA\Office\Service\DiscoveryService;
use OCA\Office\Service\EditorActionChooser;
use OCA\Office\Service\EditorLaunchSettings;
use OCA\Office\Service\EditorServerClient;
use OCA\Office\Tests\Unit\Support\MemoryCache;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Files\IMimeTypeDetector;
use OCP\Http\Client\IClient;
use OCP\Http\Client\IClientService;
use OCP\Http\Client\IResponse;
use OCP\IAppConfig;
use OCP\ICacheFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;

final class DiscoveryServiceTest extends TestCase {
	// What Files offers the action for before discovery is stored.
	private const array FALLBACK_MIMES = [
		'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
		'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
		'application/vnd.openxmlformats-officedocument.presentationml.presentation',
		'application/vnd.oasis.opendocument.text',
		'application/vnd.oasis.opendocument.spreadsheet',
		'application/vnd.oasis.opendocument.presentation',
	];

	private const array FALLBACK_EXTENSIONS = ['docx', 'xlsx', 'pptx', 'odt', 'ods', 'odp'];
	// The extensions Euro-Office's discovery opens, and whether office offers them.
	private const string EURO_OFFICE_EXTENSIONS = 'csv djvu doc docm docx docxf dot dotm dotx dps dpt epub et ett fb2 fodp fods fodt '
		. 'gdoc gsheet gslides hml htm html hwp hwpx key md mht mhtml numbers odg odp ods odt oform otp ots ott oxps pages pdf pot '
		. 'potm potx pps ppsm ppsx ppt pptm pptx rtf stw sxc sxi sxw tsv txt vsdm vsdx vssm vssx vstm vstx wps wpt xls xlsb xlsm '
		. 'xlsx xlt xltm xltx xml xps';
	// The extensions Collabora's discovery opens.
	private const string COLLABORA_EXTENSIONS = '123 602 abw bmp cdr cgm csv cwk dbf dif doc docm docx dot dotm dotx dxf emf fb2 fh fodg fodp fods fodt gif '
		. 'gnumeric hwp jpeg jpg key lrf md mw numbers odg odm odp ods odt otg oth otm otp ots ott p65 pages pdb pdf png '
		. 'pot potm potx ppsx ppt pptm pptx pub qpw rtf slk stc std sti stw svg sxc sxd sxg sxi sxw tiff tsv txt vsd vsdx '
		. 'vss wb1 wk1 wks wmf wpd wpg wps wq1 wq2 wri xla xlr xls xlsb xlsm xlsx xltm xltx';
	// Lossy to edit in Euro-Office, which discovery doesn't say: it has an edit action for it.
	private const array NOT_OFFERED = ['fb2'];
	// As in Nextcloud's mimetypemapping.dist.json, for the extensions the tests use.
	private const array NEXTCLOUD_TYPES = [
		'conf' => 'text/plain',
		'docm' => 'application/vnd.ms-word.document.macroEnabled.12',
		'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
		'fb2' => 'application/x-fictionbook+xml',
		'fodt' => 'application/vnd.oasis.opendocument.text-flat-xml',
		'md' => 'text/markdown',
		'pptx' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
		'txt' => 'text/plain',
		'vsdx' => 'application/vnd.ms-visio.drawing',
		'xlsm' => 'application/vnd.ms-excel.sheet.macroEnabled.12',
		'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
	];

	/** @var array<string, string> the server's type by extension */
	private array $mimeTypes = self::NEXTCLOUD_TYPES;
	private IClientService&MockObject $clientService;
	private ICacheFactory&MockObject $cacheFactory;
	private IAppConfig&MockObject $appConfig;
	private LoggerInterface&MockObject $logger;
	private MemoryCache $cache;
	private MemoryCache $localCache;
	/** @var array<string, bool> Whether each app config key was last written as lazy. */
	private array $lazyKeys = [];
	private DiscoveryService $service;
	/** @var array<string, mixed> In-memory app config. */
	private array $config = [];
	private int $now = 1793016000;
	/** @var array<string, int> Until when each window is claimed. */
	private array $claimedUntil = [];
	private bool $claimTakenElsewhere = false;
	private ITimeFactory&MockObject $time;
	private WindowClaims&MockObject $windowClaims;
	private int $fetches = 0;
	/** @var list<string> The app config keys read, in order. */
	private array $readKeys = [];
	/** @var array<string, string> What another process wrote, unseen until the cache is dropped. */
	private array $writtenElsewhere = [];
	/** @var list<string> The app config keys written or deleted, in order. */
	private array $writtenKeys = [];
	/** The key whose write stops the run, as a killed process or a lost database connection would. */
	private ?string $stopBeforeWriting = null;

	protected function setUp(): void {
		$this->clientService = $this->createMock(IClientService::class);
		$this->cacheFactory = $this->createMock(ICacheFactory::class);
		$this->appConfig = $this->createMock(IAppConfig::class);
		// Like Nextcloud's app config: a lazy value isn't returned to a read without `lazy`, and
		// a write reports whether the value changed.
		$this->appConfig->method('getValueString')->willReturnCallback(
			fn (string $app, string $key, string $default = '', bool $lazy = false): string => (string)$this->read($key, $default, $lazy),
		);
		$this->appConfig->method('getValueInt')->willReturnCallback(
			fn (string $app, string $key, int $default = 0, bool $lazy = false): int => (int)$this->read($key, $default, $lazy),
		);
		$this->appConfig->method('getValueArray')->willReturnCallback(
			fn (string $app, string $key, array $default = [], bool $lazy = false): array => (array)$this->read($key, $default, $lazy),
		);
		$write = fn (string $app, string $key, mixed $value, bool $lazy = false): bool => $this->write($key, $value, $lazy);
		$this->appConfig->method('setValueString')->willReturnCallback($write);
		$this->appConfig->method('setValueInt')->willReturnCallback($write);
		$this->appConfig->method('setValueArray')->willReturnCallback($write);
		$this->appConfig->method('clearCache')->willReturnCallback(function (): void {
			$this->config = array_replace($this->config, $this->writtenElsewhere);
		});
		$this->appConfig->method('deleteKey')->willReturnCallback(function (string $app, string $key): void {
			$this->writtenKeys[] = $key;
			unset($this->config[$key], $this->lazyKeys[$key]);
		});
		$this->logger = $this->createMock(LoggerInterface::class);
		$this->cache = new MemoryCache();
		$this->localCache = new MemoryCache();

		$this->time = $time = $this->createMock(ITimeFactory::class);
		$time->method('getTime')->willReturnCallback(fn (): int => $this->now);

		$this->cacheFactory->method('createDistributed')
			->with('office')
			->willReturn($this->cache);
		$this->cacheFactory->method('createLocal')
			->with('office')
			->willReturn($this->localCache);

		// The windows on the same fake clock; $claimTakenElsewhere: another request holds them.
		$this->windowClaims = $this->createMock(WindowClaims::class);
		$this->windowClaims->method('claim')->willReturnCallback(function (string $name, int $seconds): bool {
			if ($this->claimTakenElsewhere || ($this->claimedUntil[$name] ?? 0) > $this->now) {
				return false;
			}
			$this->claimedUntil[$name] = $this->now + $seconds;
			return true;
		});

		$this->service = new DiscoveryService(
			new EditorServerClient($this->clientService, $this->appConfig, $this->createMock(LoggerInterface::class)),
			$this->cacheFactory,
			$this->appConfig,
			$this->logger,
			$this->windowClaims,
			new DiscoveryFetchLog($this->appConfig, $time, $this->createMock(LoggerInterface::class)),
			$this->detector(),
		);
	}

	private function read(string $key, mixed $default, bool $lazy): mixed {
		$this->readKeys[] = $key;
		if (($this->lazyKeys[$key] ?? false) && !$lazy) {
			return $default;
		}
		return $this->config[$key] ?? $default;
	}

	private function write(string $key, mixed $value, bool $lazy): bool {
		if ($key === $this->stopBeforeWriting) {
			throw new \RuntimeException('stopped');
		}
		$changed = ($this->config[$key] ?? null) !== $value;
		$this->writtenKeys[] = $key;
		$this->config[$key] = $value;
		$this->lazyKeys[$key] = $lazy;
		return $changed;
	}

	private function fixture(string $name): string {
		return (string)file_get_contents(__DIR__ . '/../../fixtures/' . $name);
	}

	/** @param array<string, string> $values */
	private function mockAppConfig(array $values): void {
		$this->config = $values;
		$this->lazyKeys = [];
	}

	/** Store $xml as the document of the current wopi_url. */
	private function withDiscoveryXml(string $xml): void {
		$this->write('discovery', ($this->config['wopi_url'] ?? '') . "\n" . $xml, lazy: true);
	}

	/** @return resource like IResponse::getBody() with the `stream` option */
	private static function stream(string $body) {
		$stream = fopen('php://memory', 'r+');
		fwrite($stream, $body);
		rewind($stream);
		return $stream;
	}

	private function mockFetchReturns(string $body): IClient&MockObject {
		$response = $this->createMock(IResponse::class);
		$response->method('getBody')->willReturnCallback(static fn () => self::stream($body));

		$client = $this->createMock(IClient::class);
		$client->method('get')->willReturn($response);

		$this->clientService->method('newClient')->willReturn($client);
		return $client;
	}

	// --- supportsAccessHeader() ---

	/** @return array<string, array{string, bool}> */
	public static function accessHeaderDiscovery(): array {
		return [
			'announced' => ['<wopi-discovery accessHeader="true"><net-zone/></wopi-discovery>', true],
			'not announced' => ['<wopi-discovery><net-zone/></wopi-discovery>', false],
			'other value' => ['<wopi-discovery accessHeader="false"/>', false],
			'only on a child element' => ['<wopi-discovery><net-zone accessHeader="true"/></wopi-discovery>', false],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('accessHeaderDiscovery')]
	public function testSupportsAccessHeaderReadsTheDiscoveryRoot(string $xml, bool $expected): void {
		$this->withDiscoveryXml($xml);

		$this->assertSame($expected, $this->service->supportsAccessHeader());
	}

	public function testSupportsAccessHeaderIsFalseWithoutDiscovery(): void {
		$this->assertFalse($this->service->supportsAccessHeader());
	}

	private function mockFetchFails(): void {
		$client = $this->createMock(IClient::class);
		$client->method('get')->willThrowException(new \Exception('connection refused'));
		$this->clientService->method('newClient')->willReturn($client);
	}

	// --- get() / refresh() / resetCache() ---

	public function testGetReturnsTheStoredDocumentWithoutFetching(): void {
		$this->withDiscoveryXml('<stored/>');
		$this->clientService->expects($this->never())->method('newClient');

		$this->assertSame('<stored/>', $this->service->get());
	}

	/** A URL set by hand may carry white space or slashes; saving it clean is the same editor. */
	public function testGetFindsADocumentStoredUnderAnotherSpellingOfTheSameAddress(): void {
		$this->mockAppConfig(['wopi_url' => 'http://eo']);
		$this->write('discovery', " http://eo/ \n<stored/>", lazy: true);

		$this->assertSame('<stored/>', $this->service->get());
	}

	public function testGetNeverFetchesEvenWhenNothingIsStored(): void {
		$this->mockAppConfig(['wopi_url' => 'http://eo']);
		$this->clientService->expects($this->never())->method('newClient');

		$this->assertNull($this->service->get());
	}

	public function testRefreshStoresTheFetchedDocumentAsLazyConfig(): void {
		$this->mockAppConfig(['wopi_url' => 'http://eo']);
		$this->mockFetchReturns('<wopi-discovery/>');

		$this->assertTrue($this->service->refresh());
		$this->assertSame('<wopi-discovery/>', $this->service->get());
		$this->assertTrue($this->lazyKeys['discovery']);
	}

	public function testRefreshRequestsDiscoveryUrlWithOptions(): void {
		$this->mockAppConfig(['wopi_url' => 'http://eo']);

		$response = $this->createMock(IResponse::class);
		$response->method('getBody')->willReturn(self::stream('<wopi-discovery/>'));

		$client = $this->createMock(IClient::class);
		$client->expects($this->once())
			->method('get')
			->with(
				'http://eo/hosting/discovery',
				$this->callback(static function (array $options): bool {
					return $options['timeout'] === 15
						&& $options['connect_timeout'] === 5
						&& $options['stream'] === true
						&& $options['nextcloud']['allow_local_address'] === true
						&& !isset($options['verify']);
				})
			)
			->willReturn($response);
		$this->clientService->method('newClient')->willReturn($client);

		$this->assertTrue($this->service->refresh());
	}

	public function testRefreshDisablesCertificateVerificationWhenConfigured(): void {
		$this->mockAppConfig([
			'wopi_url' => 'http://eo',
			'disable_certificate_verification' => 'yes',
		]);

		$response = $this->createMock(IResponse::class);
		$response->method('getBody')->willReturn(self::stream('<wopi-discovery/>'));

		$client = $this->createMock(IClient::class);
		$client->expects($this->once())
			->method('get')
			->with(
				$this->anything(),
				$this->callback(static fn (array $options): bool => ($options['verify'] ?? null) === false)
			)
			->willReturn($response);
		$this->clientService->method('newClient')->willReturn($client);

		$this->service->refresh();
	}

	public function testRefreshKeepsTheStoredDocumentAndRemembersTheFailure(): void {
		$this->mockAppConfig(['wopi_url' => 'http://eo']);
		$this->withDiscoveryXml('<stored/>');
		$this->mockFetchFails();
		// The stored copy still works, so an outage doesn't log an error every job run.
		$this->logger->expects($this->once())->method('log')->with(LogLevel::WARNING);

		$this->assertFalse($this->service->refresh());
		$this->assertSame('<stored/>', $this->service->get());
		$this->assertTrue($this->localCache->hasKey('discovery_failed'));
	}

	public function testRefreshLogsAnErrorWhileNothingIsStored(): void {
		$this->mockAppConfig(['wopi_url' => 'http://eo']);
		$this->mockFetchFails();
		$this->logger->expects($this->once())->method('log')->with(LogLevel::ERROR);

		$this->assertFalse($this->service->refresh());
	}

	public function testADocumentFromAnotherEditorUrlIsNotUsed(): void {
		// wopi_url changed without the admin settings, e.g. with occ config:app:set.
		$this->mimesAfterFetching($this->fixture('discovery-collabora.xml'));
		$this->config['wopi_url'] = 'http://other-eo';
		$this->clientService->expects($this->never())->method('newClient');

		$this->assertNull($this->service->get());
		$this->assertFalse($this->service->isAvailable());
		$this->assertSame(self::FALLBACK_MIMES, $this->service->getOpenableMimeTypes());
	}

	public function testAnEditorUrlChangeDuringTheFetchDoesNotPassTheOldDocumentOff(): void {
		// The admin points wopi_url at another editor while the background job fetches from
		// the previous one.
		$this->mockAppConfig(['wopi_url' => 'http://eo']);
		$response = $this->createMock(IResponse::class);
		$response->method('getBody')->willReturnCallback(function () {
			$this->config['wopi_url'] = 'http://new-eo';
			return self::stream($this->fixture('discovery-collabora.xml'));
		});
		$client = $this->createMock(IClient::class);
		$client->method('get')->willReturn($response);
		$this->clientService->method('newClient')->willReturn($client);

		$this->service->refresh(force: true);

		$this->assertNull($this->service->get());
		$this->assertSame(self::FALLBACK_MIMES, $this->service->getOpenableMimeTypes());
	}

	public function testRefreshStoresTheDocumentOfTheNewEditorUrl(): void {
		$this->mockAppConfig(['wopi_url' => 'http://eo', 'discovery' => "http://old-eo\n<wopi-discovery/>"]);
		$this->mockFetchReturns('<wopi-discovery/>');

		$this->assertTrue($this->service->refresh());
		$this->assertSame('<wopi-discovery/>', $this->service->get());
	}

	public function testRefreshDoesNotStoreAnUnparsableAnswer(): void {
		$this->mockAppConfig(['wopi_url' => 'http://eo']);
		$this->withDiscoveryXml('<stored/>');
		$this->mockFetchReturns('<html>proxy error');

		$this->assertFalse($this->service->refresh());
		$this->assertSame('<stored/>', $this->service->get());
	}

	public function testRefreshDoesNotStoreAnAnswerThatIsNotWopiDiscovery(): void {
		// E.g. the login page of an authenticating proxy, or a misrouted virtual host.
		$this->mockAppConfig(['wopi_url' => 'http://eo']);
		$this->withDiscoveryXml('<stored/>');
		$this->mockFetchReturns('<html><body><form>Log in</form></body></html>');

		$this->assertFalse($this->service->refresh());
		$this->assertSame('<stored/>', $this->service->get());
	}

	/**
	 * A discovery document that isn't UTF-8 parses, but MySQL and PostgreSQL refuse to store it:
	 * it counts as a failed fetch, and the stored one is kept.
	 */
	public function testADocumentThatIsNotUtf8IsNotStored(): void {
		$this->mockAppConfig(['wopi_url' => 'http://eo']);
		$this->withDiscoveryXml(self::SIGNING);
		$this->mockFetchReturns("<?xml version=\"1.0\" encoding=\"ISO-8859-1\"?>\n<wopi-discovery><net-zone name=\"caf\xe9\"/></wopi-discovery>");

		$this->assertFalse($this->service->refresh(force: true, acceptUnsigned: true));
		$this->assertSame(self::SIGNING, $this->service->get());
		$this->assertSame(DiscoveryFetchProblem::NotDiscovery, $this->fetchState()?->problem, 'recorded for the setup checks');
	}

	public function testADocumentWithProofKeysIsNotReplacedByOneWithout(): void {
		$this->mockAppConfig(['wopi_url' => 'http://eo']);
		$this->withDiscoveryXml(self::SIGNING);
		$this->service->getProofKeys();
		$this->mockFetchReturns('<wopi-discovery/>');
		$this->logger->expects($this->once())->method('warning');

		$this->assertFalse($this->service->refresh(force: true));
		$this->assertSame(self::SIGNING, $this->service->get());
		$this->assertSame('Q3Vy', $this->service->getProofKeys()?->modulus);
	}

	public function testTheAdminSaveReplacesADocumentWithProofKeysByOneWithoutAtOnce(): void {
		$this->mockAppConfig(['wopi_url' => 'http://eo']);
		$this->withDiscoveryXml(self::SIGNING);
		$this->service->getProofKeys();
		$this->mockFetchReturns('<wopi-discovery/>');

		$this->assertTrue($this->service->refresh(force: true, acceptUnsigned: true));
		// The next background run, even before a WOPI request, keeps it without a complaint.
		$this->logger->expects($this->never())->method('warning');
		$this->assertTrue($this->service->refresh(force: true));

		$this->assertSame('<wopi-discovery/>', $this->service->get());
		$this->assertNull($this->service->getProofKeys());
	}

	public function testRefreshReadsFromTheAddressWithoutTheWhiteSpaceAroundIt(): void {
		$this->mockAppConfig(['wopi_url' => " http://eo/ \n"]);
		$asked = [];
		$client = $this->createMock(IClient::class);
		$client->method('get')->willReturnCallback(function (string $url) use (&$asked): IResponse {
			$asked[] = $url;
			$response = $this->createMock(IResponse::class);
			$response->method('getBody')->willReturn(self::stream('<wopi-discovery><net-zone/></wopi-discovery>'));
			return $response;
		});
		$this->clientService->method('newClient')->willReturn($client);

		$this->assertTrue($this->service->refresh(force: true));

		$this->assertSame(['http://eo/hosting/discovery'], $asked);
	}

	/** The setup checks look the record of a fetch up by the address as it is set. */
	public function testTheFetchRecordIsFoundByTheAddressAsItIsSet(): void {
		$this->mockAppConfig(['wopi_url' => ' http://eo ']);
		$this->mockFetchReturns('<wopi-discovery><net-zone/></wopi-discovery>');

		$this->service->refresh(force: true);

		$log = new DiscoveryFetchLog($this->appConfig, $this->time, $this->createMock(LoggerInterface::class));
		$this->assertNotNull($log->forEditor(' http://eo ')?->succeededAt);
	}

	public function testRefreshDoesNotStoreAnAnswerLargerThanOneMebibyte(): void {
		$this->mockAppConfig(['wopi_url' => 'http://eo']);
		$this->withDiscoveryXml('<stored/>');
		$this->mockFetchReturns('<wopi-discovery>' . str_repeat(' ', 1024 * 1024) . '</wopi-discovery>');
		$this->logger->expects($this->once())->method('log')->with(LogLevel::WARNING, $this->stringContains('larger than 1048576 bytes'));

		$this->assertFalse($this->service->refresh());
		$this->assertSame('<stored/>', $this->service->get());
	}

	/** @return array<string, mixed> the request options of one refresh */
	private function refreshOptions(): array {
		$this->mockAppConfig(['wopi_url' => 'http://eo']);
		$captured = [];
		$client = $this->mockFetchReturns('<wopi-discovery/>');
		$client->method('get')->with($this->anything(), $this->callback(function (array $options) use (&$captured): bool {
			$captured = $options;
			return true;
		}));
		$this->service->refresh();
		return $captured;
	}

	public function testRefreshAsksTheClientToCapTheInflatedAnswerAtOneMebibyte(): void {
		// EditorServerClientTest (integration) shows Nextcloud's client honouring it.
		$this->assertSame(1024 * 1024, $this->refreshOptions()['nextcloud']['max_body_size'] ?? null);
	}

	public function testRefreshPassesAWireByteCallbackThatThrowsPastOneMebibyte(): void {
		$progress = $this->refreshOptions()['progress'];
		$this->assertIsCallable($progress);
		$progress(0, 1024 * 1024);
		$progress(1024 * 1024, 1024);
		foreach ([[0, 1024 * 1024 + 1], [300 * 1024 * 1024, 0]] as [$total, $downloaded]) {
			try {
				$progress($total, $downloaded);
				$this->fail("$total/$downloaded bytes went on");
			} catch (\LengthException) {
			}
		}
	}

	public function testRefreshDoesNotFetchWhenEditorUrlIsNotConfigured(): void {
		$this->mockAppConfig([]);
		$this->clientService->expects($this->never())->method('newClient');
		$this->logger->expects($this->never())->method('log');

		$this->assertFalse($this->service->refresh());
	}

	public function testRefreshDoesNotRetryWhileAFailureIsRemembered(): void {
		$this->localCache->set('discovery_failed', true);
		$this->mockAppConfig(['wopi_url' => 'http://eo']);
		$this->clientService->expects($this->never())->method('newClient');

		$this->assertFalse($this->service->refresh());
	}

	public function testForcedRefreshIgnoresARememberedFailure(): void {
		$this->localCache->set('discovery_failed', true);
		$this->mockAppConfig(['wopi_url' => 'http://eo']);
		$this->mockFetchReturns('<wopi-discovery/>');

		$this->assertTrue($this->service->refresh(force: true));
		$this->assertFalse($this->localCache->hasKey('discovery_failed'));
	}

	public function testResetCacheForgetsTheDocumentAndThisNodesFailureMarker(): void {
		$this->withDiscoveryXml('<stored/>');
		$this->localCache->set('discovery_failed', true);

		$this->service->resetCache();

		$this->assertNull($this->service->get());
		$this->assertFalse($this->localCache->hasKey('discovery_failed'));
	}

	public function testIsAvailableNeverFetches(): void {
		$this->mockAppConfig(['wopi_url' => 'http://eo']);
		$this->clientService->expects($this->never())->method('newClient');

		$this->assertFalse($this->service->isAvailable());
	}

	public function testIsAvailableWithAStoredDocument(): void {
		$this->withDiscoveryXml('<wopi-discovery/>');

		$this->assertTrue($this->service->isAvailable());
	}

	public function testEnsureAvailableFetchesOnceWhenNothingIsStored(): void {
		$this->mockAppConfig(['wopi_url' => 'http://eo']);
		$this->mockFetchReturns('<wopi-discovery/>')->expects($this->once())->method('get');

		$this->assertTrue($this->service->ensureAvailable());
		$this->assertTrue($this->service->ensureAvailable());
	}

	public function testEnsureAvailableIsFalseWhileTheEditorIsUnreachable(): void {
		$this->mockAppConfig(['wopi_url' => 'http://eo']);
		$this->mockFetchFails();

		$this->assertFalse($this->service->ensureAvailable());
	}

	public function testEnsureAvailableDoesNotRetryAnUnreachableEditorForAMinute(): void {
		// Opening files while the editor server is down must not wait on it each time.
		$this->mockAppConfig(['wopi_url' => 'http://eo']);
		$client = $this->createMock(IClient::class);
		$client->expects($this->once())->method('get')->willThrowException(new \Exception('connection refused'));
		$this->clientService->method('newClient')->willReturn($client);

		$this->assertFalse($this->service->ensureAvailable());
		$this->assertFalse($this->service->ensureAvailable());
	}

	// --- getUrlSrcs() ---

	public function testGetUrlSrcsRejectsNonAlnumExtension(): void {
		$this->clientService->expects($this->never())->method('newClient');
		$this->assertSame([], $this->service->getUrlSrcs('docx" or "1"="1'));
	}

	public function testGetUrlSrcsRejectsExtensionLongerThan20Chars(): void {
		$this->assertSame([], $this->service->getUrlSrcs(str_repeat('a', 21)));
	}

	public function testGetUrlSrcsRejectsEmptyExtension(): void {
		$this->assertSame([], $this->service->getUrlSrcs(''));
	}

	public function testGetUrlSrcsReturnsUrlsrcForMatchingExtensionAndAction(): void {
		$this->withDiscoveryXml($this->fixture('discovery-onlyoffice.xml'));
		$urlsrc = ($this->service->getUrlSrcs('docx')['edit'] ?? null);
		$this->assertStringContainsString('hosting/wopi/word/edit', (string)$urlsrc);
	}

	public function testGetUrlSrcsFindsViewAction(): void {
		$this->withDiscoveryXml($this->fixture('discovery-onlyoffice.xml'));
		$urlsrc = ($this->service->getUrlSrcs('docx')['view'] ?? null);
		$this->assertStringContainsString('hosting/wopi/word/view', (string)$urlsrc);
	}

	public function testGetUrlSrcsReturnsNullWhenActionNotFoundForExtension(): void {
		$this->withDiscoveryXml($this->fixture('discovery-onlyoffice.xml'));
		// pdf only has a "view" action in the fixture, not "edit".
		$this->assertNull(($this->service->getUrlSrcs('pdf')['edit'] ?? null));
	}

	public function testGetUrlSrcsReturnsNullWhenExtensionNotInDiscovery(): void {
		$this->withDiscoveryXml($this->fixture('discovery-onlyoffice.xml'));
		$this->assertNull(($this->service->getUrlSrcs('odt')['edit'] ?? null));
	}

	public function testGetUrlSrcsReturnsNullBeforeTheFirstFetch(): void {
		$this->mockAppConfig(['wopi_url' => 'http://eo']);
		$this->clientService->expects($this->never())->method('newClient');

		$this->assertNull(($this->service->getUrlSrcs('docx')['edit'] ?? null));
	}

	public function testGetUrlSrcsReturnsNullAndLogsOnMalformedXml(): void {
		$this->withDiscoveryXml('<not valid xml');
		$this->logger->expects($this->once())->method('error');
		$this->assertNull(($this->service->getUrlSrcs('docx')['edit'] ?? null));
	}

	public function testGetUrlSrcsGivesEachActionTheExtensionHas(): void {
		$this->withDiscoveryXml($this->fixture('discovery-onlyoffice.xml'));

		$urlsrcs = $this->service->getUrlSrcs('docx');

		$this->assertStringContainsString('hosting/wopi/word/edit', $urlsrcs['edit'] ?? '');
		$this->assertStringContainsString('hosting/wopi/word/view', $urlsrcs['view'] ?? '');
		$this->assertSame([], $this->service->getUrlSrcs('odt'));
	}

	/** A file's extension is matched whatever its case: REPORT.DOCX opens as a .docx. */
	public function testGetUrlSrcsMatchesTheExtensionWhateverItsCase(): void {
		$this->withDiscoveryXml($this->fixture('discovery-onlyoffice.xml'));

		$this->assertSame($this->service->getUrlSrcs('docx'), $this->service->getUrlSrcs('DOCX'));
		$this->assertSame($this->service->getUrlSrcs('docx'), $this->service->getUrlSrcs('Docx'));
		$this->assertNotSame([], $this->service->getUrlSrcs('DOCX'));
	}

	/** Discovery's side is compared in lower case too, not only the file's. */
	public function testGetUrlSrcsMatchesAnExtensionDiscoveryListsInUpperCase(): void {
		$this->withDiscoveryXml(<<<'XML'
			<?xml version="1.0" encoding="utf-8"?>
			<wopi-discovery>
				<net-zone name="external-http"><app name="Word">
					<action name="edit" ext="DOCX" urlsrc="http://eo/edit?"/>
					<action name="view" ext="Docx" urlsrc="http://eo/view?"/>
				</app></net-zone>
			</wopi-discovery>
			XML);

		$expected = ['edit' => 'http://eo/edit?', 'view' => 'http://eo/view?'];
		$this->assertSame($expected, $this->service->getUrlSrcs('docx'));
		$this->assertSame($expected, $this->service->getUrlSrcs('DOCX'));
		$this->assertSame($expected, $this->service->getUrlSrcs('Docx'));
	}

	public function testGetUrlSrcsKeepsTheFirstUrlsrcOfAnAction(): void {
		$this->withDiscoveryXml(<<<'XML'
			<?xml version="1.0" encoding="utf-8"?>
			<wopi-discovery>
				<net-zone name="external-http"><app name="Word"><action name="edit" ext="docx" urlsrc="http://eo/first?"/></app></net-zone>
				<net-zone name="internal-http"><app name="Word"><action name="edit" ext="docx" urlsrc="http://eo/second?"/></app></net-zone>
			</wopi-discovery>
			XML);

		$this->assertSame(['edit' => 'http://eo/first?'], $this->service->getUrlSrcs('docx'));
	}

	private function detector(): IMimeTypeDetector {
		$detector = $this->createMock(IMimeTypeDetector::class);
		$detector->method('getAllMappings')->willReturnCallback(
			fn (): array => array_map(static fn (string $type): array => [$type, null], $this->mimeTypes),
		);
		return $detector;
	}

	// --- getEditableExtensions() ---

	public function testGetEditableExtensionsListsEachExtensionWithAnEditActionOnceStored(): void {
		// As Euro-Office does: an app named for the ODG mimetype with only a view action.
		$this->config['wopi_url'] = 'http://eo';
		$this->mockFetchReturns(<<<XML
			<wopi-discovery><net-zone name="external-http">
				<app name="Word">
					<action name="view" ext="docx" urlsrc="http://eo/view?"/>
					<action name="edit" ext="docx" urlsrc="http://eo/edit?"/>
				</app>
				<app name="Excel"><action name="edit" ext="xlsx" urlsrc="http://eo/edit?"/></app>
				<app name="Excel"><action name="edit" ext="xlsx" urlsrc="http://eo/edit?"/></app>
				<app name="application/vnd.oasis.opendocument.graphics"><action name="view" ext="odg" urlsrc="http://eo/view?"/></app>
			</net-zone></wopi-discovery>
			XML);
		$this->assertTrue($this->service->refresh());

		$this->assertSame(['docx', 'xlsx'], $this->service->getEditableExtensions());
	}

	public function testGetEditableExtensionsFallsBackWithoutFetchingWhileNothingIsStored(): void {
		// Runs while rendering every Files page, like getOpenableMimeTypes().
		$this->mockAppConfig(['wopi_url' => 'http://eo']);
		$this->clientService->expects($this->never())->method('newClient');

		$this->assertSame(['docx', 'xlsx', 'pptx', 'odt', 'ods', 'odp'], $this->service->getEditableExtensions());
		$this->assertNotContains('discovery', $this->readKeys);
	}

	public function testGetEditableExtensionsIsEmptyWithoutAnEditor(): void {
		$this->mockAppConfig([]);

		$this->assertSame([], $this->service->getEditableExtensions());
	}

	public function testGetEditableExtensionsIgnoresAListStoredForAnotherEditor(): void {
		$this->mockAppConfig(['wopi_url' => 'http://eo']);
		$this->write('supported_mimes', ['url' => 'http://old', 'mimes' => [], 'editable' => ['md']], lazy: false);

		$this->assertSame(['docx', 'xlsx', 'pptx', 'odt', 'ods', 'odp'], $this->service->getEditableExtensions());
	}

	public function testGetEditableExtensionsFallsBackForAListStoredBeforeItHeldThem(): void {
		$this->mockAppConfig(['wopi_url' => 'http://eo']);
		$this->write('supported_mimes', ['url' => 'http://eo', 'mimes' => ['text/plain']], lazy: false);

		$this->assertSame(['docx', 'xlsx', 'pptx', 'odt', 'ods', 'odp'], $this->service->getEditableExtensions());
	}

	// --- getOpenableMimeTypes() ---

	/** @return list<string> */
	private function mimesAfterFetching(string $xml): array {
		$this->config['wopi_url'] = 'http://eo';
		$this->mockFetchReturns($xml);
		$this->assertTrue($this->service->refresh());
		return $this->service->getOpenableMimeTypes();
	}

	public function testGetOpenableMimeTypesDoesNotDependOnHowDiscoveryNamesItsApps(): void {
		// Euro-Office names its apps "Word", "Excel", ...; the types come from the extensions.
		$mimes = $this->mimesAfterFetching($this->fixture('discovery-onlyoffice.xml'));

		$this->assertContains(self::NEXTCLOUD_TYPES['docx'], $mimes);
		$this->assertContains(self::NEXTCLOUD_TYPES['xlsx'], $mimes);
	}

	public function testGetOpenableMimeTypesAreTheServersSpellings(): void {
		$mimes = $this->mimesAfterFetching($this->fixture('discovery-euro-office.xml'));

		foreach (['docm', 'xlsm', 'vsdx', 'fodt', 'txt', 'md'] as $extension) {
			$this->assertContains(self::NEXTCLOUD_TYPES[$extension], $mimes, $extension);
		}
		$this->assertNotContains(self::NEXTCLOUD_TYPES['fb2'], $mimes);
	}

	public function testGetOpenableMimeTypesLeaveOutTheTypeOfAnyFileWhatsoever(): void {
		$this->mimeTypes['hwp'] = 'application/octet-stream';

		$this->assertNotContains('application/octet-stream', $this->mimesAfterFetching($this->fixture('discovery-euro-office.xml')));
	}

	public function testGetOpenableMimeTypesReturnsMimeTypesForCollaboraStyleDiscovery(): void {
		$mimes = $this->mimesAfterFetching($this->fixture('discovery-collabora.xml'));

		$this->assertContains('application/vnd.openxmlformats-officedocument.wordprocessingml.document', $mimes);
		$this->assertContains('application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', $mimes);
	}

	public function testGetOpenableMimeTypesDeduplicatesRepeatedMimeTypes(): void {
		$this->mimeTypes['jpg'] = 'image/jpeg';
		$this->mimeTypes['jpeg'] = 'image/jpeg';

		$mimes = $this->mimesAfterFetching(<<<XML
			<wopi-discovery><net-zone name="external-http">
				<app name="image/jpeg">
					<action name="view" ext="jpg" urlsrc="http://eo/view?"/>
					<action name="view" ext="jpeg" urlsrc="http://eo/view?"/>
				</app>
			</net-zone></wopi-discovery>
			XML);

		$this->assertSame(['image/jpeg'], $mimes);
	}

	public function testGetOpenableMimeTypesNeverFetches(): void {
		// Runs while rendering every Files page: the small list only, never the document. With
		// nothing stored (the editor configured with occ), opening a file fetches discovery.
		$this->mockAppConfig(['wopi_url' => 'http://eo']);
		$this->clientService->expects($this->never())->method('newClient');

		$this->assertSame(self::FALLBACK_MIMES, $this->service->getOpenableMimeTypes());
		$this->assertNotContains('discovery', $this->readKeys);
	}

	public function testGetOpenableMimeTypesAreStoredNextToTheDocument(): void {
		// Every node reads document and mimetypes from app config, never a list parsed
		// from an older document; the list is small enough to load with every request.
		$this->config['wopi_url'] = 'http://eo';
		$first = $this->createMock(IResponse::class);
		$first->method('getBody')->willReturn(self::stream($this->fixture('discovery-collabora.xml')));
		$second = $this->createMock(IResponse::class);
		$second->method('getBody')->willReturn(self::stream('<wopi-discovery><net-zone><app name="Word"><action name="view" ext="txt" urlsrc="http://eo/view?"/></app></net-zone></wopi-discovery>'));
		$client = $this->createMock(IClient::class);
		$client->method('get')->willReturnOnConsecutiveCalls($first, $second);
		$this->clientService->method('newClient')->willReturn($client);

		$this->service->refresh();
		$this->assertNotSame([], $this->service->getOpenableMimeTypes());
		$this->assertFalse($this->lazyKeys['supported_mimes']);

		$this->service->refresh();
		$this->assertSame(['text/plain'], $this->service->getOpenableMimeTypes());

		$this->service->resetCache();
		$this->assertSame(self::FALLBACK_MIMES, $this->service->getOpenableMimeTypes());
	}

	// --- getOpenableExtensions() ---

	/** @return list<string> */
	private function extensionsAfterFetching(string $xml): array {
		$this->config['wopi_url'] = 'http://eo';
		$this->mockFetchReturns($xml);
		$this->assertTrue($this->service->refresh());
		return $this->service->getOpenableExtensions();
	}

	/** @return iterable<string, array{string}> */
	public static function euroOfficeExtensions(): iterable {
		foreach (explode(' ', self::EURO_OFFICE_EXTENSIONS) as $extension) {
			yield $extension => [$extension];
		}
	}

	#[DataProvider('euroOfficeExtensions')]
	public function testEveryTypeEuroOfficeOpensIsOffered(string $extension): void {
		$offered = $this->extensionsAfterFetching($this->fixture('discovery-euro-office.xml'));

		$this->assertSame(!in_array($extension, self::NOT_OFFERED, true), in_array($extension, $offered, true));
		// What is offered opens.
		$this->assertTrue(EditorActionChooser::opens($this->service->getUrlSrcs($extension)));
	}

	public function testNothingElseIsOfferedForEuroOffice(): void {
		$offered = $this->extensionsAfterFetching($this->fixture('discovery-euro-office.xml'));

		$this->assertSame([], array_values(array_diff($offered, explode(' ', self::EURO_OFFICE_EXTENSIONS))));
	}

	public function testEveryTypeCollaboraOpensIsOffered(): void {
		$offered = $this->extensionsAfterFetching($this->fixture('discovery-collabora-26.04.xml'));
		sort($offered, SORT_STRING);

		// fb2 too: Collabora only shows it.
		$this->assertSame(explode(' ', self::COLLABORA_EXTENSIONS), $offered);
	}

	public function testGetOpenableExtensionsAreThoseWithAnActionTheEditorOpensFilesWith(): void {
		$offered = $this->extensionsAfterFetching(<<<XML
			<wopi-discovery><net-zone name="external-http">
				<app name="Word">
					<action name="edit" ext="DOCX" urlsrc="http://eo/edit?"/>
					<action name="view" ext="docx" urlsrc="http://eo/view?"/>
					<action name="view_comment" ext="pdf" urlsrc="http://eo/comment?"/>
					<action name="convert" ext="doc" urlsrc="http://eo/convert?"/>
					<action name="mobileView" ext="rtf" urlsrc="http://eo/mobile?"/>
					<action name="view" ext="7" urlsrc="http://eo/view?"/>
					<action name="view" ext="no/such" urlsrc="http://eo/view?"/>
					<action name="getinfo" ext="" urlsrc="http://eo/capabilities"/>
				</app>
			</net-zone></wopi-discovery>
			XML);

		$this->assertSame(['docx', 'pdf', '7'], $offered);
	}

	public function testGetOpenableExtensionsFallsBackWithoutFetchingWhileNothingIsStored(): void {
		$this->mockAppConfig(['wopi_url' => 'http://eo']);
		$this->clientService->expects($this->never())->method('newClient');

		$this->assertSame(self::FALLBACK_EXTENSIONS, $this->service->getOpenableExtensions());
		$this->assertNotContains('discovery', $this->readKeys);
	}

	public function testGetOpenableExtensionsIsEmptyWithoutAnEditor(): void {
		$this->mockAppConfig([]);

		$this->assertSame([], $this->service->getOpenableExtensions());
	}

	/**
	 * What an installation has stored before the update: the document, and next to it the types
	 * the app names gave, without extensions.
	 */
	private function storedBeforeTheUpdate(): void {
		$this->mockAppConfig(['wopi_url' => 'http://eo']);
		$this->withDiscoveryXml($this->fixture('discovery-euro-office.xml'));
		$this->write('supported_mimes', ['url' => 'http://eo', 'mimes' => ['text/plain'], 'editable' => ['docx']], lazy: false);
		$this->clientService->expects($this->never())->method('newClient');
	}

	public function testAnUpdatedInstallationOffersWhatItsStoredDocumentOpens(): void {
		$this->storedBeforeTheUpdate();

		$offered = $this->service->getOpenableExtensions();

		foreach (['txt', 'pdf', 'docm', 'vsdx'] as $extension) {
			$this->assertContains($extension, $offered);
		}
		$this->assertContains(self::NEXTCLOUD_TYPES['docm'], $this->service->getOpenableMimeTypes());
	}

	public function testTheStoredDocumentIsReadOnceForIt(): void {
		$this->storedBeforeTheUpdate();
		$this->service->getOpenableExtensions();
		$this->readKeys = [];

		$this->assertContains('docm', $this->service->getOpenableExtensions());
		$this->service->getOpenableMimeTypes();

		$this->assertNotContains('discovery', $this->readKeys);
	}

	public function testAnUpdatedInstallationOffersItEvenIfItCannotBeStored(): void {
		// A read-only database, say: every page works, none fails.
		$this->storedBeforeTheUpdate();
		$this->stopBeforeWriting = 'supported_mimes';

		$this->assertContains('docm', $this->service->getOpenableExtensions());
		$this->assertContains(self::NEXTCLOUD_TYPES['docm'], $this->service->getOpenableMimeTypes());
	}

	public function testAListWithoutExtensionsAndNoDocumentFallsBack(): void {
		$this->mockAppConfig(['wopi_url' => 'http://eo']);
		$this->write('supported_mimes', ['url' => 'http://eo', 'mimes' => ['text/plain']], lazy: false);

		$this->assertSame(self::FALLBACK_EXTENSIONS, $this->service->getOpenableExtensions());
		$this->assertSame(self::FALLBACK_MIMES, $this->service->getOpenableMimeTypes());
	}

	public function testAStoredDocumentThatCannotBeReadIsReportedOnce(): void {
		$this->mockAppConfig(['wopi_url' => 'http://eo']);
		$this->withDiscoveryXml('<wopi-discovery');
		$this->write('supported_mimes', ['url' => 'http://eo', 'mimes' => ['text/plain']], lazy: false);
		$this->logger->expects($this->once())->method('error');

		$this->service->getOpenableExtensions();

		$this->assertSame(self::FALLBACK_EXTENSIONS, $this->service->getOpenableExtensions());
		$this->assertSame(self::FALLBACK_MIMES, $this->service->getOpenableMimeTypes());
		$this->assertSame(self::FALLBACK_EXTENSIONS, $this->service->getEditableExtensions());
	}

	public function testTheNextFetchReplacesWhatWasStoredForAnUnreadableDocument(): void {
		$this->mockAppConfig(['wopi_url' => 'http://eo']);
		$this->withDiscoveryXml('<wopi-discovery');
		$this->write('supported_mimes', ['url' => 'http://eo', 'mimes' => ['text/plain']], lazy: false);
		$this->service->getOpenableExtensions();
		$this->mockFetchReturns($this->fixture('discovery-euro-office.xml'));

		$this->assertTrue($this->service->refresh(force: true));

		$this->assertContains('docm', $this->service->getOpenableExtensions());
	}

	public function testNothingIsStoredForAnAddressThatChangedWhileItsDocumentWasRead(): void {
		$this->storedBeforeTheUpdate();
		$this->writtenElsewhere = ['wopi_url' => 'http://new-eo'];
		$this->writtenKeys = [];

		$this->assertSame(self::FALLBACK_EXTENSIONS, $this->service->getOpenableExtensions());

		$this->assertNotContains('supported_mimes', $this->writtenKeys);
	}

	public function testAnUnreadableDocumentKeepsTheStoredEditableList(): void {
		$this->mockAppConfig(['wopi_url' => 'http://eo']);
		$this->withDiscoveryXml('<wopi-discovery');
		$this->write('supported_mimes', ['url' => 'http://eo', 'mimes' => ['text/plain'], 'editable' => ['docx', 'odg']], lazy: false);

		$this->service->getOpenableExtensions();

		$this->assertSame(['docx', 'odg'], $this->service->getEditableExtensions());
	}

	public function testTypesAnotherProcessStoredMeanwhileAreKept(): void {
		$this->mockAppConfig(['wopi_url' => 'http://eo']);
		$this->withDiscoveryXml('<wopi-discovery');
		$this->write('supported_mimes', ['url' => 'http://eo', 'mimes' => ['text/plain']], lazy: false);
		$this->writtenElsewhere = ['supported_mimes' => ['url' => 'http://eo', 'mimes' => [], 'editable' => [], 'openable' => ['docm']]];

		$this->assertSame(['docm'], $this->service->getOpenableExtensions());
		$this->assertSame(['docm'], $this->service->getOpenableExtensions());
	}

	public function testFb2IsNotOfferedWhereAPhoneWouldEditIt(): void {
		$offered = $this->extensionsAfterFetching(<<<XML
			<wopi-discovery><net-zone name="external-http">
				<app name="Word">
					<action name="view" ext="fb2" urlsrc="http://eo/view?"/>
					<action name="mobileEdit" ext="fb2" urlsrc="http://eo/mobile?"/>
				</app>
			</net-zone></wopi-discovery>
			XML);

		$this->assertNotContains('fb2', $offered);
	}

	public function testFb2IsNotOfferedWhereOnlyADesktopWouldEditIt(): void {
		$offered = $this->extensionsAfterFetching(<<<XML
			<wopi-discovery><net-zone name="external-http">
				<app name="Word">
					<action name="view" ext="fb2" urlsrc="http://eo/view?"/>
					<action name="edit" ext="fb2" urlsrc="http://eo/edit?"/>
				</app>
			</net-zone></wopi-discovery>
			XML);

		$this->assertNotContains('fb2', $offered);
	}

	public function testTypesStoredForAnotherAddressMeanwhileAreNotTaken(): void {
		$this->mockAppConfig(['wopi_url' => 'http://eo']);
		$this->withDiscoveryXml('<wopi-discovery');
		$this->write('supported_mimes', ['url' => 'http://eo', 'mimes' => ['text/plain']], lazy: false);
		$this->writtenElsewhere = ['supported_mimes' => ['url' => 'http://other-eo', 'mimes' => [], 'editable' => ['odg'], 'openable' => ['docm']]];

		$this->assertSame(self::FALLBACK_EXTENSIONS, $this->service->getOpenableExtensions());
	}

	// --- the record of fetches, for the setup checks ---

	private function fetchState(): ?DiscoveryFetchState {
		return (new DiscoveryFetchLog($this->appConfig, $this->time, $this->createMock(LoggerInterface::class)))->forEditor('http://eo');
	}

	public function testRefreshRecordsWhenItFetchedTheDocument(): void {
		$this->mockAppConfig(['wopi_url' => 'http://eo']);
		$this->mockFetchReturns('<wopi-discovery/>');

		$this->assertTrue($this->service->refresh());

		$this->assertSame($this->now, $this->fetchState()?->succeededAt);
		$this->assertFalse($this->fetchState()->isFailing());
	}

	public function testRefreshRecordsEachSuccessAlsoWhenTheDocumentIsUnchanged(): void {
		$this->mockAppConfig(['wopi_url' => 'http://eo']);
		$this->mockFetchReturns('<wopi-discovery/>');
		$this->service->refresh();
		$this->now += 900;

		$this->service->refresh();

		$this->assertSame($this->now, $this->fetchState()?->succeededAt);
	}

	public function testRefreshRecordsAnUnreachableEditorWithTheReason(): void {
		$this->mockAppConfig(['wopi_url' => 'http://eo']);
		$this->mockFetchFails();

		$this->assertFalse($this->service->refresh());

		$state = $this->fetchState();
		$this->assertTrue($state?->isFailing());
		$this->assertSame(DiscoveryFetchProblem::Unreachable, $state->problem);
		$this->assertSame('', $state->detail, 'nothing of the message');
		$this->assertSame($this->now, $state->failedAt);
	}

	public function testRefreshRecordsAnAnswerThatIsNotDiscovery(): void {
		$this->mockAppConfig(['wopi_url' => 'http://eo']);
		$this->mockFetchReturns('<html><body><form>Log in</form></body></html>');

		$this->service->refresh();

		$this->assertSame(DiscoveryFetchProblem::NotDiscovery, $this->fetchState()?->problem);
		$this->assertTrue($this->fetchState()->isFailing());
	}

	public function testRefreshRecordsAnUnparsableAnswerAsNotDiscovery(): void {
		$this->mockAppConfig(['wopi_url' => 'http://eo']);
		$this->mockFetchReturns('<html>proxy error');

		$this->service->refresh();

		$this->assertSame(DiscoveryFetchProblem::NotDiscovery, $this->fetchState()?->problem);
	}

	public function testRefreshRecordsAnEditorThatDroppedItsProofKeys(): void {
		$this->mockAppConfig(['wopi_url' => 'http://eo']);
		$this->fetchesReturn([self::SIGNING, '<wopi-discovery/>']);
		$this->learnKeys();
		$this->now += 900;

		$this->assertFalse($this->request()->refresh(force: true));

		$state = $this->fetchState();
		$this->assertSame(DiscoveryFetchProblem::ProofKeysDropped, $state?->problem);
		$this->assertTrue($state->isFailing());
		$this->assertSame($this->now - 900, $state->succeededAt);
	}

	public function testRefreshRecordsNothingWhenItDidNotFetch(): void {
		$this->mockAppConfig([]);
		$this->service->refresh();
		$this->mockAppConfig(['wopi_url' => 'http://eo']);
		$this->localCache->set('discovery_failed', true);
		$this->clientService->expects($this->never())->method('newClient');

		$this->service->refresh();

		$this->assertArrayNotHasKey('discovery_fetch', $this->config);
	}

	/** @return array<string, array{\Throwable, string}> */
	public static function fetchFailures(): array {
		return [
			'an error status, with the answer quoted' => [new \Exception('Server error: `GET http://eo/hosting/discovery` resulted in a `502 Bad Gateway` response: [Fix it here](https://evil.example)', 502), 'HTTP status 502'],
			'a connection error' => [new \Exception('cURL error 28: Operation timed out after 5001 milliseconds with 0 bytes received (see https://curl.haxx.se/libcurl/c/libcurl-errors.html) for http://eo/hosting/discovery'), 'cURL error 28'],
			'anything else' => [new \RuntimeException('**urgent** [log in](https://evil.example)'), ''],
		];
	}

	/** The overview renders the reason as Markdown: nothing the editor's answer says goes into it. */
	#[\PHPUnit\Framework\Attributes\DataProvider('fetchFailures')]
	public function testRefreshRecordsAReasonOfItsOwnNotTheAnswersText(\Throwable $failure, string $reason): void {
		$this->mockAppConfig(['wopi_url' => 'http://eo']);
		$this->fetchesReturn([$failure]);

		$this->service->refresh();

		$this->assertSame($reason, $this->fetchState()?->detail);
	}

	public function testRefreshRecordsAnAnswerOverTheLimitAsTooLarge(): void {
		$this->mockAppConfig(['wopi_url' => 'http://eo']);
		$this->fetchesReturn([str_repeat('x', 1024 * 1024 + 1)]);

		$this->service->refresh();

		$this->assertSame(DiscoveryFetchProblem::TooLarge, $this->fetchState()?->problem);
	}

	public function testRefreshRecordsNoPartOfAnAnswerThatIsNotDiscovery(): void {
		$this->mockAppConfig(['wopi_url' => 'http://eo']);
		$this->fetchesReturn(['<a_href_evil_example/>']);

		$this->service->refresh();

		$this->assertSame(DiscoveryFetchProblem::NotDiscovery, $this->fetchState()?->problem);
		$this->assertStringNotContainsString('evil', $this->fetchState()->detail);
	}

	public function testASuccessAfterAFailureIsNoLongerFailing(): void {
		$this->mockAppConfig(['wopi_url' => 'http://eo']);
		$this->fetchesReturn(['<html>proxy error', '<wopi-discovery/>']);
		$this->request()->refresh(force: true);
		$this->now += 900;

		$this->request()->refresh(force: true);

		$state = $this->fetchState();
		$this->assertFalse($state?->isFailing());
		$this->assertNull($state->failedAt, 'the Nextcloud log keeps the failure');
	}

	public function testRefreshCompletesARunThatStoppedBetweenItsWrites(): void {
		$this->mockAppConfig(['wopi_url' => 'http://eo']);
		$this->withDiscoveryXml($this->fixture('discovery-collabora.xml'));
		$this->mockFetchReturns($this->fixture('discovery-collabora.xml'));

		$this->service->refresh();

		$this->assertNotSame([], $this->service->getOpenableMimeTypes());
	}

	public function testGetOpenableMimeTypesIsEmptyWithoutAnEditor(): void {
		$this->mockAppConfig([]);

		$this->assertSame([], $this->service->getOpenableMimeTypes());
	}

	public function testGetOpenableMimeTypesUsesTheStoredList(): void {
		$this->config['wopi_url'] = 'http://eo';
		$this->mockFetchReturns('<wopi-discovery><net-zone><app name="Word"><action name="view" ext="txt" urlsrc="http://eo/view?"/></app></net-zone></wopi-discovery>');
		$this->assertTrue($this->service->refresh());
		$this->readKeys = [];

		$this->assertSame(['text/plain'], $this->service->getOpenableMimeTypes());
		$this->assertNotContains('discovery', $this->readKeys);
	}

	// --- buildEditorUrl() ---

	/** An exception's trace keeps the arguments of each call; logged with it, it must not carry the token. */
	public function testAFailureBuildingTheEditorUrlKeepsTheTokenOutOfItsTrace(): void {
		$this->assertSame('', (string)ini_get('zend.exception_ignore_args'), 'traces must keep their arguments for this test to mean anything');
		$appConfig = $this->createMock(IAppConfig::class);
		// Thrown from inside the call, so the trace runs through buildEditorUrl().
		$appConfig->method('getValueString')->willReturnCallback(static fn (): string => throw new \RuntimeException('config read failed'));
		$service = new DiscoveryService(
			new EditorServerClient($this->clientService, $appConfig, $this->createMock(LoggerInterface::class)),
			$this->cacheFactory,
			$appConfig,
			$this->logger,
			$this->windowClaims,
			new DiscoveryFetchLog($appConfig, $this->createMock(ITimeFactory::class), $this->createMock(LoggerInterface::class)),
			$this->detector(),
		);

		try {
			$service->buildEditorUrl('http://eo/hosting/wopi/word/edit?', 'http://nc.local/w', 'the-plain-access-token');
			$this->fail('expected the config read to fail');
		} catch (\RuntimeException $e) {
			$arguments = [];
			foreach ($e->getTrace() as $frame) {
				$arguments = [...$arguments, ...array_filter($frame['args'] ?? [], 'is_string')];
			}
			$this->assertContains('http://nc.local/w', $arguments, 'the trace keeps the call\'s other arguments');
			$this->assertNotContains('the-plain-access-token', $arguments);
		}
	}

	/** The proof check hands over the URL the editor called, which carries the access token for Euro-Office. */
	public function testAFailureMappingTheCalledUrlKeepsTheTokenOutOfItsTrace(): void {
		$this->assertSame('', (string)ini_get('zend.exception_ignore_args'), 'traces must keep their arguments for this test to mean anything');
		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('getValueString')->willReturnCallback(static fn (): string => throw new \RuntimeException('config read failed'));
		$service = new DiscoveryService(
			new EditorServerClient($this->clientService, $appConfig, $this->createMock(LoggerInterface::class)),
			$this->cacheFactory,
			$appConfig,
			$this->logger,
			$this->windowClaims,
			new DiscoveryFetchLog($appConfig, $this->createMock(ITimeFactory::class), $this->createMock(LoggerInterface::class)),
			$this->detector(),
		);

		try {
			$service->editorReachableUrl('http://nc.local/wopi/files/82?access_token=the-plain-access-token');
			$this->fail('expected the config read to fail');
		} catch (\RuntimeException $e) {
			$arguments = [];
			foreach ($e->getTrace() as $frame) {
				$arguments = [...$arguments, ...array_filter($frame['args'] ?? [], 'is_string')];
			}
			$this->assertContains('callback_url', $arguments, 'the trace keeps the config read\'s arguments');
			foreach ($arguments as $argument) {
				$this->assertStringNotContainsString('the-plain-access-token', $argument);
			}
		}
	}

	public function testBuildEditorUrlStripsPlaceholdersAndAppendsWopiSrcAndToken(): void {
		$this->mockAppConfig([]);

		$url = $this->service->buildEditorUrl(
			'http://eo/hosting/wopi/word/edit?<rs=DC_LLCC&><wopisrc=WOPI_SOURCE&>&',
			'http://nc.local/index.php/apps/office/wopi/files/82',
			'tok123',
		);

		$this->assertSame(
			'http://eo/hosting/wopi/word/edit?wopisrc=' . urlencode('http://nc.local/index.php/apps/office/wopi/files/82') . '&access_token=tok123',
			$url,
		);
	}

	public function testBuildEditorUrlFillsTheLaunchSettingsIntoThePlaceholdersTheEditorOffers(): void {
		$this->mockAppConfig([]);

		// Euro-Office's urlsrc.
		$url = $this->service->buildEditorUrl(
			'http://eo/hosting/wopi/word/edit?<rs=DC_LLCC&><dchat=DISABLE_CHAT&><embed=EMBEDDED&><fs=FULLSCREEN&><hid=HOST_SESSION_ID&><rec=RECORDING&><sc=SESSION_CONTEXT&><thm=THEME_ID&><ui=UI_LLCC&><wopisrc=WOPI_SOURCE&>&',
			'http://nc.local/index.php/apps/office/wopi/files/82',
			'tok123',
			new EditorLaunchSettings('de-DE', 'de-AT', '2'),
		);

		$this->assertSame(
			'http://eo/hosting/wopi/word/edit?rs=de-AT&thm=2&ui=de-DE&wopisrc=' . urlencode('http://nc.local/index.php/apps/office/wopi/files/82') . '&access_token=tok123',
			$url,
		);
	}

	public function testBuildEditorUrlDropsThePlaceholdersOfUnknownSettings(): void {
		$this->mockAppConfig([]);

		$url = $this->service->buildEditorUrl(
			'http://eo/hosting/wopi/word/edit?<rs=DC_LLCC&><thm=THEME_ID&><ui=UI_LLCC&><wopisrc=WOPI_SOURCE&>&',
			'http://nc.local/w',
			'tok',
			new EditorLaunchSettings('de', null, null),
		);

		$this->assertSame('http://eo/hosting/wopi/word/edit?ui=de&wopisrc=' . urlencode('http://nc.local/w') . '&access_token=tok', $url);
	}

	public function testBuildEditorUrlUrlEncodesTheLaunchSettings(): void {
		$this->mockAppConfig([]);

		$url = $this->service->buildEditorUrl(
			'http://eo/edit?<ui=UI_LLCC&><wopisrc=WOPI_SOURCE&>',
			'http://nc.local/w',
			'tok',
			new EditorLaunchSettings('de&x=1', null, null),
		);

		$this->assertStringStartsWith('http://eo/edit?ui=de%26x%3D1&wopisrc=', $url);
	}

	public function testBuildEditorUrlSendsTheLanguageAsLangWhenTheUrlsrcHasNoPlaceholders(): void {
		$this->mockAppConfig([]);

		// Collabora's urlsrc has no placeholders; it reads lang from the URL.
		$url = $this->service->buildEditorUrl(
			'http://code/browser/dist/cool.html?',
			'http://nc.local/w',
			'tok',
			new EditorLaunchSettings('de-DE', 'de-AT', '2'),
		);

		$this->assertSame('http://code/browser/dist/cool.html?WOPISrc=' . urlencode('http://nc.local/w') . '&access_token=tok&lang=de-DE', $url);
	}

	public function testBuildEditorUrlSendsNoLangWithoutALanguage(): void {
		$this->mockAppConfig([]);

		$url = $this->service->buildEditorUrl(
			'http://code/browser/dist/cool.html?',
			'http://nc.local/w',
			'tok',
			new EditorLaunchSettings(null, 'de-AT', '2'),
		);

		$this->assertSame('http://code/browser/dist/cool.html?WOPISrc=' . urlencode('http://nc.local/w') . '&access_token=tok', $url);
	}

	public function testBuildEditorUrlStartsTheQueryWhenTheUrlsrcHasNoQuestionMark(): void {
		$this->mockAppConfig([]);

		$url = $this->service->buildEditorUrl(
			'http://eo/edit<ui=UI_LLCC&><wopisrc=WOPI_SOURCE&>',
			'http://nc.local/w',
			'tok',
			new EditorLaunchSettings('de', null, null),
		);

		$this->assertSame('http://eo/edit?ui=de&wopisrc=' . urlencode('http://nc.local/w') . '&access_token=tok', $url);
	}

	public function testBuildEditorUrlWithoutAQuestionMarkOrSettings(): void {
		$this->mockAppConfig([]);

		$url = $this->service->buildEditorUrl('http://eo/edit<ui=UI_LLCC&><wopisrc=WOPI_SOURCE&>', 'http://nc.local/w', 'tok');

		$this->assertSame('http://eo/edit?wopisrc=' . urlencode('http://nc.local/w') . '&access_token=tok', $url);
	}

	public function testBuildEditorUrlSendsNoLangWhenTheUrlsrcHasPlaceholders(): void {
		$this->mockAppConfig([]);

		// Euro-Office's urlsrc offers UI_LLCC instead, and lang would override it.
		$url = $this->service->buildEditorUrl(
			'http://eo/hosting/wopi/word/edit?<ui=UI_LLCC&><wopisrc=WOPI_SOURCE&>&',
			'http://nc.local/w',
			'tok',
			new EditorLaunchSettings('de-DE', null, null),
		);

		parse_str((string)parse_url($url, PHP_URL_QUERY), $query);
		$this->assertSame('de-DE', $query['ui'] ?? null);
		$this->assertArrayNotHasKey('lang', $query);
	}

	public function testBuildEditorUrlNamesWopiSrcAsTheWopiSourcePlaceholderDoes(): void {
		$this->mockAppConfig([]);

		// Euro-Office's urlsrc, which reads only the lower-case name.
		$url = $this->service->buildEditorUrl(
			'http://eo/hosting/wopi/word/edit?<rs=DC_LLCC&><dchat=DISABLE_CHAT&><embed=EMBEDDED&><fs=FULLSCREEN&><hid=HOST_SESSION_ID&><rec=RECORDING&><sc=SESSION_CONTEXT&><thm=THEME_ID&><ui=UI_LLCC&><wopisrc=WOPI_SOURCE&>&',
			'http://nc.local/index.php/apps/office/wopi/files/82',
			'tok123',
		);

		$this->assertSame(
			'http://eo/hosting/wopi/word/edit?wopisrc=' . urlencode('http://nc.local/index.php/apps/office/wopi/files/82') . '&access_token=tok123',
			$url,
		);
	}

	public function testBuildEditorUrlKeepsTheCasingOfTheWopiSourcePlaceholder(): void {
		$this->mockAppConfig([]);

		$url = $this->service->buildEditorUrl(
			'http://editor/edit?<WopiSrc=WOPI_SOURCE&>&',
			'http://nc.local/wopi',
			'tok',
		);

		$this->assertSame('http://editor/edit?WopiSrc=' . urlencode('http://nc.local/wopi') . '&access_token=tok', $url);
	}

	public function testBuildEditorUrlGivesCollaborasUrlsrcFromDiscoveryOneWopiSrc(): void {
		$this->mockAppConfig(['wopi_url' => 'https://collabora']);
		$this->withDiscoveryXml($this->fixture('discovery-collabora.xml'));
		$urlsrc = ($this->service->getUrlSrcs('docx')['edit'] ?? null);
		$this->assertNotNull($urlsrc);

		$url = $this->service->buildEditorUrl($urlsrc, 'http://nc.local/w', 'tok');

		$this->assertSame('https://collabora/browser/dist/cool.html?WOPISrc=' . urlencode('http://nc.local/w') . '&access_token=tok', $url);
	}

	public function testBuildEditorUrlIgnoresAWopiSourcePlaceholderNameThatIsNotLetters(): void {
		$this->mockAppConfig([]);

		$url = $this->service->buildEditorUrl(
			'http://editor/edit?<access_token=WOPI_SOURCE&>&',
			'http://nc.local/wopi',
			'tok',
		);

		$this->assertSame('http://editor/edit?WOPISrc=' . urlencode('http://nc.local/wopi') . '&access_token=tok', $url);
	}

	public function testBuildEditorUrlAppendsWopiSrcInTheSpecCaseWithoutAWopiSourcePlaceholder(): void {
		$this->mockAppConfig([]);

		// Collabora's urlsrc has no placeholders, and Collabora reads only WOPISrc.
		$url = $this->service->buildEditorUrl(
			'http://code:9980/browser/1a2b3c/cool.html?',
			'http://nc.local/index.php/apps/office/wopi/files/82',
			'tok123',
		);

		$this->assertSame(
			'http://code:9980/browser/1a2b3c/cool.html?WOPISrc=' . urlencode('http://nc.local/index.php/apps/office/wopi/files/82') . '&access_token=tok123',
			$url,
		);
	}

	public function testBuildEditorUrlUsesAmpersandSeparatorWhenQueryStringRemains(): void {
		$this->mockAppConfig([]);

		$url = $this->service->buildEditorUrl(
			'http://eo/x?foo=bar&<rs=DC_LLCC&><wopisrc=WOPI_SOURCE&>&',
			'http://nc.local/wopi',
			'tok',
		);

		$this->assertStringStartsWith('http://eo/x?foo=bar&wopisrc=', $url);
	}

	public function testBuildEditorUrlStripsMultiplePlaceholders(): void {
		$this->mockAppConfig([]);

		$url = $this->service->buildEditorUrl(
			'http://eo/hosting/wopi/word/edit?<rs=DC_LLCC&><dchat=DISABLE_CHAT&><wopisrc=WOPI_SOURCE&>&',
			'http://nc.local/wopi',
			'tok',
		);

		$this->assertStringNotContainsString('<', $url);
		$this->assertStringNotContainsString('>', $url);
		$this->assertStringStartsWith('http://eo/hosting/wopi/word/edit?wopisrc=', $url);
	}

	public function testBuildEditorUrlSwapsToPublicWopiUrlWhenUrlsrcMatchesInternal(): void {
		$this->mockAppConfig([
			'wopi_url' => 'http://eo',
			'public_wopi_url' => 'https://eo.public.example.com',
		]);

		$url = $this->service->buildEditorUrl(
			'http://eo/hosting/wopi/word/edit?<rs=DC_LLCC&><wopisrc=WOPI_SOURCE&>&',
			'http://nc.local/wopi',
			'tok',
		);

		$this->assertStringStartsWith('https://eo.public.example.com/hosting/wopi/word/edit?wopisrc=', $url);
	}

	/** Set by hand, the address may have white space around it, and its discovery is still used. */
	public function testBuildEditorUrlSwapsToPublicWopiUrlWithWhiteSpaceAroundTheAddress(): void {
		$this->mockAppConfig([
			'wopi_url' => ' http://eo/ ',
			'public_wopi_url' => 'https://eo.public.example.com',
		]);

		$url = $this->service->buildEditorUrl(
			'http://eo/hosting/wopi/word/edit?<wopisrc=WOPI_SOURCE&>&',
			'http://nc.local/wopi',
			'tok',
		);

		$this->assertStringStartsWith('https://eo.public.example.com/hosting/wopi/word/edit?wopisrc=', $url);
	}

	public function testBuildEditorUrlLeavesUrlsrcUnchangedWhenNotMatchingInternalPrefix(): void {
		$this->mockAppConfig([
			'wopi_url' => 'http://eo',
			'public_wopi_url' => 'https://eo.public.example.com',
		]);

		$url = $this->service->buildEditorUrl(
			'http://other-host/hosting/wopi/word/edit?<rs=DC_LLCC&><wopisrc=WOPI_SOURCE&>&',
			'http://nc.local/wopi',
			'tok',
		);

		$this->assertStringStartsWith('http://other-host/hosting/wopi/word/edit?wopisrc=', $url);
	}

	public function testBuildEditorUrlIsNoOpWhenPublicWopiUrlNotConfigured(): void {
		$this->mockAppConfig(['wopi_url' => 'http://eo']);

		$url = $this->service->buildEditorUrl(
			'http://eo/hosting/wopi/word/edit?<rs=DC_LLCC&><wopisrc=WOPI_SOURCE&>&',
			'http://nc.local/wopi',
			'tok',
		);

		$this->assertStringStartsWith('http://eo/hosting/wopi/word/edit?wopisrc=', $url);
	}

	public function testBuildEditorUrlSwapsWopiSrcOriginToCallbackUrl(): void {
		$this->mockAppConfig(['callback_url' => 'http://nc-internal:8080']);

		$url = $this->service->buildEditorUrl(
			'http://eo/hosting/wopi/word/edit?<rs=DC_LLCC&><wopisrc=WOPI_SOURCE&>&',
			'https://nc.public.example.com:443/index.php/apps/office/wopi/files/82',
			'tok',
		);

		$expectedWopiSrc = 'http://nc-internal:8080/index.php/apps/office/wopi/files/82';
		$this->assertStringContainsString('wopisrc=' . urlencode($expectedWopiSrc), $url);
	}

	public function testBuildEditorUrlSwapsWopiSrcWithHttpsPortAndNoPath(): void {
		$this->mockAppConfig(['callback_url' => 'http://nc-internal:8080']);

		$url = $this->service->buildEditorUrl(
			'http://eo/hosting/wopi/word/edit?<rs=DC_LLCC&><wopisrc=WOPI_SOURCE&>&',
			'https://nc.public.example.com:8443',
			'tok',
		);

		$this->assertStringContainsString('wopisrc=' . urlencode('http://nc-internal:8080'), $url);
	}

	public function testBuildEditorUrlLeavesWopiSrcUnchangedWhenUnparsable(): void {
		$this->mockAppConfig(['callback_url' => 'http://nc-internal:8080']);

		$url = $this->service->buildEditorUrl(
			'http://eo/hosting/wopi/word/edit?<rs=DC_LLCC&><wopisrc=WOPI_SOURCE&>&',
			'not-a-url',
			'tok',
		);

		$this->assertStringContainsString('wopisrc=' . urlencode('not-a-url'), $url);
	}

	public function testBuildEditorUrlAppliesBothPublicWopiUrlAndCallbackUrlTransformations(): void {
		$this->mockAppConfig([
			'wopi_url' => 'http://eo',
			'public_wopi_url' => 'https://eo.public.example.com',
			'callback_url' => 'http://nc-internal:8080',
		]);

		$url = $this->service->buildEditorUrl(
			'http://eo/hosting/wopi/word/edit?<rs=DC_LLCC&><wopisrc=WOPI_SOURCE&>&',
			'https://nc.public.example.com/index.php/apps/office/wopi/files/82',
			'tok',
		);

		$this->assertStringStartsWith('https://eo.public.example.com/hosting/wopi/word/edit?wopisrc=', $url);
		$this->assertStringContainsString(
			urlencode('http://nc-internal:8080/index.php/apps/office/wopi/files/82'),
			$url,
		);
	}

	public function testBuildEditorUrlUrlEncodesTokenAndWopiSrc(): void {
		$this->mockAppConfig([]);

		$url = $this->service->buildEditorUrl(
			'http://eo/hosting/wopi/word/edit?<wopisrc=WOPI_SOURCE&>&',
			'http://nc.local/wopi?a=b',
			'tok en/2',
		);

		$this->assertStringContainsString('access_token=' . urlencode('tok en/2'), $url);
		$this->assertStringContainsString('wopisrc=' . urlencode('http://nc.local/wopi?a=b'), $url);
	}

	// --- editorReachableUrl() ---

	public function testEditorReachableUrlSwapsTheOriginForCallbackUrl(): void {
		$this->mockAppConfig(['callback_url' => 'http://nextcloud-internal:8080/']);

		$this->assertSame(
			'http://nextcloud-internal:8080/index.php/apps/office/wopi/files/82?access_token=tok',
			$this->service->editorReachableUrl('https://cloud.example.com/index.php/apps/office/wopi/files/82?access_token=tok'),
		);
	}

	public function testEditorReachableUrlIsUnchangedWithoutCallbackUrl(): void {
		$this->mockAppConfig([]);

		$this->assertSame('https://cloud.example.com/x', $this->service->editorReachableUrl('https://cloud.example.com/x'));
	}

	// --- knownEditor() / getProofKeys() / refreshKnownEditor() ---

	public function testGetProofKeysReadsCurrentAndOldKey(): void {
		$this->withDiscoveryXml('<wopi-discovery><net-zone/><proof-key oldvalue="x" oldmodulus="T2xk" oldexponent="AQAB" value="y" modulus="Q3Vy" exponent="AQAB"/></wopi-discovery>');

		$keys = $this->service->getProofKeys();

		$this->assertNotNull($keys);
		$this->assertSame('Q3Vy', $keys->modulus);
		$this->assertSame('AQAB', $keys->exponent);
		$this->assertSame('T2xk', $keys->oldModulus);
	}

	public function testGetProofKeysFallsBackToTheCurrentKeyWithoutAnOldOne(): void {
		$this->withDiscoveryXml('<wopi-discovery><proof-key modulus="Q3Vy" exponent="AQAB"/></wopi-discovery>');

		$this->assertSame('Q3Vy', $this->service->getProofKeys()?->oldModulus);
	}

	public function testGetProofKeysIsNullWhenTheEditorDoesNotSign(): void {
		$this->withDiscoveryXml($this->fixture('discovery-onlyoffice.xml'));

		$this->assertNull($this->service->getProofKeys());
	}

	private const string SIGNING = '<wopi-discovery><proof-key modulus="Q3Vy" exponent="AQAB" oldmodulus="T2xk" oldexponent="AQAB"/></wopi-discovery>';
	private const string ROTATED = '<wopi-discovery><proof-key modulus="TmV3" exponent="AQAB" oldmodulus="Q3Vy" oldexponent="AQAB"/></wopi-discovery>';
	private const string KEYLESS = '<wopi-discovery><net-zone/></wopi-discovery>';
	// SIGNING's keys as stored, for the configured editor, for another one and by an earlier version.
	private const string STORED = "http://eo\nQ3Vy|AQAB|T2xk|AQAB";
	private const string STORED_FOR_ANOTHER = "http://other\nQ3Vy|AQAB|T2xk|AQAB";
	private const string STORED_WITHOUT_ADDRESS = 'Q3Vy|AQAB|T2xk|AQAB';

	/** @return array<string, array{string}> */
	public static function spellingsOfTheStoredAddress(): array {
		return ['as it is set' => ['http://eo'], 'with slashes and spaces' => [' http://eo/ ']];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('spellingsOfTheStoredAddress')]
	public function testKeysStoredForTheAddressAreUsedWhileNoDocumentIsStored(string $stored): void {
		$this->mockAppConfig(['wopi_url' => 'http://eo', 'proof_keys' => str_replace('http://eo', $stored, self::STORED)]);

		$this->assertSame('Q3Vy', $this->service->knownEditor()?->proofKeys?->modulus);
	}

	public function testKeysOfAnotherAddressAreNotUsed(): void {
		$this->mockAppConfig(['wopi_url' => 'http://eo', 'proof_keys' => self::STORED_FOR_ANOTHER]);

		$this->assertNull($this->service->knownEditor());

		$this->withDiscoveryXml(self::KEYLESS);
		$editor = $this->service->knownEditor();
		$this->assertNotNull($editor);
		$this->assertNull($editor->proofKeys);
	}

	public function testAStoredAbsenceOfKeysWinsOverAnOlderDocument(): void {
		$this->mockAppConfig(['wopi_url' => 'http://eo', 'proof_keys' => "http://eo\nnone"]);
		$this->withDiscoveryXml(self::SIGNING);

		$editor = $this->service->knownEditor();

		$this->assertNotNull($editor);
		$this->assertNull($editor->proofKeys);
	}

	/** @return array<string, array{string}> */
	public static function unreadableKeyValues(): array {
		return [
			'emptied' => [''],
			'no address' => ['none'],
			'nothing after the address' => ["http://eo\n"],
			'cut off' => ["http://eo\nnon"],
			'two of four values' => ["http://eo\nQ3Vy|AQAB"],
			'an empty value' => ["http://eo\nQ3Vy|AQAB||AQAB"],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('unreadableKeyValues')]
	public function testAnUnreadableValueMeansUnknown(string $value): void {
		$this->mockAppConfig(['wopi_url' => 'http://eo', 'proof_keys' => $value]);

		$this->assertNull($this->service->knownEditor());
	}

	/** @return array<string, array{string, string, ?string}> */
	public static function valuesOfAnEarlierVersion(): array {
		return [
			'keys' => [self::STORED_WITHOUT_ADDRESS, self::SIGNING, 'Q3Vy'],
			'no keys' => ['', self::KEYLESS, null],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('valuesOfAnEarlierVersion')]
	public function testAValueOfAnEarlierVersionLeavesItToTheDocument(string $value, string $document, ?string $modulus): void {
		$this->mockAppConfig(['wopi_url' => 'http://eo', 'proof_keys' => $value]);
		$this->withDiscoveryXml($document);

		$editor = $this->service->knownEditor();

		$this->assertNotNull($editor);
		$this->assertSame($modulus, $editor->proofKeys?->modulus);
	}

	public function testKeysOfAnEarlierVersionWithoutADocumentStillNeedAcceptanceToBeDropped(): void {
		$this->mockAppConfig(['wopi_url' => 'http://eo', 'proof_keys' => self::STORED_WITHOUT_ADDRESS]);
		$this->mockFetchReturns(self::KEYLESS);

		$this->assertNull($this->service->knownEditor());
		$this->assertFalse($this->service->refresh(force: true));
		$this->assertNull($this->service->get());
	}

	/** As after `occ config:app:set`: the keys still stored are another editor's. */
	public function testAnUnsignedEditorAtANewAddressNeedsNoAcceptance(): void {
		$this->mockAppConfig(['wopi_url' => 'http://eo', 'proof_keys' => self::STORED_FOR_ANOTHER]);
		$this->write('discovery', "http://other\n" . self::SIGNING, lazy: true);
		$this->mockFetchReturns(self::KEYLESS);

		$this->assertTrue($this->service->refresh(force: true));
		$this->assertSame("http://eo\nnone", $this->config['proof_keys']);
	}

	/** @return array<string, array{string}> */
	public static function keysLeftBesideAnUnsignedDocument(): array {
		return [
			'of an earlier version' => [self::STORED_WITHOUT_ADDRESS],
			'of another address' => [self::STORED_FOR_ANOTHER],
		];
	}

	/** The stored discovery already says this editor doesn't sign, so there is nothing to accept. */
	#[\PHPUnit\Framework\Attributes\DataProvider('keysLeftBesideAnUnsignedDocument')]
	public function testLeftoverKeysDontKeepAKnownUnsignedEditorFromBeingRead(string $value): void {
		$this->mockAppConfig(['wopi_url' => 'http://eo', 'proof_keys' => $value]);
		$this->withDiscoveryXml(self::KEYLESS);
		$this->mockFetchReturns(self::KEYLESS);

		$this->assertTrue($this->service->refresh(force: true));
		$this->assertSame("http://eo\nnone", $this->config['proof_keys']);
	}

	public function testEveryFetchStoresTheKeysWithTheirAddress(): void {
		$this->fetchesReturn([self::SIGNING]);
		$this->withDiscoveryXml(self::SIGNING);

		$this->request()->refresh(force: true);

		$this->assertSame(self::STORED, $this->config['proof_keys']);
	}

	/** Stored keys are what lets the editor's requests in, and an accepted absence of them. */
	public function testRefreshStoresTheKeysBeforeTheDocument(): void {
		$this->fetchesReturn([self::SIGNING]);

		$this->request()->refresh(force: true);

		$written = array_values(array_intersect($this->writtenKeys, ['proof_keys', 'supported_mimes', 'discovery']));
		$this->assertSame(['proof_keys', 'supported_mimes', 'discovery'], $written);
	}

	/** @return array<string, array{string, bool}> the write not reached, and whether the save counts */
	public static function stoppedSaves(): array {
		return [
			'before the keys' => ['proof_keys', false],
			'before the types' => ['supported_mimes', true],
			'before the document' => ['discovery', true],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('stoppedSaves')]
	public function testAStoppedSaveAcceptingAnUnsignedEditorIsNotReportedAsSuccess(string $stoppedAt, bool $accepted): void {
		$this->fetchesReturn([self::KEYLESS]);
		$this->config['proof_keys'] = self::STORED;
		$this->withDiscoveryXml(self::SIGNING);
		$this->stopBeforeWriting = $stoppedAt;

		try {
			$this->request()->refresh(force: true, acceptUnsigned: true);
			$this->fail('expected the save to stop');
		} catch (\RuntimeException $e) {
			$this->assertSame('stopped', $e->getMessage());
		}

		$this->stopBeforeWriting = null;
		$this->assertSame($accepted ? null : 'Q3Vy', $this->request()->knownEditor()?->proofKeys?->modulus);
		// The background job, which accepts nothing by itself.
		$this->assertSame($accepted, $this->request()->refresh(force: true));
	}

	/** @return array<string, array{string, ?string}> the write not reached, and the keys then used */
	public static function stoppedFirstFetches(): array {
		return [
			'before the keys' => ['proof_keys', null],
			'before the types' => ['supported_mimes', 'TmV3'],
			'before the document' => ['discovery', 'TmV3'],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('stoppedFirstFetches')]
	public function testAStoppedFetchFromANewAddressLeavesItUnknownOrRight(string $stoppedAt, ?string $modulus): void {
		$this->fetchesReturn([self::ROTATED]);
		$this->config['proof_keys'] = self::STORED_FOR_ANOTHER;
		$this->stopBeforeWriting = $stoppedAt;

		try {
			$this->request()->refresh(force: true);
			$this->fail('expected the fetch to stop');
		} catch (\RuntimeException $e) {
			$this->assertSame('stopped', $e->getMessage());
		}

		$this->stopBeforeWriting = null;
		$editor = $this->request()->knownEditor();
		$this->assertSame($modulus, $editor?->proofKeys?->modulus);
		$this->assertSame($modulus !== null, $editor !== null, 'never known without keys');
		$this->assertTrue($this->request()->refresh(force: true));
		$this->assertSame('TmV3', $this->request()->knownEditor()?->proofKeys?->modulus);
	}

	public function testResetCacheEmptiesTheKeysRatherThanDeletingThem(): void {
		$this->mockAppConfig(['wopi_url' => 'http://eo', 'proof_keys' => self::STORED]);

		$this->service->resetCache();

		$this->assertSame('', $this->config['proof_keys'] ?? null);
		$this->assertNull($this->service->knownEditor());
	}

	public function testAnUnsignedEditorSavedWhileItWasDownIsAcceptedOnceItAnswers(): void {
		$this->fetchesReturn([self::KEYLESS]);
		$this->config['proof_keys'] = self::STORED_WITHOUT_ADDRESS;
		// The save of the new address forgets the previous editor, then fails to reach it.
		$this->request()->resetCache();

		$this->assertTrue($this->request()->refresh(force: true));
	}

	/**
	 * Discovery fetches return $bodies in turn, the last one repeating; an exception fails that
	 * fetch. $during runs inside each fetch, as another request would while it's under way.
	 *
	 * @param non-empty-list<string|\Exception> $bodies
	 */
	private function fetchesReturn(array $bodies, ?\Closure $during = null): void {
		$this->config['wopi_url'] = 'http://eo';
		$client = $this->createMock(IClient::class);
		$client->method('get')->willReturnCallback(function () use (&$bodies, $during): IResponse {
			$this->fetches++;
			if ($during !== null) {
				$during();
			}
			$body = count($bodies) > 1 ? array_shift($bodies) : $bodies[0];
			if ($body instanceof \Exception) {
				throw $body;
			}
			$response = $this->createMock(IResponse::class);
			$response->method('getBody')->willReturnCallback(static fn () => self::stream($body));
			return $response;
		});
		$this->clientService->method('newClient')->willReturn($client);
	}

	/** A request on one web server: caches, config, clock and claims shared with the others. */
	private function request(): DiscoveryService {
		return new DiscoveryService(new EditorServerClient($this->clientService, $this->appConfig, $this->createMock(LoggerInterface::class)), $this->cacheFactory, $this->appConfig, $this->logger, $this->windowClaims, new DiscoveryFetchLog($this->appConfig, $this->time, $this->createMock(LoggerInterface::class)), $this->detector());
	}

	/** A save in another process while the old address was being read. */
	private function saveElsewhereDuringTheFetch(string $url): void {
		$this->fetchesReturn([self::SIGNING], function () use ($url): void {
			$this->writtenElsewhere = ['wopi_url' => $url];
		});
	}

	public function testRefreshDiscardsAnAnswerWhenTheAddressChangedWhileFetching(): void {
		$this->saveElsewhereDuringTheFetch('http://new-eo');

		$this->assertFalse($this->request()->refresh(force: true));

		$this->assertSame([], array_values(array_intersect($this->writtenKeys, ['discovery', 'supported_mimes', 'proof_keys'])));
	}

	public function testRefreshKeepsAnAnswerWhenOnlyTheSpellingOfTheAddressChanged(): void {
		$this->saveElsewhereDuringTheFetch(' http://eo/ ');

		$this->assertTrue($this->request()->refresh(force: true));

		$this->assertSame(self::SIGNING, $this->request()->get());
	}

	/** The background job's fetch. */
	private function learnKeys(): void {
		$this->request()->refresh(force: true);
	}

	private function rereadModulus(): ?string {
		return $this->request()->refreshKnownEditor()?->proofKeys?->modulus;
	}

	public function testRefreshPicksUpRotatedKeysAtOncePerPeriod(): void {
		$this->fetchesReturn([self::SIGNING, self::ROTATED]);
		$this->learnKeys();

		$this->assertSame('TmV3', $this->rereadModulus());
		$this->now += 59;
		$this->assertSame('TmV3', $this->rereadModulus());
		$this->assertSame(2, $this->fetches, 'one fetch to learn the keys, one for the refresh');
	}

	public function testRefreshIsAllowedAgainAfterThePeriod(): void {
		$this->fetchesReturn([self::SIGNING]);

		$this->request()->refreshKnownEditor();
		$this->now += 60;
		$this->request()->refreshKnownEditor();

		$this->assertSame(2, $this->fetches);
	}

	public function testRefreshNotClaimedKeepsTheKnownKeysWithoutRereadingDiscovery(): void {
		$this->fetchesReturn([self::SIGNING, self::ROTATED]);
		$this->learnKeys();
		$this->claimTakenElsewhere = true;

		$this->assertSame('Q3Vy', $this->rereadModulus());
		$this->assertSame(1, $this->fetches);
	}

	public function testRefreshStoresTheNewKeysOnlyOnceFetched(): void {
		$seen = [];
		$this->fetchesReturn([self::SIGNING, self::ROTATED], function () use (&$seen): void {
			$seen[] = $this->config['proof_keys'] ?? null;
		});
		$this->learnKeys();

		$this->assertSame('TmV3', $this->rereadModulus());

		$this->assertSame(2, $this->fetches);
		$this->assertSame(self::STORED, $seen[1], 'the known keys are untouched while the fetch runs');
		$this->assertStringStartsWith("http://eo\nTmV3|", (string)$this->config['proof_keys']);
	}

	public function testARequestDuringTheRefreshKeepsTheKnownKeysWithoutFetching(): void {
		$other = 'not asked';
		$this->fetchesReturn([self::SIGNING, self::ROTATED], function () use (&$other): void {
			if ($this->fetches === 2) {
				$other = $this->request()->getProofKeys()?->modulus;
			}
		});
		$this->learnKeys();

		$this->request()->refreshKnownEditor();

		$this->assertSame('Q3Vy', $other, 'the other request keeps the known keys');
		$this->assertSame(2, $this->fetches, 'and does not fetch discovery itself');
	}

	public function testAFailedRefreshKeepsTheKnownKeys(): void {
		$this->fetchesReturn([self::SIGNING, new \Exception('connection refused')]);
		$this->learnKeys();
		$stored = $this->config;
		$this->logger->expects($this->once())->method('log')->with(LogLevel::WARNING);

		$this->assertSame('Q3Vy', $this->rereadModulus());

		// Only the record of fetches for the setup checks changes.
		unset($stored['discovery_fetch'], $this->config['discovery_fetch']);
		$this->assertSame($stored, $this->config, 'the keys are unchanged');
		$this->assertTrue($this->localCache->hasKey('discovery_failed'), 'this server remembers the failure');
	}

	public function testARefreshReadingMalformedDiscoveryKeepsTheKnownKeys(): void {
		$this->fetchesReturn([self::SIGNING, '<wopi-discovery']);
		$this->learnKeys();
		$stored = $this->config;
		$this->logger->expects($this->once())->method('log')->with(LogLevel::WARNING);

		$this->assertSame('Q3Vy', $this->rereadModulus());
		// Only the record of fetches for the setup checks changes.
		unset($stored['discovery_fetch'], $this->config['discovery_fetch']);
		$this->assertSame($stored, $this->config);
	}

	public function testARefreshSkipsTheFetchWhileThisServerRemembersAFailure(): void {
		$this->fetchesReturn([self::SIGNING]);
		$this->learnKeys();
		$this->localCache->set('discovery_failed', true);

		$this->assertSame('Q3Vy', $this->rereadModulus());
		$this->assertSame(1, $this->fetches);
	}

	public function testARefreshFindingAnEditorThatStoppedSigningKeepsTheKeys(): void {
		// Only the admin settings save accepts discovery without keys once they are known.
		$this->fetchesReturn([self::SIGNING, '<wopi-discovery/>']);
		$this->learnKeys();

		$this->assertSame('Q3Vy', $this->rereadModulus());
		$this->assertSame(self::STORED, $this->config['proof_keys']);
	}

	public function testResetCacheForgetsTheKeysOfThePreviousEditor(): void {
		$this->withDiscoveryXml(self::SIGNING);
		$this->assertNotNull($this->service->getProofKeys());

		$this->service->resetCache();

		$this->assertNull($this->service->getProofKeys());
	}
}
