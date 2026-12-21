<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Command;

use OCA\Office\AppInfo\Application;
use OCA\Office\Service\DiscoveryService;
use OCA\Office\Service\EditorCapabilitiesRefresher;
use OCA\Office\SetupCheck\OfficeSetupChecks;
use OCP\IAppConfig;
use OCP\SetupCheck\SetupResult;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * `occ office:check`: read the editor server's discovery and capabilities now, as the background
 * job does, then run office's setup checks and print their results. For scripts and all-in-one
 * setups: the exit code says whether anything needs attention.
 */
final class CheckCommand extends Command {
	public function __construct(
		private IAppConfig $appConfig,
		private DiscoveryService $discovery,
		private EditorCapabilitiesRefresher $capabilitiesRefresher,
		private OfficeSetupChecks $checks,
	) {
		parent::__construct();
	}

	#[\Override]
	protected function configure(): void {
		$this
			->setName('office:check')
			->setDescription('Check the connection to the editor server and the settings it depends on')
			->setHelp(<<<'HELP'
				Reads the editor server's discovery and capabilities now, then runs the Office checks
				the admin overview shows. Changes no settings.

				Exit codes:
				  0  every check passed or only has information
				  1  a check failed or warns
				HELP);
	}

	#[\Override]
	protected function execute(InputInterface $input, OutputInterface $output): int {
		// The capabilities only once discovery shows the editor answers, so an unreachable one
		// costs one timeout, as when the admin settings are saved.
		if (rtrim($this->appConfig->getValueString(Application::APP_ID, 'wopi_url', ''), '/') !== ''
			&& $this->discovery->refresh(force: true)) {
			$this->capabilitiesRefresher->refresh();
		}

		$results = $this->checks->run();
		// Results quote configured values; they are printed as text, not as console markup.
		foreach ($results as ['name' => $name, 'result' => $result]) {
			$description = $result->getDescription();
			$output->writeln(match ($result->getSeverity()) {
				SetupResult::SUCCESS => '✓',
				SetupResult::WARNING => '⚠',
				SetupResult::ERROR => '✗',
				default => 'ℹ',
			} . ' ' . OutputFormatter::escape($name . ($description !== null && $description !== '' ? ': ' . $description : '')));
		}
		return OfficeSetupChecks::needAttention($results) ? self::FAILURE : self::SUCCESS;
	}
}
