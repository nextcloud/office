<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * `occ office:setup` against the stub editor and the server's real configuration. Exit codes
 * are literal numbers: scripts depend on them (0 ok, 1 needs attention, 2 failed).
 */

namespace OCA\Office\Tests\Integration;

use OCA\Office\AppInfo\Application;
use OCA\Office\Command\SetupCommand;
use OCA\Office\Service\DiscoveryService;
use OCP\IAppConfig;
use OCP\Server;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Console\Tester\CommandTester;

final class SetupCommandTest extends IntegrationTestCase {
	// Nothing listens there, so a discovery fetch fails at once.
	private const string UNREACHABLE_EDITOR = 'http://127.0.0.1:9';

	private CommandTester $tester;
	private IAppConfig $appConfig;

	protected function setUp(): void {
		$this->appConfig = Server::get(IAppConfig::class);
		$this->tester = new CommandTester(Server::get(SetupCommand::class));
	}

	protected function tearDown(): void {
		static::$editor->signDiscovery(true);
		$changedAllowlist = $this->appConfig->getValueString(Application::APP_ID, 'wopi_allowlist') !== '';
		foreach (['public_wopi_url', 'callback_url', 'wopi_allowlist', 'disable_certificate_verification'] as $key) {
			$this->appConfig->deleteKey(Application::APP_ID, $key);
		}
		if ($this->appConfig->getValueString(Application::APP_ID, 'wopi_url') !== static::$editor->url) {
			$this->appConfig->setValueString(Application::APP_ID, 'wopi_url', static::$editor->url);
			Server::get(DiscoveryService::class)->resetCache();
		}
		$this->assertTrue(Server::get(DiscoveryService::class)->refresh(force: true), 'discovery from the stub editor');
		// An allowlist the web server still has cached would refuse the next class's WOPI calls.
		if ($changedAllowlist) {
			static::waitForWebServerConfig();
		}
	}

	/** @param array<string, string> $options */
	private function runSetup(array $options): int {
		return $this->tester->execute($options);
	}

	private function setting(string $key): string {
		return $this->appConfig->getValueString(Application::APP_ID, $key);
	}

	public function testSetsAWorkingEditorServerAndExitsZero(): void {
		$this->appConfig->setValueString(Application::APP_ID, 'wopi_url', self::UNREACHABLE_EDITOR);

		$this->assertSame(0, $this->runSetup(['--wopi-url' => static::$editor->url . '/']), $this->tester->getDisplay());

		$this->assertSame(static::$editor->url, $this->setting('wopi_url'));
		$this->assertNotNull(Server::get(DiscoveryService::class)->get(), 'discovery from the editor just set');
		$this->assertStringContainsString('✓ Office editor server: Discovery read from ' . static::$editor->url . '/hosting/discovery.', $this->tester->getDisplay());
	}

	public function testAnEditorThatDoesNotAnswerIsSavedAndExitsTwo(): void {
		$this->assertSame(2, $this->runSetup(['--wopi-url' => self::UNREACHABLE_EDITOR]));

		$this->assertSame(self::UNREACHABLE_EDITOR, $this->setting('wopi_url'));
		$this->assertStringContainsString('✗ Office editor server: Settings saved, but discovery could not be read from ' . self::UNREACHABLE_EDITOR . '/hosting/discovery.', $this->tester->getDisplay());
	}

	/** Only information on the admin overview, but a setup without an editor needs attention. */
	public function testNoEditorServerExitsOne(): void {
		$this->assertSame(1, $this->runSetup(['--wopi-url' => '', '--output' => 'json']));

		$report = json_decode($this->tester->getDisplay(), true, flags: JSON_THROW_ON_ERROR);
		$this->assertFalse($report['configured']);
		$this->assertSame('info', $report['checks'][0]['severity']);
		$this->assertSame('no_editor', $report['checks'][0]['reason']);
	}

	public function testReportsAsJson(): void {
		$this->assertSame(0, $this->runSetup(['--allowlist' => '192.0.2.10', '--output' => 'json']), $this->tester->getDisplay());

		$report = json_decode($this->tester->getDisplay(), true, flags: JSON_THROW_ON_ERROR);
		$this->assertSame(['saved', 'configured', 'settings', 'checks'], array_keys($report));
		$this->assertTrue($report['saved']);
		$this->assertTrue($report['configured']);
		$this->assertSame([
			'wopi_url' => static::$editor->url,
			'public_wopi_url' => '',
			'callback_url' => '',
			'disable_certificate_verification' => 'no',
			'wopi_allowlist' => '192.0.2.10',
		], $report['settings']);
		$this->assertSame([[
			'name' => 'Office editor server',
			'severity' => 'success',
			'reason' => 'discovery_read',
			'description' => 'Discovery read from ' . static::$editor->url . '/hosting/discovery.',
		]], $report['checks']);
	}

	/**
	 * A rerun must not switch the proof checks off because the editor's discovery lost its keys:
	 * the stored one is kept and the run fails, unless the admin accepts it.
	 */
	public function testARerunRefusesADiscoveryThatLostItsProofKeys(): void {
		$discovery = Server::get(DiscoveryService::class);
		$this->assertNotNull($discovery->getProofKeys(), 'the stub editor signs');
		static::$editor->signDiscovery(false);

		$this->assertSame(2, $this->runSetup(['--wopi-url' => static::$editor->url, '--output' => 'json']), $this->tester->getDisplay());

		$this->assertSame('proof_keys_dropped', json_decode($this->tester->getDisplay(), true, flags: JSON_THROW_ON_ERROR)['checks'][0]['reason']);
		$this->assertStringContainsString('has no proof keys any more', $this->tester->getDisplay());
		$this->assertStringContainsString('--accept-unsigned-discovery', $this->tester->getDisplay());
		$this->assertNotNull($discovery->getProofKeys(), 'the stored keys are kept');

		// Accepted when the admin says so, and then nothing checks who calls the WOPI endpoints:
		// warned about, as on the admin page, until an allowlist does.
		$this->assertSame(1, $this->runSetup(['--accept-unsigned-discovery' => true, '--output' => 'json']), $this->tester->getDisplay());
		$this->assertNull(Server::get(DiscoveryService::class)->getProofKeys(), 'accepted when the admin says so');
		$this->assertContains('caller_unchecked', array_column(json_decode($this->tester->getDisplay(), true, flags: JSON_THROW_ON_ERROR)['checks'], 'reason'));
		$this->assertSame(0, $this->runSetup(['--allowlist' => '192.0.2.10']), $this->tester->getDisplay());
	}

	/**
	 * Anything else that stops the save, here a setting stored with another type, is reported and
	 * exits 2, not 1, which scripts read as saved with a warning.
	 */
	public function testAFailedSaveIsReportedAndExitsTwo(): void {
		$this->appConfig->deleteKey(Application::APP_ID, 'public_wopi_url');
		$this->appConfig->setValueInt(Application::APP_ID, 'public_wopi_url', 1);

		$this->assertSame(2, $this->runSetup(['--public-wopi-url' => 'https://office.example.com', '--output' => 'json']), $this->tester->getDisplay());

		$report = json_decode($this->tester->getDisplay(), true, flags: JSON_THROW_ON_ERROR);
		$this->assertFalse($report['saved']);
		$this->assertStringContainsString('Saving the settings failed', $report['error']);
	}

	/** A plain rerun reads every stored setting, so a stored one of another type fails there. */
	public function testAStoredSettingOfAnotherTypeIsReportedOnAPlainRerun(): void {
		$this->appConfig->deleteKey(Application::APP_ID, 'public_wopi_url');
		$this->appConfig->setValueInt(Application::APP_ID, 'public_wopi_url', 1);

		$this->assertSame(2, $this->runSetup(['--output' => 'json']), $this->tester->getDisplay());

		$report = json_decode($this->tester->getDisplay(), true, flags: JSON_THROW_ON_ERROR);
		$this->assertFalse($report['saved']);
		$this->assertStringStartsWith('Reading the stored settings failed', $report['error']);
		$this->assertStringEndsWith('Nothing was saved.', $report['error']);
	}

	/**
	 * A failure once the settings are written, here storing the editor's discovery, says they
	 * were saved: they are in force, and the old editor's discovery may be gone.
	 */
	public function testAFailureAfterSavingSaysTheSettingsWereSaved(): void {
		$this->appConfig->deleteKey(Application::APP_ID, 'supported_mimes');
		$this->appConfig->setValueInt(Application::APP_ID, 'supported_mimes', 1);
		try {
			$this->assertSame(2, $this->runSetup(['--callback-url' => 'http://nextcloud.internal', '--output' => 'json']), $this->tester->getDisplay());
		} finally {
			$this->appConfig->deleteKey(Application::APP_ID, 'supported_mimes');
		}

		$report = json_decode($this->tester->getDisplay(), true, flags: JSON_THROW_ON_ERROR);
		$this->assertTrue($report['saved']);
		$this->assertStringStartsWith("Settings saved, but updating the editor server's discovery failed", $report['error']);
		$this->assertSame('http://nextcloud.internal', $report['settings']['callback_url'] ?? null, 'what is now in force');
		$this->assertSame('http://nextcloud.internal', $this->setting('callback_url'));
	}

	public function testAnOptionNotGivenKeepsItsSetting(): void {
		$this->appConfig->setValueString(Application::APP_ID, 'callback_url', 'http://nextcloud.internal');
		$this->appConfig->setValueString(Application::APP_ID, 'public_wopi_url', 'https://office.example.com');

		$this->assertSame(0, $this->runSetup(['--public-wopi-url' => '']), $this->tester->getDisplay());

		$this->assertSame(static::$editor->url, $this->setting('wopi_url'));
		$this->assertSame('http://nextcloud.internal', $this->setting('callback_url'));
		$this->assertSame('', $this->setting('public_wopi_url'), '"" clears a setting');
	}

	public function testSetsTheAllowlist(): void {
		$this->assertSame(0, $this->runSetup(['--allowlist' => ' 192.0.2.10, 198.51.100.0/24 ']), $this->tester->getDisplay());

		$this->assertSame('192.0.2.10, 198.51.100.0/24', $this->setting('wopi_allowlist'));
	}

	/** @return array<string, array{array<string, string>, string}> */
	public static function refused(): array {
		return [
			'an allowlist entry that is no address' => [['--allowlist' => '192.0.2.10 office.example.com'], 'office.example.com'],
			'an allowlist of separators only' => [['--allowlist' => ' , ; '], 'wopi_allowlist has no IP addresses or ranges'],
			'an editor URL that is not http' => [['--allowlist' => '192.0.2.10', '--wopi-url' => 'file:///etc/passwd'], 'wopi_url must use the http or https scheme'],
			'certificate verification neither yes nor no' => [['--allowlist' => '192.0.2.10', '--disable-certificate-verification' => 'maybe'], '--disable-certificate-verification must be "yes" or "no"'],
			// MySQL and PostgreSQL refuse to store it.
			'an editor URL that is not UTF-8' => [['--allowlist' => '192.0.2.10', '--wopi-url' => "http://127.0.0.1:9/\xff"], 'wopi_url is not valid UTF-8'],
			'an output format core does not have' => [['--allowlist' => '192.0.2.10', '--output' => 'xml'], '--output must be plain, json or json_pretty'],
		];
	}

	/** @param array<string, string> $options */
	#[DataProvider('refused')]
	public function testARefusedValueSavesNothingAndExitsTwo(array $options, string $message): void {
		$this->assertSame(2, $this->runSetup($options + ['--callback-url' => 'http://nextcloud.internal']));

		$display = $this->tester->getDisplay();
		$this->assertStringContainsString($message, $display);
		$this->assertStringContainsString('Nothing was saved.', $display);
		$this->assertSame(static::$editor->url, $this->setting('wopi_url'));
		$this->assertSame('', $this->setting('callback_url'));
		$this->assertSame('', $this->setting('wopi_allowlist'));
	}
}
