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
use OCA\Office\SetupCheck\EditorConnectionSetupCheck;
use OCA\Office\Tests\Unit\Support\AppConfigFake;
use OCA\Office\Tests\Unit\Support\SetupCheckFakes;
use OCP\SetupCheck\SetupResult;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

final class EditorConnectionSetupCheckTest extends TestCase {
	use AppConfigFake;
	use SetupCheckFakes;

	private DiscoveryService&MockObject $discovery;
	private DiscoveryFetchLog $fetchLog;
	private EditorConnectionSetupCheck $check;

	protected function setUp(): void {
		$appConfig = $this->fakeAppConfig();
		$this->appConfigValues['wopi_url'] = 'http://eo/';
		$this->discovery = $this->createMock(DiscoveryService::class);
		// The check never fetches.
		$this->discovery->expects($this->never())->method('refresh');
		$this->fetchLog = new DiscoveryFetchLog($appConfig, $this->fakeClock(), $this->createMock(LoggerInterface::class));
		$this->check = new EditorConnectionSetupCheck($appConfig, $this->discovery, $this->fetchLog, $this->fakeClock(), $this->fakeDateTimeFormatter(), $this->fakeL10n());
	}

	private function storedDiscovery(bool $stored): void {
		$this->discovery->method('isAvailable')->willReturn($stored);
	}

	/**
	 * The overview lists every result but success, and office is enabled by default: an install
	 * that never set up an editor isn't told about it there. occ office:check says so instead.
	 */
	public function testPassesSilentlyWhenNoEditorServerIsSetUp(): void {
		unset($this->appConfigValues['wopi_url']);

		$result = $this->check->run();

		$this->assertSame(SetupResult::SUCCESS, $result->getSeverity());
		$this->assertNull($result->getDescription());
	}

	public function testPassesWithARecentFetchAndSaysWhen(): void {
		$this->storedDiscovery(true);
		$this->fetchLog->recordSuccess('http://eo');
		$this->now += 900;

		$result = $this->check->run();

		$this->assertSame(SetupResult::SUCCESS, $result->getSeverity());
		$this->assertSame('Discovery read from http://eo at @' . ($this->now - 900) . '.', $result->getDescription());
	}

	public function testFailsWhenTheLastFetchGotNoAnswerAndNamesTheReasonAndTheCopyInUse(): void {
		$this->storedDiscovery(true);
		$this->fetchLog->recordSuccess('http://eo');
		$this->now += 900;
		$this->fetchLog->recordFailure('http://eo', DiscoveryFetchProblem::Unreachable, new \Exception('cURL error 7: Failed to connect to eo port 80'));

		$result = $this->check->run();

		$this->assertSame(SetupResult::ERROR, $result->getSeverity());
		$this->assertSame(
			'Nextcloud could not read the editor server\'s discovery from http://eo/hosting/discovery at @' . $this->now . ': there was no usable answer (cURL error 7).'
			. ' Nextcloud Office keeps using the copy read at @' . ($this->now - 900) . '. The Nextcloud log has the details. Run "occ office:check" to try again now.',
			$result->getDescription(),
		);
	}

	public function testDoesNotRepeatCredentialsInTheEditorUrl(): void {
		// occ config:app:set skips the admin settings' refusal of them.
		$this->appConfigValues['wopi_url'] = 'http://admin:s3cret@eo';
		$this->storedDiscovery(false);
		$this->fetchLog->recordFailure('http://admin:s3cret@eo', DiscoveryFetchProblem::Unreachable, new \Exception('refused'));

		$description = (string)$this->check->run()->getDescription();

		$this->assertStringNotContainsString('s3cret', $description);
		$this->assertStringContainsString('from http://eo/hosting/discovery at', $description);
	}

	public function testFailsWhenTheAnswerWasNotDiscovery(): void {
		$this->storedDiscovery(false);
		$this->fetchLog->recordFailure('http://eo', DiscoveryFetchProblem::NotDiscovery, new \UnexpectedValueException('The answer is not a WOPI discovery document but <html>'));

		$result = $this->check->run();

		$this->assertSame(SetupResult::ERROR, $result->getSeverity());
		$this->assertStringContainsString(': the answer was not WOPI discovery. Documents', (string)$result->getDescription());
		$this->assertStringContainsString('Documents can\'t be opened or saved until it is read.', (string)$result->getDescription());
	}

	public function testSaysWhenTheAnswerWasTooLarge(): void {
		$this->storedDiscovery(false);
		$this->fetchLog->recordFailure('http://eo', DiscoveryFetchProblem::Unreachable, new \LengthException('too large'));

		$result = $this->check->run();

		$this->assertSame(SetupResult::ERROR, $result->getSeverity());
		$this->assertStringContainsString(': the answer was larger than a discovery document can be. ', (string)$result->getDescription());
	}

	/** Discovery stored before fetches were recorded, then the first recorded fetch fails. */
	public function testSaysAStoredCopyIsInUseWhenWhenItWasReadIsNotRecorded(): void {
		$this->storedDiscovery(true);
		$this->fetchLog->recordFailure('http://eo', DiscoveryFetchProblem::Unreachable, new \RuntimeException('cURL error 7: refused'));

		$description = (string)$this->check->run()->getDescription();

		$this->assertStringContainsString('Nextcloud Office keeps using the stored copy.', $description);
		$this->assertStringNotContainsString('can\'t be opened', $description);
	}

	public function testLeavesAnEditorThatDroppedItsProofKeysToTheProofKeyCheck(): void {
		$this->storedDiscovery(true);
		$this->fetchLog->recordSuccess('http://eo');
		$this->now += 60;
		$this->fetchLog->recordFailure('http://eo', DiscoveryFetchProblem::ProofKeysDropped);

		$this->assertSame(SetupResult::SUCCESS, $this->check->run()->getSeverity());
	}

	public function testWarnsWhenDiscoveryWasNotReadForADay(): void {
		$this->storedDiscovery(true);
		$this->fetchLog->recordSuccess('http://eo');
		$this->now += EditorConnectionSetupCheck::STALE_AFTER + 1;

		$result = $this->check->run();

		$this->assertSame(SetupResult::WARNING, $result->getSeverity());
		$this->assertStringContainsString('last read from http://eo at @' . ($this->now - EditorConnectionSetupCheck::STALE_AFTER - 1), (string)$result->getDescription());
		$this->assertStringContainsString('check that background jobs run', (string)$result->getDescription());
	}

	public function testADayOldFetchIsStillFresh(): void {
		$this->storedDiscovery(true);
		$this->fetchLog->recordSuccess('http://eo');
		$this->now += EditorConnectionSetupCheck::STALE_AFTER;

		$this->assertSame(SetupResult::SUCCESS, $this->check->run()->getSeverity());
	}

	public function testFailsWhenDiscoveryWasNeverRead(): void {
		$this->storedDiscovery(false);

		$result = $this->check->run();

		$this->assertSame(SetupResult::ERROR, $result->getSeverity());
		$this->assertSame('No discovery from http://eo is stored, so documents can\'t be opened or saved. Run "occ office:check" or save the Nextcloud Office admin settings.', $result->getDescription());
	}

	public function testOnlyInformsWhenDiscoveryIsStoredFromBeforeFetchesWereRecorded(): void {
		$this->storedDiscovery(true);

		$this->assertSame(SetupResult::INFO, $this->check->run()->getSeverity());
	}

	public function testFailsWhenNoDiscoveryIsStoredThoughAFetchIsRecorded(): void {
		$this->storedDiscovery(false);
		$this->fetchLog->recordSuccess('http://eo');

		$result = $this->check->run();

		$this->assertSame(SetupResult::ERROR, $result->getSeverity());
		$this->assertSame('No discovery from http://eo is stored, so documents can\'t be opened or saved. Run "occ office:check" or save the Nextcloud Office admin settings.', $result->getDescription());
	}

	public function testIgnoresTheRecordOfAPreviousEditorServer(): void {
		$this->storedDiscovery(false);
		$this->fetchLog->recordSuccess('http://old-eo');

		$this->assertSame(SetupResult::ERROR, $this->check->run()->getSeverity());
	}
}
