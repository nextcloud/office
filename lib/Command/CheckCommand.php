<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Command;

use OCA\Office\SetupCheck\OfficeCheckReport;
use OCA\Office\SetupCheck\OfficeSetupChecks;
use OCA\Office\SetupCheck\TextForDisplay;
use Psr\Log\LoggerInterface;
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
		private LoggerInterface $logger,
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
				Reads the editor server's discovery and capabilities now, then runs the Nextcloud
				Office checks the admin overview shows. Changes no settings.

				Exit codes:
				  0  every check passed or only has information
				  1  a check warns, or no editor server is set
				  2  a check failed, or the check itself couldn't run
				HELP);
	}

	#[\Override]
	protected function execute(InputInterface $input, OutputInterface $output): int {
		$format = $input->getOption('output');
		if (!is_string($format) || !in_array($format, self::FORMATS, true)) {
			$output->writeln('<error>--output must be plain, json or json_pretty.</error>');
			return OfficeCheckReport::EXIT_ERROR;
		}

		try {
			$report = $this->checks->checkNow();
		} catch (\Throwable $e) {
			// Exit 2, not the code Symfony gives an uncaught exception, which scripts read as a warning.
			$this->logger->error('occ office:check failed', ['exception' => $e]);
			$error = 'Checking the editor server failed: ' . $e->getMessage() . '. The Nextcloud log has the details.';
			if ($format === 'plain') {
				$output->writeln('<error>' . OutputFormatter::escape(TextForDisplay::of($error)) . '</error>');
			} else {
				$output->writeln(JsonReport::encode(['error' => $error], $format === 'json_pretty'), OutputInterface::OUTPUT_RAW);
			}
			return OfficeCheckReport::EXIT_ERROR;
		}
		if ($format === 'plain') {
			foreach ($report->lines('No editor server is set up: set one in the Nextcloud Office admin settings.') as $line) {
				$output->writeln(OutputFormatter::escape($line));
			}
		} else {
			$output->writeln(JsonReport::encode($report->toArray(), $format === 'json_pretty'), OutputInterface::OUTPUT_RAW);
		}
		return $report->exitCode();
	}
}
