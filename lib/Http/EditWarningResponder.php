<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Http;

use OCA\Office\AppInfo\Application;
use OCA\Office\Service\EditWarning;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\AppFramework\Services\IInitialState;

/**
 * The page asking how to open a file that saving can damage. It comes instead of the editor page, so it
 * carries no access token and no editor address: nothing is opened until the user has answered.
 */
final class EditWarningResponder {
	public function __construct(
		private IInitialState $initialState,
	) {
	}

	/**
	 * The page, or null to carry on opening the file.
	 *
	 * @param array<string, string> $urlsrcs discovery's urlsrc by action, for the file's extension
	 * @param bool $mayWrite whether the session about to be issued could write
	 */
	public function ifDue(string $fileName, array $urlsrcs, bool $mayWrite, ?string $mode): ?TemplateResponse {
		if (!EditWarning::isDue(pathinfo($fileName, PATHINFO_EXTENSION), $urlsrcs, $mayWrite, $mode)) {
			return null;
		}

		$this->initialState->provideInitialState('edit-warning', ['fileName' => $fileName]);

		return new TemplateResponse(Application::APP_ID, 'edit-warning', [], TemplateResponse::RENDER_AS_GUEST);
	}
}
