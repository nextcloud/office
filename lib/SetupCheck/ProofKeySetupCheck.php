<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\SetupCheck;

use OCA\Office\AppInfo\Application;
use OCA\Office\Service\DiscoveryFetchLog;
use OCA\Office\Service\DiscoveryFetchProblem;
use OCA\Office\Service\DiscoveryService;
use OCP\IAppConfig;
use OCP\IDateTimeFormatter;
use OCP\IL10N;
use OCP\SetupCheck\ISetupCheck;
use OCP\SetupCheck\SetupResult;

/**
 * Whether the editor server signs its WOPI requests, and whether the keys office checks them
 * against are still the editor's. Whether every node of a clustered editor server has the same
 * keys can't be seen from Nextcloud: discovery comes from whichever node answered.
 */
final class ProofKeySetupCheck implements ISetupCheck {
	public function __construct(
		private IAppConfig $appConfig,
		private DiscoveryService $discovery,
		private DiscoveryFetchLog $fetchLog,
		private IDateTimeFormatter $dateTimeFormatter,
		private IL10N $l10n,
	) {
	}

	#[\Override]
	public function getCategory(): string {
		return 'office';
	}

	#[\Override]
	public function getName(): string {
		return $this->l10n->t('Nextcloud Office editor server proof keys');
	}

	#[\Override]
	public function run(): SetupResult {
		$editorUrl = rtrim($this->appConfig->getValueString(Application::APP_ID, 'wopi_url', ''), '/');
		if ($editorUrl === '') {
			return SetupResult::success();
		}

		$state = $this->fetchLog->forEditor($editorUrl);
		if ($state !== null && $state->failedAt !== null && $state->isFailing() && $state->problem === DiscoveryFetchProblem::ProofKeysDropped) {
			return SetupResult::error($this->l10n->t('At %s the editor server\'s discovery had no proof keys any more. Nextcloud keeps checking the editor\'s requests against the keys it knew, so if the editor stopped signing them, no document can be opened or saved. Turn proof keys back on in the editor server, or accept discovery without them: save the Nextcloud Office admin settings, or run "occ office:setup --accept-unsigned-discovery".', [
				$this->dateTimeFormatter->formatDateTime($state->failedAt),
			]));
		}

		if (!$this->discovery->isAvailable()) {
			return SetupResult::error($this->l10n->t('No discovery from the editor server is stored, so Nextcloud refuses every request from the editor server and documents can\'t be opened or saved. Run "occ office:check" or save the Nextcloud Office admin settings.'));
		}

		if ($this->discovery->getProofKeys() !== null) {
			return SetupResult::success($this->l10n->t('The editor server signs its requests, and Nextcloud checks them against the keys in its discovery.'));
		}

		return trim($this->appConfig->getValueString(Application::APP_ID, 'wopi_allowlist', '')) === ''
			? SetupResult::warning($this->l10n->t('The editor server does not sign its requests with proof keys, and no WOPI allowlist is set, so nothing checks that requests to the WOPI endpoints come from the editor server. Turn on proof keys in the editor server, or set the allowlist.'))
			: SetupResult::info($this->l10n->t('The editor server does not sign its requests with proof keys; only the WOPI allowlist checks where they come from.'));
	}
}
