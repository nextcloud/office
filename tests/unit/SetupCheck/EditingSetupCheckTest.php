<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Tests\Unit\SetupCheck;

use OCA\Office\SetupCheck\EditingSetupCheck;
use OCA\Office\Tests\Unit\Support\EditingState;
use OCP\SetupCheck\SetupResult;
use PHPUnit\Framework\TestCase;

final class EditingSetupCheckTest extends TestCase {
	private function check(EditingState $state): SetupResult {
		return (new EditingSetupCheck($state->availability(), $state->names(), $state->l10n()))->run();
	}

	public function testOnIsASuccess(): void {
		$result = $this->check(EditingState::on());

		$this->assertSame(SetupResult::SUCCESS, $result->getSeverity());
		$this->assertSame('Editing in Nextcloud Office is on.', $result->getDescription());
	}

	public function testALegacyAppEnabledAgainAfterTheSwitchIsAWarningNamingItAndTheCommand(): void {
		$state = EditingState::off();
		$state->enabledApps = ['richdocuments', 'officeonline'];

		$result = $this->check($state);

		$this->assertSame(SetupResult::WARNING, $result->getSeverity());
		$this->assertSame(
			'Editing in Nextcloud Office is off while the apps Collabora Online (richdocuments), officeonline (Office Online connector) are enabled. Disable them to use Nextcloud Office again; "occ app:disable richdocuments officeonline" works even if an app\'s folder is gone.',
			$result->getDescription(),
		);
	}

	public function testTheDevSettingIsAWarningAlongsideALegacyApp(): void {
		$state = EditingState::off();
		$state->devAlongside = true;

		$result = $this->check($state);

		$this->assertSame(SetupResult::WARNING, $result->getSeverity());
		$this->assertStringStartsWith('"office.dev_allow_alongside_legacy_apps" is set in config.php, so editing in Nextcloud Office runs alongside Collabora Online (richdocuments).', (string)$result->getDescription());
	}

	public function testTheDevSettingIsAWarningOnItsOwn(): void {
		$state = EditingState::on();
		$state->devAlongside = true;

		$result = $this->check($state);

		$this->assertSame(SetupResult::WARNING, $result->getSeverity());
		$this->assertStringStartsWith('"office.dev_allow_alongside_legacy_apps" is set in config.php. It is for development only', (string)$result->getDescription());
	}

	public function testAnEditorServerWithoutTheSwitchIsInfoNamingTheCommand(): void {
		$state = EditingState::off();
		$state->officeConfig = ['wopi_url' => 'https://editor.example'];

		$result = $this->check($state);

		$this->assertSame(SetupResult::INFO, $result->getSeverity());
		$this->assertStringContainsString('"occ office:switch --confirm"', (string)$result->getDescription());
	}

	public function testSaysWhereTheEditorServerIsSetUp(): void {
		$state = EditingState::off();
		$state->officeConfig = ['wopi_url' => 'https://editor.example'];
		$this->assertStringContainsString('Administration settings > Connected accounts > Nextcloud Office', (string)$this->check($state)->getDescription());

		$unset = EditingState::off();
		$unset->officeConfig = [];
		$this->assertStringContainsString('Administration settings > Connected accounts > Nextcloud Office', (string)$this->check($unset)->getDescription());
	}

	public function testNothingSetUpIsNotFlagged(): void {
		// An install that has never used Nextcloud Office for editing, legacy app or not.
		$state = EditingState::off();
		$state->officeConfig = [];

		$this->assertSame(SetupResult::SUCCESS, $this->check($state)->getSeverity());
	}
}
