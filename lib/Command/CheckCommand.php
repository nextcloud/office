<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Command;

use OCA\Office\SetupCheck\OfficeCheckReport;
use OCA\Office\SetupCheck\OfficeSetupChecks;
use OCP\SetupCheck\SetupResult;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * `occ office:check`: read the editor server's discovery and capabilities now, as the background
 * job does, then run office's setup checks and print their results. For scripts and all-in-one
 * setups: the exit code says whether anything needs attention.
 */
final class CheckCommand extends Command {
	/** As core's commands take them. */
	private const array FORMATS = ['plain', 'json', 'json_pretty'];

	public function __construct(
		private OfficeSetupChecks $checks,
	) {
		parent::__construct();
	}

	#[\Override]
	protected function configure(): void {
		$this
			->setName('office:check')
			->setDescription('Check the connection to the editor server and the settings it depends on')
			->addOption('output', null, InputOption::VALUE_REQUIRED, 'Output format (plain, json or json_pretty)', 'plain')
			->setHelp(<<<'HELP'
				Reads the editor server's discovery and capabilities now, then runs the Office checks
				the admin overview shows. Changes no settings.

				Exit codes:
				  0  every check passed or only has information
				  1  a check warns, or no editor server is set
				  2  a check failed
				HELP);
	}

	#[\Override]
	protected function execute(InputInterface $input, OutputInterface $output): int {
		$format = $input->getOption('output');
		if (!is_string($format) || !in_array($format, self::FORMATS, true)) {
			$output->writeln('<error>--output must be plain, json or json_pretty.</error>');
			return OfficeCheckReport::EXIT_ERROR;
		}

		$report = $this->checks->checkNow();
		if ($format === 'plain') {
			if (!$report->configured) {
				$output->writeln('⚠ No editor server is set up: set one in the Office admin settings.');
			}
			// Results quote configured values; they are printed as text, not as console markup.
			foreach ($report->toArray()['checks'] as ['name' => $name, 'severity' => $severity, 'description' => $description]) {
				$output->writeln(match ($severity) {
					SetupResult::SUCCESS => '✓',
					SetupResult::WARNING => '⚠',
					SetupResult::ERROR => '✗',
					default => 'ℹ',
				} . ' ' . OutputFormatter::escape($name . ($description !== '' ? ': ' . $description : '')));
			}
		} else {
			$output->writeln(json_encode($report->toArray(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | ($format === 'json_pretty' ? JSON_PRETTY_PRINT : 0)), OutputInterface::OUTPUT_RAW);
		}
		return $report->exitCode();
	}
}
