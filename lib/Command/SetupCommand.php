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
use OCA\Office\Service\EditorSettingsWriter;
use OCA\Office\SetupCheck\OfficeCheckReport;
use OCA\Office\SetupCheck\OfficeSetupChecks;
use OCA\Office\SetupCheck\TextForDisplay;
use OCP\IAppConfig;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * `occ office:setup`: set the editor server settings the admin page sets, and the WOPI allowlist,
 * then run office's setup checks, as `occ office:check` does. For scripted and all-in-one setups:
 * the exit code says whether anything needs attention.
 *
 * @psalm-import-type Check from OfficeCheckReport
 */
final class SetupCommand extends Command {
	public const int EXIT_OK = OfficeCheckReport::EXIT_OK;
	public const int EXIT_WARNING = OfficeCheckReport::EXIT_WARNING;
	public const int EXIT_ERROR = OfficeCheckReport::EXIT_ERROR;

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
		private OfficeSetupChecks $checks,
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
				Sets what the Nextcloud Office admin settings set, plus the WOPI allowlist, then runs
				the Nextcloud Office checks the admin overview shows, as office:check does. An option
				not given keeps its current setting. Nothing is saved if any value is refused.

				Exit codes:
				  0  saved, and every check passed or only has information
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
			$discoveryRead = $this->settingsWriter->save(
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

		// Saving read discovery and capabilities from the editor server just now: check what it stored.
		$report = $this->checks->run($discoveryRead);
		$this->write(
			$format,
			$output,
			['saved' => true, 'configured' => $report->configured, 'settings' => $this->settings(), 'checks' => $report->toArray()['checks']],
			$report->lines('No editor server is set: give --wopi-url.'),
		);
		return $report->exitCode();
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
	 * Settings and messages can quote what was typed: printed as text, not as console markup.
	 *
	 * @param array{saved: bool, error?: string, configured?: bool, settings?: array<string, string>, checks?: list<Check>} $report
	 * @param list<string> $checkLines the checks as plain output prints them
	 */
	private function write(string $format, OutputInterface $output, array $report, array $checkLines = []): void {
		if ($format !== 'plain') {
			$output->writeln(JsonReport::encode($report, $format === 'json_pretty'), OutputInterface::OUTPUT_RAW);
			return;
		}
		if (isset($report['error'])) {
			$output->writeln('<error>' . OutputFormatter::escape(TextForDisplay::of($report['error'])) . '</error>');
			return;
		}
		// Exit 2 covers failures from before and after the save.
		$output->writeln('Settings saved.');
		foreach ($report['settings'] ?? [] as $key => $value) {
			$output->writeln(OutputFormatter::escape(TextForDisplay::of("$key: $value")));
		}
		foreach ($checkLines as $line) {
			$output->writeln(OutputFormatter::escape($line));
		}
	}
}
