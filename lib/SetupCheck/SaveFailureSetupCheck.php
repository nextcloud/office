<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\SetupCheck;

use OCA\Office\Service\SaveFailureLog;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IDateTimeFormatter;
use OCP\IL10N;
use OCP\SetupCheck\ISetupCheck;
use OCP\SetupCheck\SetupResult;

/**
 * The last save from the editor server that office refused, while it is recent. The editor may
 * show the document as saved, so users may not know.
 */
final class SaveFailureSetupCheck implements ISetupCheck {
	public const int RECENT = 24 * 3600;

	public function __construct(
		private SaveFailureLog $log,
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
		return $this->l10n->t('Saves from the Nextcloud Office editor server');
	}

	#[\Override]
	public function run(): SetupResult {
		$last = $this->log->last();
		if ($last === null || $last->at < $this->timeFactory->getTime() - self::RECENT) {
			return SetupResult::success($this->l10n->t('No refused save from the editor server was recorded in the last 24 hours. Only saves the editor server signed, or sent with an access token when it has no proof keys, are recorded; requests the WOPI allowlist or the proof check turns away are only in the Nextcloud log.'));
		}

		$message = $this->l10n->t('At %1$s a save from the editor server (%2$s) was refused with HTTP status %3$d.', [
			$this->dateTimeFormatter->formatDateTime($last->at),
			$last->operation,
			$last->status,
		]);
		$cause = $this->cause($last->status);
		return SetupResult::warning($message . ($cause !== null ? ' ' . $cause : '') . ' ' . $this->l10n->t('The editor may have shown the document as saved.'));
	}

	private function cause(int $status): ?string {
		return match ($status) {
			401 => $this->l10n->t('The editing session had expired.'),
			403 => $this->l10n->t('The session was not allowed to write the file.'),
			404 => $this->l10n->t('The file was gone, for example deleted while it was open.'),
			409 => $this->l10n->t('Another session held the file\'s lock, or the file was changed outside the editor.'),
			400, 411 => $this->l10n->t('The upload arrived incomplete.'),
			507 => $this->l10n->t('There was not enough storage.'),
			503 => $this->l10n->t('The file was in use for too long, or its storage was not available.'),
			default => null,
		};
	}
}
