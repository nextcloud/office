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
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IAppConfig;
use OCP\IDateTimeFormatter;
use OCP\IL10N;
use OCP\SetupCheck\ISetupCheck;
use OCP\SetupCheck\SetupResult;

/**
 * Whether Nextcloud reads the editor server's discovery: from the record of the last fetches,
 * so the admin overview never waits on the editor. `occ office:check` fetches first.
 */
final class EditorConnectionSetupCheck implements ISetupCheck {
	// The background job fetches every 15 minutes; a day without a success means it doesn't run.
	public const int STALE_AFTER = 24 * 3600;

	public function __construct(
		private IAppConfig $appConfig,
		private DiscoveryService $discovery,
		private DiscoveryFetchLog $fetchLog,
		private ITimeFactory $timeFactory,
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
		return $this->l10n->t('Nextcloud Office editor server');
	}

	#[\Override]
	public function run(): SetupResult {
		$editorUrl = rtrim($this->appConfig->getValueString(Application::APP_ID, 'wopi_url', ''), '/');
		// The overview lists every result but success, and office is enabled by default; occ
		// office:check reports a missing editor server instead.
		if ($editorUrl === '') {
			return SetupResult::success();
		}
		$shownUrl = UrlForDisplay::of($editorUrl);

		$state = $this->fetchLog->forEditor($editorUrl);
		$stored = $this->discovery->isAvailable();
		$failedAt = $state?->failedAt;
		// An editor that dropped its proof keys answered; the proof key check reports that.
		if ($state !== null && $failedAt !== null && $state->isFailing() && $state->problem !== DiscoveryFetchProblem::ProofKeysDropped) {
			$why = match ($state->problem) {
				DiscoveryFetchProblem::NotDiscovery => $this->l10n->t('the answer was not WOPI discovery'),
				DiscoveryFetchProblem::TooLarge => $this->l10n->t('the answer was larger than a discovery document can be'),
				default => $state->detail !== ''
					? $this->l10n->t('there was no usable answer (%s)', [$state->detail])
					: $this->l10n->t('there was no usable answer'),
			};
			$fallback = match (true) {
				!$stored => $this->l10n->t('Documents can\'t be opened or saved until it is read.'),
				$state->succeededAt !== null => $this->l10n->t('Nextcloud Office keeps using the copy read at %s.', [$this->time($state->succeededAt)]),
				default => $this->l10n->t('Nextcloud Office keeps using the stored copy.'),
			};
			return SetupResult::error(
				$this->l10n->t('Nextcloud could not read the editor server\'s discovery from %1$s at %2$s: %3$s.', [$shownUrl . '/hosting/discovery', $this->time($failedAt), $why])
				. ' ' . $fallback
				. ' ' . $this->l10n->t('The Nextcloud log has the details.')
				. ' ' . $this->l10n->t('Run "occ office:check" to try again now.'),
			);
		}

		// Whatever was recorded before: without the stored copy no document can be opened. Keys
		// stored alone, by a fetch that stopped part-way, still let the editor's requests in.
		if (!$stored) {
			return SetupResult::error($this->l10n->t('No discovery from %s is stored, so documents can\'t be opened or saved. Run "occ office:check" or save the Nextcloud Office admin settings.', [$shownUrl]));
		}

		$succeededAt = $state?->succeededAt;
		if ($succeededAt === null) {
			return SetupResult::info($this->l10n->t('Discovery from %s is stored, but when it was last read is not recorded yet. The background job records it within 15 minutes; "occ office:check" reads it now.', [$shownUrl]));
		}

		if ($succeededAt < $this->timeFactory->getTime() - self::STALE_AFTER) {
			return SetupResult::warning($this->l10n->t('Discovery was last read from %1$s at %2$s. It is read every 15 minutes in the background; check that background jobs run.', [$shownUrl, $this->time($succeededAt)]));
		}

		return SetupResult::success($this->l10n->t('Discovery read from %1$s at %2$s.', [$shownUrl, $this->time($succeededAt)]));
	}

	private function time(int $timestamp): string {
		return $this->dateTimeFormatter->formatDateTime($timestamp);
	}
}
