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
use OCA\Office\Db\WopiMapper;
use OCA\Office\Exception\ExpiredTokenException;
use OCA\Office\Exception\UnknownEditorException;
use OCA\Office\Exception\UnknownTokenException;
use OCA\Office\Exception\WopiProofException;
use OCA\Office\Http\AccessTokenReader;
use OCA\Office\Middleware\WopiProofMiddleware;
use OCA\Office\Service\DiscoveryService;
use OCA\Office\Service\LogThrottle;
use OCA\Office\Service\WopiProofKeys;
use OCA\Office\Service\WopiProofOutcome;
use OCA\Office\Service\WopiProofVerifier;
use OCA\Office\Service\WopiRequestProof;
use OCA\Office\Service\WopiTokenLookup;
use OCA\Office\Tests\Unit\Support\MemoryCache;
use OCP\AppFramework\Http;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IRequest;
use OCP\IURLGenerator;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Runs the real verifier against a request signed by Euro-Office's own proof code
 * (tests/fixtures/wopi-proof-euro-office.json). The editor called Nextcloud at
 * http://nextcloud-internal:8080 (callback_url) while Nextcloud's own absolute URL is
 * https://cloud.example.com.
 */
final class WopiProofMiddlewareTest extends TestCase {
	private const string NC_BASE = 'https://cloud.example.com';
	private const string CALLBACK_BASE = 'http://nextcloud-internal:8080';

	/** @var array<string, mixed> */
	private array $fixture;
	/** @var array<string, string> */
	private array $headers = [];
	/** @var array<string, string> */
	private array $params = [];
	private string $requestUri;
	private ?WopiProofKeys $keys;
	// Whether discovery is stored for the configured editor server.
	private bool $known = true;
	private int $now = 1793016000 + 60;
	private DiscoveryService&MockObject $discoveryService;
	private WopiMapper&MockObject $wopiMapper;
	/** @var 'valid'|'unknown'|'expired' */
	private string $token = 'valid';
	private LoggerInterface&MockObject $logger;
	private WopiProofMiddleware $middleware;
	private WopiRequestProof $requestProof;

	protected function setUp(): void {
		$this->fixture = json_decode((string)file_get_contents(__DIR__ . '/../../fixtures/wopi-proof-euro-office.json'), true);
		$d = $this->fixture['discovery'];
		$this->keys = new WopiProofKeys($d['modulus'], $d['exponent'], $d['oldmodulus'], $d['oldexponent']);
		$this->headers = [
			'X-WOPI-Proof' => $this->fixture['proofCurrentKey'],
			'X-WOPI-ProofOld' => $this->fixture['proofOldKey'],
			'X-WOPI-TimeStamp' => $this->fixture['timestamp'],
		];

		$this->requestUri = substr($this->fixture['url'], strlen(self::CALLBACK_BASE));
		$request = $this->createMock(IRequest::class);
		$request->method('getHeader')->willReturnCallback(fn (string $name): string => $this->headers[$name] ?? '');
		$request->method('getRequestUri')->willReturnCallback(fn (): string => $this->requestUri);
		$this->params = ['access_token' => $this->fixture['accessToken'], 'fileId' => '82'];
		$request->method('getParam')->willReturnCallback(fn (string $name, mixed $default = null): mixed => $this->params[$name] ?? $default);

		$this->discoveryService = $this->createMock(DiscoveryService::class);
		$this->discoveryService->method('getProofKeys')->willReturnCallback(fn (): ?WopiProofKeys => $this->keys);
		$this->discoveryService->method('isAvailable')->willReturnCallback(fn (): bool => $this->known);
		$this->discoveryService->method('editorReachableUrl')->willReturnCallback(
			static fn (string $url): string => str_replace(self::NC_BASE, self::CALLBACK_BASE, $url),
		);

		$urlGenerator = $this->createMock(IURLGenerator::class);
		$urlGenerator->method('getAbsoluteURL')->willReturnCallback(static fn (string $url): string => self::NC_BASE . $url);

		$time = $this->createMock(ITimeFactory::class);
		$time->method('getTime')->willReturnCallback(fn (): int => $this->now);

		$this->wopiMapper = $this->createMock(WopiMapper::class);
		$this->wopiMapper->method('getWopiForToken')->willReturnCallback(fn (string $token): Wopi => match ($token === '' ? 'unknown' : $this->token) {
			'valid' => new Wopi(),
			'unknown' => throw new UnknownTokenException('Could not find token.'),
			'expired' => throw new ExpiredTokenException('Provided token is expired.'),
		});

		$this->logger = $this->createMock(LoggerInterface::class);
		$this->middleware = new WopiProofMiddleware($request, $this->discoveryService, new WopiProofVerifier($time), $urlGenerator, $this->logger, new LogThrottle($this->throttleCache()), new AccessTokenReader($request), new WopiTokenLookup(new AccessTokenReader($request), $this->wopiMapper), $this->requestProof = new WopiRequestProof());
	}

	private function wopiController(): WopiController {
		return $this->createMock(WopiController::class);
	}

	public function testAcceptsTheEditorsSignatureOverTheUrlItCalled(): void {
		$this->middleware->beforeController($this->wopiController(), 'getFile');

		$this->assertSame(WopiProofOutcome::Verified, $this->requestProof->outcome());
	}

	/**
	 * tests/fixtures/wopi-proof-euro-office-header.json: a request signed by Euro-Office's
	 * prepareWopiRequest (DocService/sources/wopiUtils.js) given access_header
	 * "X-Office-Access-Token: <token>" and throwaway RSA keys, so the URL it called carries
	 * no access_token and the token travels in the header.
	 */
	private function useHeaderModeFixture(): void {
		$this->fixture = json_decode((string)file_get_contents(__DIR__ . '/../../fixtures/wopi-proof-euro-office-header.json'), true);
		$d = $this->fixture['discovery'];
		$this->keys = new WopiProofKeys($d['modulus'], $d['exponent'], $d['oldmodulus'], $d['oldexponent']);
		$this->headers = [
			'X-Office-Access-Token' => $this->fixture['accessToken'],
			'X-WOPI-Proof' => $this->fixture['proofCurrentKey'],
			'X-WOPI-ProofOld' => $this->fixture['proofOldKey'],
			'X-WOPI-TimeStamp' => $this->fixture['timestamp'],
		];
		$this->params = ['fileId' => '82'];
		$this->requestUri = substr($this->fixture['url'], strlen(self::CALLBACK_BASE));
		// .NET ticks to Unix seconds, one minute after signing.
		$this->now = intdiv((int)$this->fixture['timestamp'], 10_000_000) - 62135596800 + 60;
	}

	public function testAcceptsTheEditorsSignatureOverAUrlWithoutTheToken(): void {
		$this->useHeaderModeFixture();

		$this->middleware->beforeController($this->wopiController(), 'getFile');
		$this->addToAssertionCount(1);
	}

	public function testPicksUpKeysTheEditorRegeneratedForATokenSentAsHeader(): void {
		$this->useHeaderModeFixture();
		$d = $this->fixture['discovery'];
		$current = $this->keys;
		$this->keys = new WopiProofKeys($d['oldmodulus'], $d['oldexponent'], $d['oldmodulus'], $d['oldexponent']);
		$this->headers['X-WOPI-ProofOld'] = '';
		$this->discoveryService->expects($this->once())->method('refreshProofKeys')->willReturn($current);

		$this->middleware->beforeController($this->wopiController(), 'getFile');

		$this->assertSame(WopiProofOutcome::Verified, $this->requestProof->outcome(), 'signed with the keys read again');
	}

	public function testRejectsAHeaderModeProofWithAnotherHeaderToken(): void {
		$this->useHeaderModeFixture();
		$this->headers['X-Office-Access-Token'] = 'another-token';

		$this->expectException(WopiProofException::class);
		$this->middleware->beforeController($this->wopiController(), 'getFile');
	}

	public function testLeavesAHeaderModeRequestWithoutTheTokenToTheGate(): void {
		$this->useHeaderModeFixture();
		unset($this->headers['X-Office-Access-Token']);

		$this->assertLeftToTheGate();
	}

	public function testRejectsAHeaderModeProofReplayedWithTheTokenInTheUrl(): void {
		$this->useHeaderModeFixture();
		$this->requestUri .= '?access_token=' . $this->fixture['accessToken'];
		$this->params['access_token'] = $this->fixture['accessToken'];

		$this->expectException(WopiProofException::class);
		$this->middleware->beforeController($this->wopiController(), 'getFile');
	}

	public function testLeavesARequestWithoutAnyTokenToTheGate(): void {
		unset($this->params['access_token']);

		$this->assertLeftToTheGate();
	}

	public function testRejectsAForgedProof(): void {
		$this->headers['X-WOPI-Proof'] = $this->fixture['proofOtherKey'];
		$this->headers['X-WOPI-ProofOld'] = $this->fixture['proofOtherKey'];

		$this->expectException(WopiProofException::class);
		$this->middleware->beforeController($this->wopiController(), 'getFile');
	}

	public function testRejectsAnUnsignedRequestWhenTheEditorPublishesKeys(): void {
		$this->headers = ['X-WOPI-TimeStamp' => $this->fixture['timestamp']];

		$this->expectException(WopiProofException::class);
		$this->middleware->beforeController($this->wopiController(), 'getFile');
	}

	/**
	 * A replay stays a replay when the editor has rotated to the key that signed it: the key
	 * refresh must never get to accept a stale request.
	 */
	public function testRejectsAReplayedRequestSignedWithAKeyTheEditorRotatedTo(): void {
		$d = $this->fixture['discovery'];
		$signedWith = $this->keys;
		$this->keys = new WopiProofKeys($d['oldmodulus'], $d['oldexponent'], $d['oldmodulus'], $d['oldexponent']);
		$this->headers['X-WOPI-ProofOld'] = '';
		$this->discoveryService->method('refreshProofKeys')->willReturn($signedWith);
		$this->now = 1793016000 + 25 * 60;

		$this->expectException(WopiProofException::class);
		$this->middleware->beforeController($this->wopiController(), 'getFile');
	}

	public function testRejectsAReplayedRequestAfterTwentyMinutes(): void {
		// The genuine signed request, replayed 25 minutes later.
		$this->now = 1793016000 + 25 * 60;

		$this->expectException(WopiProofException::class);
		$this->middleware->beforeController($this->wopiController(), 'getFile');
	}

	public function testLetsRequestsThroughWhenTheEditorDoesNotSign(): void {
		$this->keys = null;
		$this->headers = [];
		$this->discoveryService->expects($this->never())->method('refreshProofKeys');

		$this->middleware->beforeController($this->wopiController(), 'getFile');

		$this->assertSame(WopiProofOutcome::NoKeys, $this->requestProof->outcome());
	}

	public function testRefreshesDiscoveryWhenAProofArrivesWithoutACachedKey(): void {
		$keys = $this->keys;
		$this->keys = null;
		$this->discoveryService->expects($this->once())->method('refreshProofKeys')->willReturn($keys);

		$this->middleware->beforeController($this->wopiController(), 'getFile');
	}

	public function testIgnoresOtherControllers(): void {
		$this->headers = [];
		$this->discoveryService->expects($this->never())->method('getProofKeys');

		$this->middleware->beforeController($this->createMock(SettingsController::class), 'getAdmin');

		$this->assertNull($this->requestProof->outcome());
	}

	public function testRejectionIs500AsTheSpecAsksWithoutTheTokenInTheContext(): void {
		$this->logger->expects($this->once())->method('warning')->with(
			$this->anything(),
			$this->callback(fn (array $context): bool => !str_contains(json_encode($context), $this->fixture['accessToken'])),
		);

		$response = $this->middleware->afterException($this->wopiController(), 'getFile', new WopiProofException('Invalid X-WOPI-Proof'));

		$this->assertSame(Http::STATUS_INTERNAL_SERVER_ERROR, $response->getStatus());
	}

	public function testARejectionLogsTheFileIdAsANumber(): void {
		$this->params['fileId'] = "82\nforged log line";
		$this->logger->expects($this->once())->method('warning')
			->with($this->anything(), $this->callback(static fn (array $context): bool => $context['fileId'] === 82));

		$this->middleware->afterException($this->wopiController(), 'getFile', new WopiProofException('Invalid X-WOPI-Proof'));
	}

	public function testRepeatedRejectionsAreNotEachAWarning(): void {
		// Core adds the request URL, access token included, to every log line.
		$this->logger->expects($this->once())->method('warning');
		$this->logger->expects($this->exactly(2))->method('debug');

		for ($i = 0; $i < 3; $i++) {
			$this->middleware->afterException($this->wopiController(), 'getFile', new WopiProofException('Invalid X-WOPI-Proof'));
		}
	}

	public function testPicksUpKeysTheEditorRegenerated(): void {
		// Cached keys from before the editor's container was recreated with a new key.
		$d = $this->fixture['discovery'];
		$current = $this->keys;
		$this->keys = new WopiProofKeys($d['oldmodulus'], $d['oldexponent'], $d['oldmodulus'], $d['oldexponent']);
		$this->headers['X-WOPI-ProofOld'] = '';
		$this->discoveryService->expects($this->once())->method('refreshProofKeys')->willReturn($current);

		$this->middleware->beforeController($this->wopiController(), 'getFile');

		$this->assertSame(WopiProofOutcome::Verified, $this->requestProof->outcome(), 'signed with the keys read again');
	}

	public function testRefreshThatFindsTheSameKeysStillRejects(): void {
		$this->headers['X-WOPI-Proof'] = $this->fixture['proofOtherKey'];
		$this->headers['X-WOPI-ProofOld'] = '';
		$keys = $this->keys;
		$this->discoveryService->method('refreshProofKeys')->willReturn($keys);

		$this->expectException(WopiProofException::class);
		$this->middleware->beforeController($this->wopiController(), 'getFile');
	}

	public function testACorrectlySignedRequestDoesNotLookUpTheToken(): void {
		$this->wopiMapper->expects($this->never())->method('getWopiForToken');

		$this->middleware->beforeController($this->wopiController(), 'getFile');
	}

	/** @return array<string, array{string}> */
	public static function invalidTokens(): array {
		return [
			'unknown token' => ['unknown'],
			'expired token' => ['expired'],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('invalidTokens')]
	public function testLeavesAFailedProofWithAnInvalidTokenToTheGateWithoutRereadingTheKeys(string $token): void {
		$this->token = $token;
		$this->headers['X-WOPI-Proof'] = $this->fixture['proofOtherKey'];
		$this->headers['X-WOPI-ProofOld'] = $this->fixture['proofOtherKey'];
		$this->discoveryService->expects($this->never())->method('refreshProofKeys');

		$this->assertLeftToTheGate();
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('invalidTokens')]
	public function testAProofWithoutKnownKeysAndAnInvalidTokenDoesNotRereadTheKeys(string $token): void {
		$this->token = $token;
		$this->keys = null;
		$this->discoveryService->expects($this->never())->method('refreshProofKeys');

		// Let through to the controller, which refuses the token.
		$this->middleware->beforeController($this->wopiController(), 'getFile');

		$this->assertSame(WopiProofOutcome::NoKeys, $this->requestProof->outcome());
	}

	/**
	 * The editor's new key signs, and the same signature arrives as both the current and the
	 * old proof; discovery then publishes the new key as both current and old.
	 */
	private function keyChangedWithOneSignature(): WopiProofKeys {
		$d = $this->fixture['discovery'];
		$this->keys = new WopiProofKeys($d['oldmodulus'], $d['oldexponent'], $d['oldmodulus'], $d['oldexponent']);
		$this->headers['X-WOPI-ProofOld'] = $this->fixture['proofCurrentKey'];

		return new WopiProofKeys($d['modulus'], $d['exponent'], $d['modulus'], $d['exponent']);
	}

	public function testAcceptsAKeyChangeSignedOnceAfterOneRereadWithAValidToken(): void {
		$published = $this->keyChangedWithOneSignature();
		$this->discoveryService->expects($this->once())->method('refreshProofKeys')->willReturn($published);

		$this->middleware->beforeController($this->wopiController(), 'getFile');
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('invalidTokens')]
	public function testLeavesAKeyChangeSignedOnceWithAnInvalidTokenToTheGateWithoutRereading(string $token): void {
		$this->token = $token;
		$this->keyChangedWithOneSignature();
		$this->discoveryService->expects($this->never())->method('refreshProofKeys');

		$this->assertLeftToTheGate();
	}

	/**
	 * The proof check doesn't refuse the request; the gate answers it (401 for a missing,
	 * unknown or expired token).
	 */
	private function assertLeftToTheGate(): void {
		try {
			$this->middleware->beforeController($this->wopiController(), 'getFile');
		} catch (WopiProofException $e) {
			$this->fail('Refused for its proof: ' . $e->getMessage());
		}
		$this->assertSame(WopiProofOutcome::Unverified, $this->requestProof->outcome());
	}

	/** @return array<string, array{callable(self): void}> */
	public static function refusals(): array {
		return [
			'unsigned' => [static function (self $test): void {
				$test->headers = ['X-WOPI-TimeStamp' => $test->fixture['timestamp']];
			}],
			'forged' => [static function (self $test): void {
				$test->headers['X-WOPI-Proof'] = $test->fixture['proofOtherKey'];
				$test->headers['X-WOPI-ProofOld'] = $test->fixture['proofOtherKey'];
			}],
			'replayed' => [static function (self $test): void {
				$test->now = 1793016000 + 25 * 60;
			}],
		];
	}

	/** @param callable(self): void $arrange */
	#[\PHPUnit\Framework\Attributes\DataProvider('refusals')]
	public function testARefusalWithALiveTokenIsRecordedAsRefused(callable $arrange): void {
		$arrange($this);
		$this->discoveryService->method('refreshProofKeys')->willReturn($this->keys);

		try {
			$this->middleware->beforeController($this->wopiController(), 'getFile');
			$this->fail('not refused');
		} catch (WopiProofException) {
		}

		$this->assertSame(WopiProofOutcome::Refused, $this->requestProof->outcome());
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('invalidTokens')]
	public function testLeavesAStaleProofWithAnInvalidTokenToTheGate(string $token): void {
		$this->token = $token;
		$this->now = 1793016000 + 25 * 60;

		$this->assertLeftToTheGate();
	}

	public function testOtherExceptionsPassThrough(): void {
		$this->expectException(\RuntimeException::class);
		$this->middleware->afterException($this->wopiController(), 'getFile', new \RuntimeException('boom'));
	}

	private function throttleCache(): \OCP\ICacheFactory {
		$factory = $this->createMock(\OCP\ICacheFactory::class);
		$factory->method('createLocal')->willReturn(new MemoryCache());

		return $factory;
	}

	private function assertRefusedForAnUnknownEditor(): void {
		try {
			$this->middleware->beforeController($this->wopiController(), 'getFile');
			$this->fail('the request was let through');
		} catch (UnknownEditorException) {
			$this->assertSame(WopiProofOutcome::Refused, $this->requestProof->outcome());
		}
	}

	public function testRefusesASignedRequestWhileNoDiscoveryIsStoredWhateverKeysAreLeft(): void {
		$this->known = false;

		$this->assertRefusedForAnUnknownEditor();
	}

	public function testRefusesAnUnsignedRequestWhileNoDiscoveryIsStored(): void {
		$this->known = false;
		$this->keys = null;
		$this->headers = [];

		$this->assertRefusedForAnUnknownEditor();
	}

	public function testLeavesAnUnknownTokenToTheGateWhileNoDiscoveryIsStored(): void {
		$this->known = false;
		$this->token = 'unknown';
		$this->discoveryService->expects($this->never())->method('refreshProofKeys');

		$this->assertLeftToTheGate();
	}

	public function testReadsDiscoveryForATokenOfThisServerAndThenChecksTheProof(): void {
		$this->known = false;
		$this->discoveryService->expects($this->once())->method('refreshProofKeys')->willReturnCallback(function (): ?WopiProofKeys {
			$this->known = true;
			return $this->keys;
		});

		$this->middleware->beforeController($this->wopiController(), 'getFile');

		$this->assertSame(WopiProofOutcome::Verified, $this->requestProof->outcome());
	}

	public function testAnswers503ForAnUnknownEditorAndLogsItApartFromABadProof(): void {
		$this->logger->expects($this->exactly(2))->method('warning');

		$proof = $this->middleware->afterException($this->wopiController(), 'getFile', new WopiProofException('Invalid X-WOPI-Proof'));
		$unknown = $this->middleware->afterException($this->wopiController(), 'getFile', new UnknownEditorException());

		$this->assertSame(500, $proof->getStatus());
		$this->assertSame(503, $unknown->getStatus());
	}
}
