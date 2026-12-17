<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Service;

use OCP\Config\IUserConfig;
use OCP\IUserSession;
use OCP\L10N\IFactory;

/**
 * The editor launch settings for the current request: the language and locale Nextcloud
 * uses for it, and the logged-in user's theme.
 */
final class EditorLaunchSettingsResolver {
	// Language and region codes as editors expect them: `de`, `de-DE`, `sr-Latn-RS`. The case is
	// kept, since Euro-Office matches its new-file template folders (`de-DE`) case-sensitively.
	// Nextcloud codes it can't express (`sr@latin`) are left out rather than guessed.
	private const string CODE_PATTERN = '/^[a-z]{2,3}(-[A-Z][a-z]{3})?(-[A-Z]{2})?\z/';
	// Nextcloud themes with an editor counterpart; "default" follows the system, which the editor
	// does by itself when no theme is given.
	private const array THEME_IDS = [
		'light' => '1',
		'light-highcontrast' => '1',
		'dark' => '2',
		'dark-highcontrast' => '2',
	];

	/** @psalm-suppress PossiblyUnusedMethod Constructed by the DI container */
	public function __construct(
		private IFactory $l10nFactory,
		private IUserSession $userSession,
		private IUserConfig $userConfig,
	) {
	}

	public function forCurrentRequest(): EditorLaunchSettings {
		return new EditorLaunchSettings(
			self::editorCode($this->l10nFactory->findLanguage()),
			self::editorCode($this->l10nFactory->findLocale()),
			$this->theme(),
		);
	}

	/**
	 * @param mixed $nextcloudCode IFactory::findLocale() declares no return type
	 */
	private static function editorCode(mixed $nextcloudCode): ?string {
		if (!is_string($nextcloudCode)) {
			return null;
		}
		$code = str_replace('_', '-', $nextcloudCode);
		return preg_match(self::CODE_PATTERN, $code) === 1 ? $code : null;
	}

	/**
	 * The first of the user's enabled themes that has an editor counterpart; the list can also
	 * hold themes that aren't colour schemes, such as a dyslexia font.
	 */
	private function theme(): ?string {
		$user = $this->userSession->getUser();
		if ($user === null) {
			return null;
		}
		return self::firstThemeId(json_decode($this->userConfig->getValueString($user->getUID(), 'theming', 'enabled-themes'), true));
	}

	private static function firstThemeId(mixed $enabledThemes): ?string {
		if (!is_array($enabledThemes) || !array_is_list($enabledThemes)) {
			return null;
		}
		foreach (array_filter($enabledThemes, 'is_string') as $theme) {
			if (isset(self::THEME_IDS[$theme])) {
				return self::THEME_IDS[$theme];
			}
		}
		return null;
	}
}
