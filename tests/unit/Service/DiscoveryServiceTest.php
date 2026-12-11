<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Tests\Unit\Service;

use OCA\Office\Service\DiscoveryService;
use OCA\Office\Tests\Unit\Support\MemoryCache;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Http\Client\IClient;
use OCP\Http\Client\IClientService;
use OCP\Http\Client\IResponse;
use OCP\IAppConfig;
use OCP\ICacheFactory;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;

final class DiscoveryServiceTest extends TestCase {
	private IClientService&MockObject $clientService;
	private ICacheFactory&MockObject $cacheFactory;
	private IAppConfig&MockObject $appConfig;
	private LoggerInterface&MockObject $logger;
	private MemoryCache $cache;
	private MemoryCache $localCache;
	/** @var array<string, bool> Whether each app config key was last written as lazy. */
	private array $lazyKeys = [];
	private DiscoveryService $service;
	/** @var array<string, string|int> In-memory app config. */
	private array $config = [];
	private int $now = 1793016000;

	protected function setUp(): void {
		$this->clientService = $this->createMock(IClientService::class);
		$this->cacheFactory = $this->createMock(ICacheFactory::class);
		$this->appConfig = $this->createMock(IAppConfig::class);
		$this->appConfig->method('getValueString')->willReturnCallback(
			fn (string $app, string $key, string $default = ''): string => (string)($this->config[$key] ?? $default),
		);
		$this->appConfig->method('getValueInt')->willReturnCallback(
			fn (string $app, string $key, int $default = 0): int => (int)($this->config[$key] ?? $default),
		);
		$this->appConfig->method('setValueString')->willReturnCallback(function (string $app, string $key, string $value, bool $lazy = false): bool {
			$this->config[$key] = $value;
			$this->lazyKeys[$key] = $lazy;
			return true;
		});
		$this->appConfig->method('setValueInt')->willReturnCallback(function (string $app, string $key, int $value): bool {
			$this->config[$key] = $value;
			return true;
		});
		$this->appConfig->method('getValueArray')->willReturnCallback(
			fn (string $app, string $key, array $default = []): array => (array)($this->config[$key] ?? $default),
		);
		$this->appConfig->method('setValueArray')->willReturnCallback(function (string $app, string $key, array $value, bool $lazy = false): bool {
			$this->config[$key] = $value;
			$this->lazyKeys[$key] = $lazy;
			return true;
		});
		$this->appConfig->method('deleteKey')->willReturnCallback(function (string $app, string $key): void {
			unset($this->config[$key]);
		});
		$this->logger = $this->createMock(LoggerInterface::class);
		$this->cache = new MemoryCache();
		$this->localCache = new MemoryCache();

		$time = $this->createMock(ITimeFactory::class);
		$time->method('getTime')->willReturnCallback(fn (): int => $this->now);

		$this->cacheFactory->method('createDistributed')
			->with('office')
			->willReturn($this->cache);
		$this->cacheFactory->method('createLocal')
			->with('office')
			->willReturn($this->localCache);

		$this->service = new DiscoveryService(
			$this->clientService,
			$this->cacheFactory,
			$this->appConfig,
			$this->logger,
			$time,
		);
	}

	private function fixture(string $name): string {
		return (string)file_get_contents(__DIR__ . '/../../fixtures/' . $name);
	}

	/** @param array<string, string> $values */
	private function mockAppConfig(array $values): void {
		$this->config = $values;
	}

	private function withDiscoveryXml(string $xml): void {
		$this->config['discovery'] = $xml;
	}

	private function mockFetchReturns(string $body): IClient&MockObject {
		$response = $this->createMock(IResponse::class);
		$response->method('getBody')->willReturn($body);

		$client = $this->createMock(IClient::class);
		$client->method('get')->willReturn($response);

		$this->clientService->method('newClient')->willReturn($client);
		return $client;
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

	public function testGetNeverFetchesEvenWhenNothingIsStored(): void {
		$this->mockAppConfig(['wopi_url' => 'http://eo']);
		$this->clientService->expects($this->never())->method('newClient');

		$this->assertNull($this->service->get());
	}

	public function testRefreshStoresTheFetchedDocumentAsLazyConfig(): void {
		$this->mockAppConfig(['wopi_url' => 'http://eo']);
		$this->mockFetchReturns('<fresh/>');

		$this->assertTrue($this->service->refresh());
		$this->assertSame('<fresh/>', $this->service->get());
		$this->assertTrue($this->lazyKeys['discovery']);
	}

	public function testRefreshRequestsDiscoveryUrlWithOptions(): void {
		$this->mockAppConfig(['wopi_url' => 'http://eo']);

		$response = $this->createMock(IResponse::class);
		$response->method('getBody')->willReturn('<discovery/>');

		$client = $this->createMock(IClient::class);
		$client->expects($this->once())
			->method('get')
			->with(
				'http://eo/hosting/discovery',
				$this->callback(static function (array $options): bool {
					return $options['timeout'] === 15
						&& $options['connect_timeout'] === 5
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
		$response->method('getBody')->willReturn('<discovery/>');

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
		$this->mockAppConfig(['wopi_url' => 'http://eo', 'discovery' => '<stored/>', 'discovery_url' => 'http://eo']);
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
		$this->assertSame([], $this->service->getSupportedMimeTypes());
	}

	public function testRefreshStoresTheDocumentOfTheNewEditorUrl(): void {
		$this->mockAppConfig(['wopi_url' => 'http://eo', 'discovery' => '<fresh/>', 'discovery_url' => 'http://old-eo']);
		$this->mockFetchReturns('<fresh/>');

		$this->assertTrue($this->service->refresh());
		$this->assertSame('<fresh/>', $this->service->get());
	}

	public function testRefreshDoesNotStoreAnUnparsableAnswer(): void {
		$this->mockAppConfig(['wopi_url' => 'http://eo', 'discovery' => '<stored/>', 'discovery_url' => 'http://eo']);
		$this->mockFetchReturns('<html>proxy error');

		$this->assertFalse(@$this->service->refresh());
		$this->assertSame('<stored/>', $this->service->get());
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
		$this->mockFetchReturns('<fresh/>');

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

	// --- getUrlSrc() ---

	public function testGetUrlSrcRejectsNonAlnumExtension(): void {
		$this->clientService->expects($this->never())->method('newClient');
		$this->assertNull($this->service->getUrlSrc('docx" or "1"="1'));
	}

	public function testGetUrlSrcRejectsExtensionLongerThan20Chars(): void {
		$this->assertNull($this->service->getUrlSrc(str_repeat('a', 21)));
	}

	public function testGetUrlSrcRejectsEmptyExtension(): void {
		$this->assertNull($this->service->getUrlSrc(''));
	}

	public function testGetUrlSrcReturnsUrlsrcForMatchingExtensionAndAction(): void {
		$this->withDiscoveryXml($this->fixture('discovery-onlyoffice.xml'));
		$urlsrc = $this->service->getUrlSrc('docx', 'edit');
		$this->assertStringContainsString('hosting/wopi/word/edit', (string)$urlsrc);
	}

	public function testGetUrlSrcDefaultsToEditAction(): void {
		$this->withDiscoveryXml($this->fixture('discovery-onlyoffice.xml'));
		$urlsrc = $this->service->getUrlSrc('docx');
		$this->assertStringContainsString('hosting/wopi/word/edit', (string)$urlsrc);
	}

	public function testGetUrlSrcFindsViewAction(): void {
		$this->withDiscoveryXml($this->fixture('discovery-onlyoffice.xml'));
		$urlsrc = $this->service->getUrlSrc('docx', 'view');
		$this->assertStringContainsString('hosting/wopi/word/view', (string)$urlsrc);
	}

	public function testGetUrlSrcReturnsNullWhenActionNotFoundForExtension(): void {
		$this->withDiscoveryXml($this->fixture('discovery-onlyoffice.xml'));
		// pdf only has a "view" action in the fixture, not "edit".
		$this->assertNull($this->service->getUrlSrc('pdf', 'edit'));
	}

	public function testGetUrlSrcReturnsNullWhenExtensionNotInDiscovery(): void {
		$this->withDiscoveryXml($this->fixture('discovery-onlyoffice.xml'));
		$this->assertNull($this->service->getUrlSrc('odt', 'edit'));
	}

	public function testGetUrlSrcReturnsNullBeforeTheFirstFetch(): void {
		$this->mockAppConfig(['wopi_url' => 'http://eo']);
		$this->clientService->expects($this->never())->method('newClient');

		$this->assertNull($this->service->getUrlSrc('docx'));
	}

	public function testGetUrlSrcReturnsNullAndLogsOnMalformedXml(): void {
		$this->withDiscoveryXml('<not valid xml');
		$this->logger->expects($this->once())->method('error');
		$this->assertNull(@$this->service->getUrlSrc('docx'));
	}

	// --- getSupportedMimeTypes() ---

	/** @return list<string> */
	private function mimesAfterFetching(string $xml): array {
		$this->config['wopi_url'] = 'http://eo';
		$this->mockFetchReturns($xml);
		$this->assertTrue($this->service->refresh());
		return $this->service->getSupportedMimeTypes();
	}

	public function testGetSupportedMimeTypesReturnsEmptyArrayForOnlyOfficeStyleDiscovery(): void {
		// KNOWN BUG (documented, not fixed): the mimetypes assume app
		// name === MIME type (Collabora-style). OnlyOffice/Euro-Office discovery
		// names apps "Word"/"Excel"/etc, so this always returns [] against it.
		$this->assertSame([], $this->mimesAfterFetching($this->fixture('discovery-onlyoffice.xml')));
	}

	public function testGetSupportedMimeTypesReturnsMimeTypesForCollaboraStyleDiscovery(): void {
		$mimes = $this->mimesAfterFetching($this->fixture('discovery-collabora.xml'));

		$this->assertContains('application/vnd.openxmlformats-officedocument.wordprocessingml.document', $mimes);
		$this->assertContains('application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', $mimes);
	}

	public function testGetSupportedMimeTypesDeduplicatesRepeatedMimeTypes(): void {
		// discovery-collabora.xml lists a MIME type on more than one <app>.
		$mimes = $this->mimesAfterFetching($this->fixture('discovery-collabora.xml'));

		$this->assertSame(array_values(array_unique($mimes)), $mimes);
	}

	public function testGetSupportedMimeTypesNeverFetches(): void {
		// Runs while rendering every Files page.
		$this->mockAppConfig(['wopi_url' => 'http://eo']);
		$this->clientService->expects($this->never())->method('newClient');

		$this->assertSame([], $this->service->getSupportedMimeTypes());
	}

	public function testGetSupportedMimeTypesAreStoredNextToTheDocument(): void {
		// Every node reads document and mimetypes from app config, never a list parsed
		// from an older document; the list is small enough to load with every request.
		$this->config['wopi_url'] = 'http://eo';
		$first = $this->createMock(IResponse::class);
		$first->method('getBody')->willReturn($this->fixture('discovery-collabora.xml'));
		$second = $this->createMock(IResponse::class);
		$second->method('getBody')->willReturn('<wopi-discovery><net-zone><app name="text/plain"/></net-zone></wopi-discovery>');
		$client = $this->createMock(IClient::class);
		$client->method('get')->willReturnOnConsecutiveCalls($first, $second);
		$this->clientService->method('newClient')->willReturn($client);

		$this->service->refresh();
		$this->assertNotSame([], $this->service->getSupportedMimeTypes());
		$this->assertFalse($this->lazyKeys['supported_mimes']);

		$this->service->refresh();
		$this->assertSame(['text/plain'], $this->service->getSupportedMimeTypes());

		$this->service->resetCache();
		$this->assertSame([], $this->service->getSupportedMimeTypes());
	}

	// --- buildEditorUrl() ---

	public function testBuildEditorUrlStripsPlaceholdersAndAppendsWopiSrcAndToken(): void {
		$this->mockAppConfig([]);

		$url = $this->service->buildEditorUrl(
			'http://eo/hosting/wopi/word/edit?<rs=DC_LLCC&>',
			'http://nc.local/index.php/apps/office/wopi/files/82',
			'tok123',
		);

		$this->assertSame(
			'http://eo/hosting/wopi/word/edit?wopisrc=' . urlencode('http://nc.local/index.php/apps/office/wopi/files/82') . '&access_token=tok123',
			$url,
		);
	}

	public function testBuildEditorUrlUsesAmpersandSeparatorWhenQueryStringRemains(): void {
		$this->mockAppConfig([]);

		$url = $this->service->buildEditorUrl(
			'http://eo/x?foo=bar&<rs=DC_LLCC&>',
			'http://nc.local/wopi',
			'tok',
		);

		$this->assertStringStartsWith('http://eo/x?foo=bar&wopisrc=', $url);
	}

	public function testBuildEditorUrlStripsMultiplePlaceholders(): void {
		$this->mockAppConfig([]);

		$url = $this->service->buildEditorUrl(
			'http://eo/hosting/wopi/word/edit?<rs=DC_LLCC&><dchat=DISABLE_CHAT&>',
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
			'http://eo/hosting/wopi/word/edit?<rs=DC_LLCC&>',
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
			'http://other-host/hosting/wopi/word/edit?<rs=DC_LLCC&>',
			'http://nc.local/wopi',
			'tok',
		);

		$this->assertStringStartsWith('http://other-host/hosting/wopi/word/edit?wopisrc=', $url);
	}

	public function testBuildEditorUrlIsNoOpWhenPublicWopiUrlNotConfigured(): void {
		$this->mockAppConfig(['wopi_url' => 'http://eo']);

		$url = $this->service->buildEditorUrl(
			'http://eo/hosting/wopi/word/edit?<rs=DC_LLCC&>',
			'http://nc.local/wopi',
			'tok',
		);

		$this->assertStringStartsWith('http://eo/hosting/wopi/word/edit?wopisrc=', $url);
	}

	public function testBuildEditorUrlSwapsWopiSrcOriginToCallbackUrl(): void {
		$this->mockAppConfig(['callback_url' => 'http://nc-internal:8080']);

		$url = $this->service->buildEditorUrl(
			'http://eo/hosting/wopi/word/edit?<rs=DC_LLCC&>',
			'https://nc.public.example.com:443/index.php/apps/office/wopi/files/82',
			'tok',
		);

		$expectedWopiSrc = 'http://nc-internal:8080/index.php/apps/office/wopi/files/82';
		$this->assertStringContainsString('wopisrc=' . urlencode($expectedWopiSrc), $url);
	}

	public function testBuildEditorUrlSwapsWopiSrcWithHttpsPortAndNoPath(): void {
		$this->mockAppConfig(['callback_url' => 'http://nc-internal:8080']);

		$url = $this->service->buildEditorUrl(
			'http://eo/hosting/wopi/word/edit?<rs=DC_LLCC&>',
			'https://nc.public.example.com:8443',
			'tok',
		);

		$this->assertStringContainsString('wopisrc=' . urlencode('http://nc-internal:8080'), $url);
	}

	public function testBuildEditorUrlLeavesWopiSrcUnchangedWhenUnparsable(): void {
		$this->mockAppConfig(['callback_url' => 'http://nc-internal:8080']);

		$url = $this->service->buildEditorUrl(
			'http://eo/hosting/wopi/word/edit?<rs=DC_LLCC&>',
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
			'http://eo/hosting/wopi/word/edit?<rs=DC_LLCC&>',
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
			'http://eo/hosting/wopi/word/edit',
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

	// --- getProofKeys() / refreshProofKeys() ---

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

	public function testKnownKeysAreReusedWithoutRereadingDiscoveryForAnHour(): void {
		$this->withDiscoveryXml(self::SIGNING);
		$this->service->getProofKeys();
		$this->withDiscoveryXml(self::ROTATED);

		$this->now += 3599;
		$this->assertSame('Q3Vy', $this->service->getProofKeys()?->modulus);

		$this->now += 1;
		$this->assertSame('TmV3', $this->service->getProofKeys()?->modulus);
	}

	public function testLastKnownKeysStayInForceWhileNoDocumentIsStored(): void {
		$this->withDiscoveryXml(self::SIGNING);
		$this->service->getProofKeys();
		unset($this->config['discovery']);

		$this->now += 7200;

		$this->assertSame('Q3Vy', $this->service->getProofKeys()?->modulus);
	}

	public function testAnEditorThatStopsSigningIsSeenAfterTheNextCheck(): void {
		$this->withDiscoveryXml(self::SIGNING);
		$this->service->getProofKeys();
		$this->withDiscoveryXml('<wopi-discovery/>');

		$this->now += 3600;

		$this->assertNull($this->service->getProofKeys());
	}

	public function testRefreshPicksUpRotatedKeysAtOncePerPeriod(): void {
		$this->mockAppConfig(['wopi_url' => 'http://eo', 'discovery' => self::SIGNING]);
		$this->service->getProofKeys();
		$this->mockFetchReturns(self::ROTATED)->expects($this->once())->method('get');

		$this->assertSame('TmV3', $this->service->refreshProofKeys()?->modulus);
		$this->now += 60;
		$this->service->refreshProofKeys();
	}

	public function testRefreshIsAllowedAgainAfterThePeriod(): void {
		$this->mockAppConfig(['wopi_url' => 'http://eo', 'discovery' => self::SIGNING]);
		$this->mockFetchReturns(self::SIGNING)->expects($this->exactly(2))->method('get');

		$this->service->refreshProofKeys();
		$this->now += 300;
		$this->service->refreshProofKeys();
	}

	public function testResetCacheForgetsTheKeysOfThePreviousEditor(): void {
		$this->withDiscoveryXml(self::SIGNING);
		$this->service->getProofKeys();

		$this->service->resetCache();

		$this->assertNull($this->service->getProofKeys());
	}
}
