<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Tests\Unit\SetupCheck;

use OCA\Office\Service\DiscoveryFetchLog;
use OCA\Office\Service\DiscoveryFetchProblem;
use OCA\Office\Service\DiscoveryService;
use OCA\Office\Service\WopiProofKeys;
use OCA\Office\SetupCheck\ProofKeySetupCheck;
use OCA\Office\Tests\Unit\Support\AppConfigFake;
use OCA\Office\Tests\Unit\Support\SetupCheckFakes;
use OCP\SetupCheck\SetupResult;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

final class ProofKeySetupCheckTest extends TestCase {
	use AppConfigFake;
	use SetupCheckFakes;

	private DiscoveryService&MockObject $discovery;
	private DiscoveryFetchLog $fetchLog;
	private ProofKeySetupCheck $check;

	protected function setUp(): void {
		$appConfig = $this->fakeAppConfig();
		$this->appConfigValues['wopi_url'] = 'http://eo';
		$this->discovery = $this->createMock(DiscoveryService::class);
		$this->discovery->expects($this->never())->method('refresh');
		$this->discovery->expects($this->never())->method('refreshKnownEditor');
		$this->fetchLog = new DiscoveryFetchLog($appConfig, $this->fakeClock(), $this->createMock(LoggerInterface::class));
		$this->check = new ProofKeySetupCheck($appConfig, $this->discovery, $this->fetchLog, $this->fakeDateTimeFormatter(), $this->fakeL10n());
	}

	private function discoveryWithKeys(bool $keys): void {
		$this->discovery->method('isAvailable')->willReturn(true);
		$this->discovery->method('getProofKeys')->willReturn($keys ? new WopiProofKeys('m', 'e', 'm', 'e') : null);
	}

	public function testPassesWhenTheEditorSigns(): void {
		$this->discoveryWithKeys(true);

		$this->assertSame(SetupResult::SUCCESS, $this->check->run()->getSeverity());
	}

	public function testWarnsWhenNothingChecksWhoCallsTheWopiEndpoints(): void {
		$this->discoveryWithKeys(false);

		$result = $this->check->run();

		$this->assertSame(SetupResult::WARNING, $result->getSeverity());
		$this->assertStringContainsString('no WOPI allowlist is set, so nothing checks', (string)$result->getDescription());
	}

	public function testOnlyInformsWhenTheAllowlistChecksTheCallers(): void {
		$this->discoveryWithKeys(false);
		$this->appConfigValues['wopi_allowlist'] = '10.0.0.5';

		$result = $this->check->run();

		$this->assertSame(SetupResult::INFO, $result->getSeverity());
		$this->assertStringContainsString('only the WOPI allowlist checks', (string)$result->getDescription());
	}

	public function testFailsWhenTheEditorsDiscoveryDroppedItsKeysAndTheOldOnesAreKept(): void {
		$this->discoveryWithKeys(true);
		$this->fetchLog->recordSuccess('http://eo');
		$this->now += 900;
		$this->fetchLog->recordFailure('http://eo', DiscoveryFetchProblem::ProofKeysDropped);

		$result = $this->check->run();

		$this->assertSame(SetupResult::ERROR, $result->getSeverity());
		$this->assertStringStartsWith('At @' . $this->now . ' the editor server\'s discovery had no proof keys any more.', (string)$result->getDescription());
		// Both ways to accept it: occ office:setup prints this check too.
		$this->assertStringEndsWith('or accept discovery without them: save the Nextcloud Office admin settings, or run "occ office:setup --accept-unsigned-discovery".', (string)$result->getDescription());
	}

	public function testPassesAgainOnceDiscoveryWithKeysIsRead(): void {
		$this->discoveryWithKeys(true);
		$this->fetchLog->recordFailure('http://eo', DiscoveryFetchProblem::ProofKeysDropped);
		$this->now += 900;
		$this->fetchLog->recordSuccess('http://eo');

		$this->assertSame(SetupResult::SUCCESS, $this->check->run()->getSeverity());
	}

	public function testFailsWhileNoDiscoveryIsStoredForTheAddress(): void {
		$this->discovery->method('isAvailable')->willReturn(false);

		$result = $this->check->run();

		$this->assertSame(SetupResult::ERROR, $result->getSeverity());
		$this->assertStringContainsString('refuses every request from the editor server', (string)$result->getDescription());
	}

	public function testAnUnreachableEditorIsLeftToTheConnectionCheck(): void {
		$this->discoveryWithKeys(true);
		$this->fetchLog->recordFailure('http://eo', DiscoveryFetchProblem::Unreachable, new \Exception('refused'));

		$this->assertSame(SetupResult::SUCCESS, $this->check->run()->getSeverity());
	}

	public function testHasNothingToCheckWithoutAnEditorServer(): void {
		unset($this->appConfigValues['wopi_url']);
		$this->discoveryWithKeys(false);

		$this->assertSame(SetupResult::SUCCESS, $this->check->run()->getSeverity());
	}
}
