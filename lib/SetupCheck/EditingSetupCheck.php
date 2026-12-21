<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\SetupCheck;

use OCA\Office\Service\EditingAvailability;
use OCA\Office\Service\LegacyAppNames;
use OCP\IL10N;
use OCP\SetupCheck\ISetupCheck;
use OCP\SetupCheck\SetupResult;

/**
 * On the admin overview and in `occ setupchecks`: warns while the development setting lets
 * editing run alongside a legacy app, and when one was enabled again after the switch (the
 * rollback); says when an editor server is set up but the switch hasn't been made.
 */
final class EditingSetupCheck implements ISetupCheck {
	public function __construct(
		private EditingAvailability $availability,
		private LegacyAppNames $names,
		private IL10N $l10n,
	) {
	}

	#[\Override]
	public function getCategory(): string {
		return 'office';
	}

	#[\Override]
	public function getName(): string {
		return $this->l10n->t('Editing in Nextcloud Office');
	}

	#[\Override]
	public function run(): SetupResult {
		$apps = $this->availability->enabledLegacyApps();

		if ($this->availability->allowsAlongsideLegacyApps()) {
			return SetupResult::warning($apps === []
				? $this->l10n->t('"%s" is set in config.php. It is for development only: editing in Nextcloud Office would run alongside any app that opens office files, and two editors on one file can overwrite each other\'s saves.', [EditingAvailability::ALLOW_ALONGSIDE_LEGACY_APPS])
				: $this->l10n->t('"%1$s" is set in config.php, so editing in Nextcloud Office runs alongside %2$s. It is for development only: two editors on one file can overwrite each other\'s saves.', [EditingAvailability::ALLOW_ALONGSIDE_LEGACY_APPS, $this->names->list($apps)]));
		}

		if ($this->availability->isActivated() && $apps !== []) {
			return SetupResult::warning($this->l10n->n(
				'Editing in Nextcloud Office is off while the app %1$s is enabled. Disable it to use Nextcloud Office again; "occ app:disable %2$s" works even if the app\'s folder is gone.',
				'Editing in Nextcloud Office is off while the apps %1$s are enabled. Disable them to use Nextcloud Office again; "occ app:disable %2$s" works even if an app\'s folder is gone.',
				count($apps),
				[$this->names->list($apps), implode(' ', $apps)],
			));
		}

		if ($this->availability->isActive()) {
			return SetupResult::success($this->l10n->t('Editing in Nextcloud Office is on.'));
		}
		if ($this->availability->isConnectionConfigured() && !$this->availability->isActivated()) {
			return SetupResult::info($this->l10n->t('An editor server is set up in Administration settings > Connected accounts > Nextcloud Office, but editing in Nextcloud Office stays off until "occ office:switch --confirm" is run.'));
		}
		return SetupResult::success($this->l10n->t('Editing in Nextcloud Office is not set up. Its editor server is set in Administration settings > Connected accounts > Nextcloud Office.'));
	}
}
