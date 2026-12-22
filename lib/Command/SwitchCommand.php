<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Command;

use OCA\Office\Exception\SwitchRefusedException;
use OCA\Office\Service\EditingAvailability;
use OCA\Office\Service\EditingSwitch;
use OCA\Office\Service\LegacyAppNames;
use OCA\Office\Service\PreflightReport;
use OCA\Office\Service\SwitchPreflight;
use OCA\Office\Service\SwitchResult;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * `occ office:switch`: what switching editing to Nextcloud Office would do; with --confirm, do
 * it. Meant to be run by scripts (all-in-one, deployment tooling) as well as by hand: it never
 * prompts, running it again once switched disables nothing, a rollback (an admin enabling a
 * legacy app again) is left alone unless --reapply is given, and every outcome has its own exit
 * code.
 */
final class SwitchCommand extends Command {
	/** Refused (no editor server, a control in use), or failed before changing anything. */
	public const EXIT_REFUSED = 1;
	/** The editor server's discovery couldn't be read just now. Nothing changed; try again later. */
	public const EXIT_EDITOR_UNREACHABLE = 3;
	/** Failed after disabling apps; what could be enabled again was. The output lists the rest. */
	public const EXIT_FAILED_UNDONE = 4;
	/** Rolled back: a legacy app is enabled again after the switch, or was enabled while it ran. */
	public const EXIT_ROLLED_BACK = 5;

	private const CONTROLS = [
		PreflightReport::SECURE_VIEW => 'secure view and watermarks',
		PreflightReport::GROUP_LIMITS => 'limits on which groups may use or edit documents',
		PreflightReport::SHARE_PERMISSIONS => 'review, comment and form-filling permissions on shares',
		PreflightReport::DOWNLOAD_BLOCK => 'download and print blocked for everyone',
	];

	public function __construct(
		private SwitchPreflight $preflight,
		private EditingSwitch $switch,
		private EditingAvailability $availability,
		private LegacyAppNames $names,
	) {
		parent::__construct();
	}

	#[\Override]
	protected function configure(): void {
		$this
			->setName('office:switch')
			->setDescription('Switch editing of office files to Nextcloud Office, disabling the apps that open them today')
			->addOption('confirm', null, InputOption::VALUE_NONE, 'Make the switch; without it, only show what it would do')
			->addOption('reapply', null, InputOption::VALUE_NONE, 'After a rollback, disable the legacy apps enabled again since the switch')
			->setHelp(<<<'HELP'
				Without --confirm, shows what the switch would do and changes nothing. It doesn't fetch
				the editor server's discovery, so --confirm can still exit 3 where it exits 0.
				With --confirm, disables richdocuments, eurooffice, onlyoffice and officeonline where enabled,
				and turns editing in Nextcloud Office on. Once switched, running it again disables nothing.
				A run that was stopped part-way is finished by the next one. Once it has recorded that
				every app is disabled, only Files locks are left, and an app enabled again since then
				counts as a rollback. Before that, while an app the stopped run was to disable is
				enabled, the next run disables every enabled legacy app, also one enabled since.
				Files locks that couldn't be released are tried again by the next --confirm that exits 0.

				Only one run may be active at a time. Nothing prevents a second one: where several
				containers start together, let one of them run it.

				Enabling one of those apps again after the switch is the rollback: editing in Nextcloud
				Office stays off while it is enabled, and --confirm leaves it alone (exit 5). Add --reapply
				to disable it again.

				Exit codes:
				  0  switched, already switched, or (without --confirm) the switch can be made
				  1  refused: no editor server is configured, or an app to disable enforces a control
				     Nextcloud Office doesn't have yet; or recording the switch failed. Nothing changed
				  3  the editor server's discovery could not be read; nothing changed, try again
				  4  failed part-way; apps that could be enabled again were, the rest are listed
				  5  rolled back: an admin has enabled a legacy app again since the switch (nothing
				     changed; --reapply disables it), or one was enabled while the switch ran
				HELP);
	}

	#[\Override]
	protected function execute(InputInterface $input, OutputInterface $output): int {
		$errors = $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output;
		$report = $this->preflight->run();

		if ($report->isSwitched()) {
			if (($report->locksLeft ?? []) === []) {
				$output->writeln('Editing in Nextcloud Office is already on. Nothing changed.');
				return self::SUCCESS;
			}
			$output->writeln('Editing in Nextcloud Office is already on, but an app it disabled may still hold Files locks.');
			if (!$input->getOption('confirm')) {
				$output->writeln('Nothing changed. Run again with --confirm to release them.');
				return self::SUCCESS;
			}
			$this->printLocks($this->switch->releaseLeftLocks(), $output, $errors);
			return self::SUCCESS;
		}

		if ($report->isRolledBack() && !$input->getOption('reapply')) {
			$errors->writeln(sprintf(
				'Editing in Nextcloud Office was switched on, and %s has been enabled again since: that is the rollback. Nothing changed. Run with --confirm --reapply to disable it again.',
				$this->names->list($report->legacyApps),
			));
			$left = array_values(array_diff($report->locksLeft ?? [], $report->legacyApps));
			if ($left !== []) {
				$errors->writeln(sprintf(
					'%s may still hold Files locks. --confirm releases them once %s is disabled again, with --reapply or by hand.',
					$this->names->list($left), $this->names->list($report->legacyApps),
				));
			}
			return self::EXIT_ROLLED_BACK;
		}

		if ($report->switchInProgress) {
			$output->writeln('An earlier switch was stopped part-way. --confirm finishes it, and disables every app listed below, also one enabled since.');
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
			$result = $this->switch->activate();
		} catch (SwitchRefusedException $e) {
			return $this->refused($e, $errors);
		}

		foreach ($result->disabled as $appId) {
			$output->writeln('Disabled ' . $this->names->label($appId) . '.');
		}
		$this->printLocks($result, $output, $errors);
		// Read again: an admin can enable an app while the switch runs.
		if (!$this->availability->isActive()) {
			$enabled = $this->availability->enabledLegacyApps();
			if ($enabled !== []) {
				$errors->writeln(sprintf('%s was enabled while the switch ran, so editing in Nextcloud Office is still off.', $this->names->list($enabled)));
				return self::EXIT_ROLLED_BACK;
			}
			$errors->writeln('The switch was made, but editing in Nextcloud Office is still off. Run occ setupchecks for the reason.');
			return self::EXIT_FAILED_UNDONE;
		}
		$output->writeln('Editing in Nextcloud Office is on.');
		return self::SUCCESS;
	}

	private function printLocks(SwitchResult $result, OutputInterface $output, OutputInterface $errors): void {
		foreach ($result->released as $appId => $count) {
			if ($count > 0) {
				$output->writeln('Released the Files locks of ' . $this->names->label($appId) . " on $count files.");
			}
		}
		foreach ($result->notReleased as $appId => $fileIds) {
			if ($fileIds === null) {
				$errors->writeln('Could not read which files ' . $this->names->label($appId) . ' still holds a Files lock on. The Nextcloud log has the details.');
				continue;
			}
			$errors->writeln(sprintf(
				'%s still holds a Files lock on files %s; with files_lock enabled, release each with occ files:lock --unlock <file id>.',
				$this->names->label($appId), implode(', ', $fileIds),
			));
		}
	}

	private function printReport(PreflightReport $report, OutputInterface $output, OutputInterface $errors): void {
		if (!$report->connectionConfigured) {
			$errors->writeln('No editor server is configured. Set one with occ office:setup.');
		}
		if ($report->legacyApps === []) {
			$output->writeln('No app that opens office files needs to be disabled.');
			return;
		}

		$output->writeln('Apps to disable: ' . $this->names->list($report->legacyApps));
		foreach ($report->openFiles as $appId => $count) {
			if ($count > 0) {
				$output->writeln($this->names->label($appId) . " has an unexpired session on $count files: whoever has them open loses unsaved changes.");
			}
		}
		foreach ($report->appLocks as $appId => $count) {
			if ($count > 0) {
				$output->writeln($this->names->label($appId) . " holds a Files lock on $count files; the switch releases them if files_lock is enabled.");
			}
		}
		foreach ($report->blockingControls as $control) {
			$errors->writeln(sprintf(
				'%s enforces %s (%s), which Nextcloud Office doesn\'t support yet.',
				$this->names->label($control['app']), self::CONTROLS[$control['control']] ?? $control['control'],
				str_starts_with($control['setting'], 'config.php ') ? $control['setting'] : 'app config ' . $control['setting'],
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
			SwitchRefusedException::DISABLE_FAILED => [self::undone('Disabling ' . $this->names->label($e->details['app'] ?? '?') . ' failed', $e), self::EXIT_FAILED_UNDONE],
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
