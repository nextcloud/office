<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Command;

use OCA\Office\AppInfo\Application;
use OCA\Office\Exception\EditorDiscoveryFailedException;
use OCA\Office\Exception\InvalidEditorSettingException;
use OCA\Office\Service\DiscoveryService;
use OCA\Office\Service\EditorSettingsWriter;
use OCP\IAppConfig;
use OCP\SetupCheck\SetupResult;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * `occ office:setup`: set the editor server settings the admin page sets, and the WOPI allowlist,
 * then check the editor server. For scripted and all-in-one setups: the exit code says whether
 * anything needs attention.
 *
 * @psalm-type Check = array{name: string, severity: string, reason: string, description: string}
 */
final class SetupCommand extends Command {
	public const int EXIT_OK = 0;
	public const int EXIT_WARNING = 1;
	public const int EXIT_ERROR = 2;

	/** Option name => app config key. An option not given keeps its setting. */
	private const array SETTINGS = [
		'wopi-url' => 'wopi_url',
		'public-wopi-url' => 'public_wopi_url',
		'callback-url' => 'callback_url',
		'disable-certificate-verification' => 'disable_certificate_verification',
		'allowlist' => 'wopi_allowlist',
	];
	/** As core's commands take them. */
	private const array FORMATS = ['plain', 'json', 'json_pretty'];

	/** @psalm-suppress PossiblyUnusedMethod Constructed by the DI container */
	public function __construct(
		private IAppConfig $appConfig,
		private EditorSettingsWriter $settingsWriter,
		private DiscoveryService $discoveryService,
		private LoggerInterface $logger,
	) {
		parent::__construct();
	}

	#[\Override]
	protected function configure(): void {
		$this
			->setName('office:setup')
			->setDescription('Set the editor server and check that Nextcloud reaches it')
			->addOption('wopi-url', null, InputOption::VALUE_REQUIRED, 'URL Nextcloud reaches the editor server at')
			->addOption('public-wopi-url', null, InputOption::VALUE_REQUIRED, 'URL browsers reach the editor server at, if not the same; "" for the same')
			->addOption('callback-url', null, InputOption::VALUE_REQUIRED, 'URL the editor server reaches Nextcloud at, if not the one browsers use; "" for that one')
			->addOption('disable-certificate-verification', null, InputOption::VALUE_REQUIRED, '"yes" to accept any certificate from the editor server, "no" to check it')
			->addOption('allowlist', null, InputOption::VALUE_REQUIRED, 'IP addresses or CIDR ranges the editor server calls from, separated by commas or spaces; "" for any')
			->addOption('accept-unsigned-discovery', null, InputOption::VALUE_NONE, 'Accept a discovery without proof keys from the same editor server, which switches off the check that WOPI requests come from it')
			->addOption('output', null, InputOption::VALUE_REQUIRED, 'Output format (plain, json or json_pretty)', 'plain')
			->setHelp(<<<'HELP'
				Sets what the Office admin settings set, plus the WOPI allowlist, then checks the
				editor server. An option not given keeps its current setting. Nothing is saved if
				any value is refused.

				Exit codes:
				  0  saved, and every check passed
				  1  saved, but no editor server is set or a check warns
				  2  nothing was saved (a value was refused, or a stored setting couldn't be
				     read), saving failed part-way, or the settings were saved and a check or
				     updating the editor server's discovery failed
				HELP);
	}

	#[\Override]
	protected function execute(InputInterface $input, OutputInterface $output): int {
		$format = $input->getOption('output');
		if (!is_string($format) || !in_array($format, self::FORMATS, true)) {
			$output->writeln('<error>--output must be plain, json or json_pretty. Nothing was saved.</error>');
			return self::EXIT_ERROR;
		}

		try {
			$values = [];
			foreach (self::SETTINGS as $option => $key) {
				$values[$option] = self::given($input, $option) ?? $this->appConfig->getValueString(Application::APP_ID, $key, '');
			}
		} catch (\Throwable $e) {
			// For a setting stored with another type, say: nothing was written yet.
			$this->logger->error('occ office:setup could not read the stored editor settings', ['exception' => $e]);
			$this->write($format, $output, ['saved' => false, 'error' => 'Reading the stored settings failed: ' . $e->getMessage() . '. Nothing was saved.']);
			return self::EXIT_ERROR;
		}

		try {
			if (!in_array($values['disable-certificate-verification'], ['yes', 'no', ''], true)) {
				throw new InvalidEditorSettingException('--disable-certificate-verification must be "yes" or "no"');
			}
			$reached = $this->settingsWriter->save(
				$values['wopi-url'],
				$values['public-wopi-url'],
				$values['callback-url'],
				$values['disable-certificate-verification'] === 'yes',
				self::given($input, 'allowlist'),
				acceptUnsigned: $input->getOption('accept-unsigned-discovery') === true,
			);
		} catch (InvalidEditorSettingException $e) {
			$this->write($format, $output, ['saved' => false, 'error' => $e->getMessage() . '. Nothing was saved.']);
			return self::EXIT_ERROR;
		} catch (EditorDiscoveryFailedException $e) {
			// The settings are in force; with a new editor the previous one's discovery is gone.
			$this->logger->error('occ office:setup saved the editor settings, then failed', ['exception' => $e]);
			$this->write($format, $output, [
				'saved' => true,
				'error' => "Settings saved, but updating the editor server's discovery failed: " . ($e->getPrevious()?->getMessage() ?? $e->getMessage()) . '. The Nextcloud log has the details.',
				'settings' => $this->settings(),
			]);
			return self::EXIT_ERROR;
		} catch (\Throwable $e) {
			// Exit 2, not the 1 Symfony gives an uncaught exception, which scripts read as saved
			// with a warning. A failure part-way through the writes can leave some saved.
			$this->logger->error('occ office:setup could not save the editor settings', ['exception' => $e]);
			$this->write($format, $output, ['saved' => false, 'error' => 'Saving the settings failed: ' . $e->getMessage() . '. Some may have been saved; the Nextcloud log has the details.']);
			return self::EXIT_ERROR;
		}

		$settings = $this->settings();
		$configured = $settings['wopi_url'] !== '';
		$checks = $this->check($reached);
		$this->write($format, $output, ['saved' => true, 'configured' => $configured, 'settings' => $settings, 'checks' => $checks]);
		return self::exitCode($configured, $checks);
	}

	/** @return array<string, string> the settings now in force, by app config key */
	private function settings(): array {
		$settings = [];
		foreach (self::SETTINGS as $key) {
			$settings[$key] = $this->appConfig->getValueString(Application::APP_ID, $key, '');
		}
		return $settings;
	}

	/** The value of an option that takes one, or null when it wasn't given. */
	private static function given(InputInterface $input, string $option): ?string {
		/** @var mixed $value */
		$value = $input->getOption($option);
		return is_string($value) ? $value : null;
	}

	/**
	 * What setup checks once the settings are saved: that the editor's discovery was read. office's
	 * setup checks take this over once they can be run on demand.
	 *
	 * @return list<Check>
	 */
	private function check(bool $reached): array {
		$name = 'Office editor server';
		$wopiUrl = $this->appConfig->getValueString(Application::APP_ID, 'wopi_url', '');
		if ($wopiUrl === '') {
			return [['name' => $name, 'severity' => SetupResult::INFO, 'reason' => 'no_editor', 'description' => 'No editor server is set: give --wopi-url.']];
		}
		$discovery = "$wopiUrl/hosting/discovery";
		if ($reached) {
			$checks = [['name' => $name, 'severity' => SetupResult::SUCCESS, 'reason' => 'discovery_read', 'description' => "Discovery read from $discovery."]];
			// As the admin page warns: an editor without proof keys and no allowlist leave nothing to
			// check who calls the WOPI endpoints.
			if ($this->discoveryService->getProofKeys() === null
				&& trim($this->appConfig->getValueString(Application::APP_ID, 'wopi_allowlist', '')) === '') {
				$checks[] = ['name' => 'Office WOPI callers', 'severity' => SetupResult::WARNING, 'reason' => 'caller_unchecked', 'description' => 'Nothing checks that WOPI requests come from the editor server: it publishes no proof keys, and no --allowlist is set.'];
			}
			return $checks;
		}
		if ($this->discoveryService->lastRefreshRefusedUnsigned()) {
			return [['name' => $name, 'severity' => SetupResult::ERROR, 'reason' => 'proof_keys_dropped', 'description' => "Settings saved, but the discovery at $discovery has no proof keys any more, so the stored one is kept. Rerun with --accept-unsigned-discovery to accept it, which switches off the check that WOPI requests come from the editor server."]];
		}
		return [['name' => $name, 'severity' => SetupResult::ERROR, 'reason' => 'discovery_unreachable', 'description' => "Settings saved, but discovery could not be read from $discovery. The Nextcloud log has the details."]];
	}

	/**
	 * No editor server is only information on the admin overview, where every install would
	 * otherwise be warned, but a setup that ends without one needs attention.
	 *
	 * @param list<Check> $checks
	 */
	private static function exitCode(bool $configured, array $checks): int {
		$severities = array_column($checks, 'severity');
		return match (true) {
			in_array(SetupResult::ERROR, $severities, true) => self::EXIT_ERROR,
			!$configured || in_array(SetupResult::WARNING, $severities, true) => self::EXIT_WARNING,
			default => self::EXIT_OK,
		};
	}

	/**
	 * Settings and messages can quote what was typed: printed as text, not as console markup.
	 *
	 * @param array{saved: bool, error?: string, configured?: bool, settings?: array<string, string>, checks?: list<Check>} $report
	 */
	private function write(string $format, OutputInterface $output, array $report): void {
		if ($format !== 'plain') {
			$output->writeln(JsonReport::encode($report, $format === 'json_pretty'), OutputInterface::OUTPUT_RAW);
			return;
		}
		if (isset($report['error'])) {
			$output->writeln('<error>' . OutputFormatter::escape($report['error']) . '</error>');
			return;
		}
		foreach ($report['settings'] ?? [] as $key => $value) {
			$output->writeln(OutputFormatter::escape("$key: $value"));
		}
		foreach ($report['checks'] ?? [] as $check) {
			$output->writeln(match ($check['severity']) {
				SetupResult::SUCCESS => '✓',
				SetupResult::WARNING => '⚠',
				SetupResult::ERROR => '✗',
				default => 'ℹ',
			} . ' ' . OutputFormatter::escape($check['name'] . ': ' . $check['description']));
		}
	}
}
