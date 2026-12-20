<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Service;

use OCP\App\IAppManager;
use OCP\Config\IUserConfig;
use OCP\IConfig;
use OCP\IUserSession;
use OCP\L10N\IFactory;

/**
 * The editor launch settings for the current request: the language and locale Nextcloud
 * uses for it, and its theme.
 */
final class EditorLaunchSettingsResolver {
	// Language and region codes as editors expect them: `de`, `de-DE`, `sr-Latn-RS`, `es-419`. The
	// case is kept, since Euro-Office matches its new-file template folders (`de-DE`)
	// case-sensitively. Codes in any other form are left out rather than guessed.
	private const string CODE_PATTERN = '/^[a-z]{2,3}(-[A-Z][a-z]{3})?(-([A-Z]{2}|[0-9]{3}))?\z/';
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
		private IConfig $config,
		private IAppManager $appManager,
	) {
	}

	public function forCurrentRequest(): EditorLaunchSettings {
		$language = $this->l10nFactory->findLanguage();
		return new EditorLaunchSettings(
			self::editorCode($language),
			// Given the language, as Nextcloud's pages do: without it, a visitor with no locale of
			// their own gets en_US formats whatever their language.
			self::editorCode($this->l10nFactory->findLocale($language)),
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
	 * The first theme with an editor counterpart, in the order Nextcloud's theming applies them:
	 * a theme the admin enforces, then the user's own. The list can also hold themes that aren't
	 * colour schemes, such as a dyslexia font.
	 */
	private function theme(): ?string {
		// Without the theming app Nextcloud shows no theme, whatever is stored.
		if (!$this->appManager->isEnabledForUser('theming')) {
			return null;
		}
		$themes = [];
		$enforced = $this->config->getSystemValueString('enforce_theme', '');
		if ($enforced !== '') {
			$themes[] = $enforced;
		}
		$user = $this->userSession->getUser();
		if ($user !== null) {
			$themes = [...$themes, ...self::themeList(json_decode($this->userConfig->getValueString($user->getUID(), 'theming', 'enabled-themes'), true))];
		}
		foreach ($themes as $theme) {
			if (isset(self::THEME_IDS[$theme])) {
				return self::THEME_IDS[$theme];
			}
		}
		return null;
	}

	/**
	 * @return list<string> the theme names in a stored JSON list; nothing for anything else
	 */
	private static function themeList(mixed $decoded): array {
		if (!is_array($decoded) || !array_is_list($decoded)) {
			return [];
		}
		return array_values(array_filter($decoded, 'is_string'));
	}
}
