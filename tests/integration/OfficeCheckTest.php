<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * `occ office:check` and the admin overview's setup checks against the stub editor and the
 * server's real configuration. Exit codes are literal numbers: scripts depend on them.
 */

namespace OCA\Office\Tests\Integration;

use OCA\Office\AppInfo\Application;
use OCA\Office\Command\CheckCommand;
use OCA\Office\Service\DiscoveryService;
use OCA\Office\Service\EditingAvailability;
use OCA\Office\Service\EditorCapabilitiesRefresher;
use OCA\Office\SetupCheck\OfficeSetupChecks;
use OCP\IAppConfig;
use OCP\IConfig;
use OCP\Server;
use OCP\SetupCheck\ISetupCheck;
use OCP\SetupCheck\SetupResult;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Tester\CommandTester;

final class OfficeCheckTest extends IntegrationTestCase {
	// Nothing listens there, so a discovery fetch fails at once.
	private const string UNREACHABLE_EDITOR = 'http://127.0.0.1:9';
	private const array CHECK_CLASSES = [
		'OCA\Office\SetupCheck\EditorConnectionSetupCheck',
		'OCA\Office\SetupCheck\EditorCallbackSetupCheck',
		'OCA\Office\SetupCheck\ProofKeySetupCheck',
		'OCA\Office\SetupCheck\SaveFailureSetupCheck',
		'OCA\Office\SetupCheck\PerUserEncryptionKeys',
		'OCA\Office\SetupCheck\EditingSetupCheck',
	];

	private CommandTester $tester;

	protected function setUp(): void {
		// Other classes' refused saves would show up as a warning.
		Server::get(IAppConfig::class)->deleteKey(Application::APP_ID, 'last_save_failure');
		$this->tester = new CommandTester(Server::get(CheckCommand::class));
	}

	protected function tearDown(): void {
		$appConfig = Server::get(IAppConfig::class);
		$appConfig->deleteKey(Application::APP_ID, 'last_save_failure');
		$appConfig->deleteKey(Application::APP_ID, 'callback_url');
		$appConfig->deleteKey(Application::APP_ID, 'wopi_allowlist');
		$appConfig->setValueString(Application::APP_ID, EditingAvailability::ACTIVATED, 'yes');
		if ($appConfig->getValueString(Application::APP_ID, 'wopi_url') !== static::$editor->url) {
			$appConfig->setValueString(Application::APP_ID, 'wopi_url', static::$editor->url);
		}
		Server::get(DiscoveryService::class)->refresh(force: true);
	}

	/** @param array<string, string> $options */
	private function check(array $options = []): int {
		return $this->tester->execute($options);
	}

	/** @return array{configured: bool, checks: list<array{id: string, name: string, severity: string, description: string}>} */
	private function json(): array {
		$report = json_decode($this->tester->getDisplay(), true, flags: JSON_THROW_ON_ERROR);
		$this->assertIsArray($report);
		return $report;
	}

	public function testPassesAgainstAWorkingEditorServer(): void {
		$this->assertSame(0, $this->check(), $this->tester->getDisplay());

		$display = $this->tester->getDisplay();
		$this->assertStringContainsString('✓ Nextcloud Office editor server: Discovery read from ' . static::$editor->url . ' at ', $display);
		$this->assertStringContainsString('✓ Nextcloud Office editor server proof keys: The editor server signs its requests', $display);
		$this->assertStringContainsString('✓ Saves from the Nextcloud Office editor server: No refused save from the editor server was recorded', $display);
	}

	public function testFailsWithTheReasonWhenTheEditorServerDoesNotAnswer(): void {
		Server::get(IAppConfig::class)->setValueString(Application::APP_ID, 'wopi_url', self::UNREACHABLE_EDITOR);

		$this->assertSame(2, $this->check(), 'an error');

		$display = $this->tester->getDisplay();
		$this->assertStringContainsString('✗ Nextcloud Office editor server: Nextcloud could not read the editor server\'s discovery from ' . self::UNREACHABLE_EDITOR . '/hosting/discovery at ', $display);
		$this->assertStringContainsString('there was no usable answer (', $display);
		$this->assertStringContainsString('Documents can\'t be opened or saved until it is read.', $display);
	}

	public function testPassesAgainOnceTheEditorServerAnswers(): void {
		// The same editor's last fetch failed a minute ago; the command's fetch must replace that.
		Server::get(IAppConfig::class)->setValueArray(Application::APP_ID, 'discovery_fetch', [
			'url' => static::$editor->url, 'failed_at' => time() - 60, 'problem' => 'unreachable', 'detail' => '',
		], lazy: true);

		$this->assertSame(0, $this->check(), $this->tester->getDisplay());

		$this->assertStringContainsString('✓ Nextcloud Office editor server: Discovery read from ' . static::$editor->url . ' at ', $this->tester->getDisplay());
	}

	public function testWarnsAboutARecentRefusedSave(): void {
		Server::get(IAppConfig::class)->setValueArray(Application::APP_ID, 'last_save_failure', ['operation' => 'PutFile', 'status' => 409, 'at' => time() - 60]);

		$this->assertSame(1, $this->check(), 'a warning');

		$this->assertStringContainsString('⚠ Saves from the Nextcloud Office editor server: At ', $this->tester->getDisplay());
		$this->assertStringContainsString('(PutFile) was refused with HTTP status 409.', $this->tester->getDisplay());
	}

	public function testWarnsWhenTheCallbackHostIsNotATrustedDomain(): void {
		Server::get(IAppConfig::class)->setValueString(Application::APP_ID, 'callback_url', 'http://office-callback-host.invalid');

		$this->assertSame(1, $this->check());

		$this->assertStringContainsString('⚠ Nextcloud Office editor server calls to Nextcloud: The host of the callback URL http://office-callback-host.invalid is not one of Nextcloud\'s trusted domains', $this->tester->getDisplay());
	}

	public function testWarnsWithoutACallbackUrlWhenNextcloudHasSeveralNames(): void {
		$config = Server::get(IConfig::class);
		$domains = $config->getSystemValue('trusted_domains', []);
		$config->setSystemValue('trusted_domains', ['localhost', 'office-one.invalid', 'office-two.invalid']);
		try {
			$this->assertSame(1, $this->check(), $this->tester->getDisplay());
			$this->assertStringContainsString('⚠ Nextcloud Office editor server calls to Nextcloud: Nextcloud has more than one trusted domain, but no callback URL is set.', $this->tester->getDisplay());
		} finally {
			$config->setSystemValue('trusted_domains', $domains);
		}
	}

	public function testWarnsAboutAllowlistEntriesNextcloudCannotParse(): void {
		Server::get(IAppConfig::class)->setValueString(Application::APP_ID, 'wopi_allowlist', '127.0.0.1, ::1, editor.example.com');

		$this->assertSame(1, $this->check());

		$this->assertStringContainsString('are not IP addresses or ranges and are ignored: editor.example.com.', $this->tester->getDisplay());
	}

	/** Information, not a warning: the switch is a step of its own, after the setup. */
	public function testSaysThatEditingIsStillOffAndHowToTurnItOn(): void {
		Server::get(IAppConfig::class)->deleteKey(Application::APP_ID, EditingAvailability::ACTIVATED);

		[$exit, $out] = self::occ('office:check');
		$this->assertSame(0, $exit, $out);
		$this->assertMatchesRegularExpression('/^ℹ Editing in Nextcloud Office: .* stays off until "occ office:switch --confirm" is run\.$/m', $out);

		$this->assertSame(0, $this->check(['--output' => 'json']), $this->tester->getDisplay());
		$this->assertSame('info', array_column($this->json()['checks'], 'severity', 'id')['editing']);
	}

	/** Not shown on the admin overview, but a script that set up office needs to see it. */
	public function testExitsWithAWarningWithoutAnEditorServer(): void {
		Server::get(IAppConfig::class)->setValueString(Application::APP_ID, 'wopi_url', '');

		$this->assertSame(1, $this->check());

		$this->assertStringStartsWith("⚠ No editor server is set up: set one in the Nextcloud Office admin settings.\n", $this->tester->getDisplay());
	}

	public function testReportsAsJsonWhetherAnEditorServerIsSet(): void {
		Server::get(IAppConfig::class)->setValueString(Application::APP_ID, 'wopi_url', '');

		$this->assertSame(1, $this->check(['--output' => 'json']));

		$report = $this->json();
		$this->assertFalse($report['configured']);
		$this->assertSame(['id' => 'editor_server', 'name' => 'Nextcloud Office editor server', 'severity' => 'success', 'description' => ''], $report['checks'][0], 'as on the admin overview');
	}

	public function testReportsEveryCheckAsJson(): void {
		$this->assertSame(0, $this->check(['--output' => 'json_pretty']), $this->tester->getDisplay());

		$report = $this->json();
		$this->assertTrue($report['configured']);
		$this->assertSame(['editor_server', 'editor_callback', 'proof_keys', 'save_failure', 'encryption_keys', 'editing'], array_column($report['checks'], 'id'));
		$this->assertSame(['Nextcloud Office editor server', 'Nextcloud Office editor server calls to Nextcloud', 'Nextcloud Office editor server proof keys', 'Saves from the Nextcloud Office editor server', 'Encryption with per-user keys', 'Editing in Nextcloud Office'], array_column($report['checks'], 'name'));
		$this->assertSame(['success'], array_values(array_unique(array_column($report['checks'], 'severity'))));
		$this->assertStringStartsWith('Discovery read from ' . static::$editor->url . ' at ', $report['checks'][0]['description']);
	}

	/**
	 * Configured values are quoted in the results, and they may not be UTF-8. The result is
	 * stubbed: of the three databases only sqlite stores such bytes.
	 */
	public function testReportsAsJsonAValueThatIsNotUtf8(): void {
		$check = $this->createStub(ISetupCheck::class);
		$check->method('getName')->willReturn('Stub check');
		$check->method('run')->willReturn(SetupResult::warning("These entries are ignored: eo\xff."));
		$discovery = $this->createMock(DiscoveryService::class);
		$discovery->method('refresh')->willReturn(true);
		$logger = $this->createStub(LoggerInterface::class);
		$checks = new OfficeSetupChecks(Server::get(IAppConfig::class), $discovery, Server::get(EditorCapabilitiesRefresher::class), ['stub' => $check], $logger);
		$this->tester = new CommandTester(new CheckCommand($checks, $logger));

		$this->assertSame(1, $this->check(['--output' => 'json']), $this->tester->getDisplay());

		$this->assertSame("These entries are ignored: eo\u{FFFD}.", $this->json()['checks'][0]['description']);
	}

	/** Anything that stops the check, here a value stored with another type, exits 2: 1 means a warning. */
	public function testAFailureIsReportedAndExitsTwo(): void {
		$appConfig = Server::get(IAppConfig::class);
		$appConfig->deleteKey(Application::APP_ID, 'supported_mimes');
		$appConfig->setValueInt(Application::APP_ID, 'supported_mimes', 1);
		try {
			$this->assertSame(2, $this->check(['--output' => 'json']), $this->tester->getDisplay());
			$this->assertStringStartsWith('Checking the editor server failed: ', $this->json()['error'] ?? '');

			$this->assertSame(2, $this->check(), $this->tester->getDisplay());
			$this->assertStringStartsWith('Checking the editor server failed: ', $this->tester->getDisplay());
		} finally {
			$appConfig->deleteKey(Application::APP_ID, 'supported_mimes');
		}
	}

	public function testAFailureIsLoggedAndPrintedWithoutControlCharacters(): void {
		$discovery = $this->createMock(DiscoveryService::class);
		$discovery->method('refresh')->willThrowException(new \RuntimeException("<info>a\x1bb</info>"));
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->exactly(3))->method('error')->with('occ office:check failed', $this->arrayHasKey('exception'));
		$checks = new OfficeSetupChecks(Server::get(IAppConfig::class), $discovery, Server::get(EditorCapabilitiesRefresher::class), [], $logger);
		$this->tester = new CommandTester(new CheckCommand($checks, $logger));

		$this->assertSame(2, $this->check(), $this->tester->getDisplay());

		$this->assertSame("Checking the editor server failed: <info>a b</info>. The Nextcloud log has the details.\n", $this->tester->getDisplay(), 'printed as text, not as console markup');

		// JSON carries the message as it is.
		$message = "Checking the editor server failed: <info>a\x1bb</info>. The Nextcloud log has the details.";
		$this->assertSame(2, $this->check(['--output' => 'json']), $this->tester->getDisplay());
		$this->assertSame(['error' => $message], $this->json());
		$this->assertStringNotContainsString("\n ", $this->tester->getDisplay());

		$this->assertSame(2, $this->check(['--output' => 'json_pretty']), $this->tester->getDisplay());
		$this->assertSame(['error' => $message], $this->json());
		$this->assertStringContainsString("\n    \"error\"", $this->tester->getDisplay());
	}

	public function testRefusesAnUnknownOutputFormat(): void {
		$this->assertSame(2, $this->check(['--output' => 'xml']));

		$this->assertStringContainsString('--output must be plain, json or json_pretty.', $this->tester->getDisplay());
	}

	/** Text in the results is printed as it is, not read as console markup. */
	public function testPrintsConsoleMarkupInAResultAsText(): void {
		Server::get(IAppConfig::class)->setValueString(Application::APP_ID, 'wopi_allowlist', '127.0.0.1, <error>x</error>');

		$this->check();

		$this->assertStringContainsString('are ignored: <error>x</error>.', $this->tester->getDisplay());
	}

	/** The command and the checks are registered with Nextcloud, not only constructible. */
	public function testOccRunsTheCommandAndTheServerRunsTheChecks(): void {
		[$exit, $out] = self::occ('office:check');
		$this->assertSame(0, $exit, $out);
		$this->assertStringContainsString('✓ Nextcloud Office editor server: Discovery read from', $out);

		// occ passes the command's exit code on: 2 for an error.
		Server::get(IAppConfig::class)->setValueString(Application::APP_ID, 'wopi_url', self::UNREACHABLE_EDITOR);
		[$exit, $out] = self::occ('office:check --output=json');
		$this->assertSame(2, $exit, $out);
		$this->assertSame('error', json_decode($out, true)['checks'][0]['severity'] ?? null, $out);
		Server::get(IAppConfig::class)->setValueString(Application::APP_ID, 'wopi_url', static::$editor->url);

		[, $json] = self::occ('setupchecks office --output=json');
		$results = json_decode($json, true);
		$this->assertIsArray($results, $json);
		$this->assertSame(self::CHECK_CLASSES, array_values(array_intersect(array_keys($results['office'] ?? []), self::CHECK_CLASSES)), $json);
	}

	/** @return array{int, string} */
	private static function occ(string $arguments): array {
		$root = getenv('NEXTCLOUD_ROOT') ?: '/var/www/html';
		exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/occ') . ' ' . $arguments . ' 2>/dev/null', $lines, $exit);
		return [$exit, implode("\n", $lines)];
	}
}
