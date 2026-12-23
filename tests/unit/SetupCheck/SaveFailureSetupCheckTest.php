<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Tests\Unit\SetupCheck;

use OCA\Office\Db\PostponedSaves;
use OCA\Office\Service\SaveFailure;
use OCA\Office\Service\SaveFailureLog;
use OCA\Office\SetupCheck\SaveFailureSetupCheck;
use OCA\Office\Tests\Unit\Support\AppConfigFake;
use OCA\Office\Tests\Unit\Support\SetupCheckFakes;
use OCP\SetupCheck\SetupResult;
use PHPUnit\Framework\TestCase;

final class SaveFailureSetupCheckTest extends TestCase {
	use AppConfigFake;
	use SetupCheckFakes;

	private SaveFailureLog $log;
	private SaveFailureSetupCheck $check;

	protected function setUp(): void {
		$this->log = new SaveFailureLog($this->fakeAppConfig(), $this->fakeClock(), $this->createMock(PostponedSaves::class));
		$this->check = new SaveFailureSetupCheck($this->log, $this->fakeClock(), $this->fakeDateTimeFormatter(), $this->fakeL10n());
	}

	public function testPassesWithNoRefusedSaveAndSaysWhatIsRecorded(): void {
		$result = $this->check->run();

		$this->assertSame(SetupResult::SUCCESS, $result->getSeverity());
		$this->assertSame('No refused save from the editor server was recorded in the last 24 hours. Only saves the editor server signed, or sent with an access token when it has no proof keys, are recorded; requests the WOPI allowlist or the proof check turns away are only in the Nextcloud log.', $result->getDescription());
	}

	public function testWarnsAboutARecentRefusalWithItsTimeStatusAndCause(): void {
		$this->log->record(SaveFailure::PUT_FILE, 409);
		$this->now += 3600;

		$result = $this->check->run();

		$this->assertSame(SetupResult::WARNING, $result->getSeverity());
		$this->assertSame(
			'At @' . ($this->now - 3600) . ' a save from the editor server (PutFile) was refused with HTTP status 409.'
			. ' Another session held the file\'s lock, or the file was changed outside the editor.'
			. ' The editor may have shown the document as saved.',
			$result->getDescription(),
		);
	}

	/** @return array<string, array{int, string}> */
	public static function causes(): array {
		return [
			'expired session' => [401, 'The editing session had expired.'],
			'no write right' => [403, 'The session was not allowed to write the file.'],
			'file gone' => [404, 'The file was gone'],
			'incomplete body' => [400, 'The upload arrived incomplete.'],
			'missing length' => [411, 'The upload arrived incomplete.'],
			'storage full' => [507, 'There was not enough storage.'],
			'in use, or storage down' => [503, 'The file was in use for too long, or its storage was not available.'],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('causes')]
	public function testNamesTheCauseOfEachStatus(int $status, string $cause): void {
		$this->log->record(SaveFailure::PUT_FILE, $status);

		$this->assertStringContainsString('with HTTP status ' . $status . '. ' . $cause, (string)$this->check->run()->getDescription());
	}

	public function testAStatusWithoutAKnownCauseIsStillReported(): void {
		$this->log->record(SaveFailure::PUT_RELATIVE_FILE, 500);

		$result = $this->check->run();

		$this->assertSame(SetupResult::WARNING, $result->getSeverity());
		$this->assertStringContainsString('(PutRelativeFile) was refused with HTTP status 500. The editor may', (string)$result->getDescription());
	}

	public function testARefusalADayAgoIsStillReported(): void {
		$this->log->record(SaveFailure::PUT_FILE, 409);
		$this->now += SaveFailureSetupCheck::RECENT;

		$this->assertSame(SetupResult::WARNING, $this->check->run()->getSeverity());
	}

	public function testARefusalOlderThanADayIsNotReported(): void {
		$this->log->record(SaveFailure::PUT_FILE, 409);
		$this->now += SaveFailureSetupCheck::RECENT + 1;

		$this->assertSame(SetupResult::SUCCESS, $this->check->run()->getSeverity());
	}
}
