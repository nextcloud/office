<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Command;

use OCA\Office\Exception\SwitchRefusedException;
use OCA\Office\Service\EditingSwitch;
use OCA\Office\Service\PreflightReport;
use OCA\Office\Service\SwitchPreflight;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * `occ office:switch`: what switching editing to Nextcloud Office would do; with --confirm, do
 * it. Meant to be run by scripts (all-in-one, deployment tooling) as well as by hand: it never
 * prompts, running it again once switched changes nothing, and every outcome has its own exit
 * code.
 */
final class SwitchCommand extends Command {
	/** Refused (no editor server, a control in use), or failed before changing anything. */
	public const EXIT_REFUSED = 1;
	/** The editor server's discovery couldn't be read just now. Nothing changed; try again later. */
	public const EXIT_EDITOR_UNREACHABLE = 3;
	/** Failed after disabling apps; what could be enabled again was. The output lists the rest. */
	public const EXIT_FAILED_UNDONE = 4;

	private const CONTROLS = [
		PreflightReport::SECURE_VIEW => 'secure view and watermarks',
		PreflightReport::GROUP_LIMITS => 'limits on which groups may use or edit documents',
	];

	public function __construct(
		private SwitchPreflight $preflight,
		private EditingSwitch $switch,
	) {
		parent::__construct();
	}

	#[\Override]
	protected function configure(): void {
		$this
			->setName('office:switch')
			->setDescription('Switch editing of office files to Nextcloud Office, disabling the apps that open them today')
			->addOption('confirm', null, InputOption::VALUE_NONE, 'Make the switch; without it, only show what it would do')
			->setHelp(<<<'HELP'
				Without --confirm, shows what the switch would do and changes nothing.
				With --confirm, disables richdocuments, eurooffice, onlyoffice and officeonline where enabled,
				and turns editing in Nextcloud Office on. Once switched, running it again changes nothing.

				Exit codes:
				  0  switched, already switched, or (without --confirm) the switch can be made
				  1  refused: no editor server is configured, or an app to disable enforces a control
				     Nextcloud Office doesn't have yet; or recording the switch failed. Nothing changed
				  3  the editor server's discovery could not be read; nothing changed, try again
				  4  failed part-way; apps that could be enabled again were, the rest are listed
				HELP);
	}

	#[\Override]
	protected function execute(InputInterface $input, OutputInterface $output): int {
		$errors = $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output;
		$report = $this->preflight->run();

		if ($report->isSwitched()) {
			$output->writeln('Editing in Nextcloud Office is already on. Nothing changed.');
			return self::SUCCESS;
		}

		$this->printReport($report, $output, $errors);

		if (!$input->getOption('confirm')) {
			if (!$report->canSwitch()) {
				$errors->writeln('The switch is refused until the above is resolved.');
				return self::EXIT_REFUSED;
			}
			$output->writeln('Nothing changed. Run again with --confirm to switch.');
			return self::SUCCESS;
		}

		try {
			$disabled = $this->switch->activate();
		} catch (SwitchRefusedException $e) {
			return $this->refused($e, $errors);
		}

		foreach ($disabled as $appId) {
			$output->writeln("Disabled $appId.");
		}
		$output->writeln('Editing in Nextcloud Office is on.');
		return self::SUCCESS;
	}

	private function printReport(PreflightReport $report, OutputInterface $output, OutputInterface $errors): void {
		if (!$report->connectionConfigured) {
			$errors->writeln('No editor server is configured (app config office wopi_url).');
		}
		if ($report->legacyApps === []) {
			$output->writeln('No app that opens office files needs to be disabled.');
			return;
		}

		$output->writeln('Apps to disable: ' . implode(', ', $report->legacyApps));
		foreach ($report->blockingControls as $control) {
			$errors->writeln(sprintf(
				'%s enforces %s (app config %s), which Nextcloud Office doesn\'t support yet.',
				$control['app'], self::CONTROLS[$control['control']] ?? $control['control'], $control['setting'],
			));
		}
		$output->writeln('Documents open in them may lose unsaved changes. Their settings are not carried over.');
	}

	private function refused(SwitchRefusedException $e, OutputInterface $errors): int {
		[$message, $code] = match ($e->reason) {
			SwitchRefusedException::NO_CONNECTION => ['No editor server is configured.', self::EXIT_REFUSED],
			SwitchRefusedException::CONTROLS_IN_USE => ['A control listed above is in use.', self::EXIT_REFUSED],
			SwitchRefusedException::EDITOR_UNREACHABLE => [
				'The editor server\'s discovery could not be read, so nothing was changed. The Nextcloud log has the details.',
				self::EXIT_EDITOR_UNREACHABLE,
			],
			SwitchRefusedException::DISABLE_FAILED => [self::undone('Disabling ' . ($e->details['app'] ?? '?') . ' failed', $e), self::EXIT_FAILED_UNDONE],
			SwitchRefusedException::ACTIVATE_FAILED => ['Recording the switch failed, so nothing was changed. The Nextcloud log has the details.', self::EXIT_REFUSED],
		};
		$errors->writeln($message);
		return $code;
	}

	private static function undone(string $what, SwitchRefusedException $e): string {
		return sprintf(
			'%s, so editing in Nextcloud Office stays off. Enabled again: %s. Still disabled: %s (enable with occ app:enable). The Nextcloud log has the details.',
			$what,
			self::listed($e->details['restored'] ?? []),
			self::listed($e->details['not_restored'] ?? []),
		);
	}

	/** @param list<string> $values */
	private static function listed(array $values): string {
		return $values === [] ? 'none' : implode(', ', $values);
	}
}
