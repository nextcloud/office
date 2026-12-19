<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Tests\Unit\Service;

use OCA\Office\Service\EditorLaunchSettingsResolver;
use OCP\App\IAppManager;
use OCP\Config\IUserConfig;
use OCP\IConfig;
use OCP\IUser;
use OCP\IUserSession;
use OCP\L10N\IFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class EditorLaunchSettingsResolverTest extends TestCase {
	/**
	 * @param array<string, string> $localesByLanguage what findLocale() answers for a language passed to it
	 */
	private function resolve(string $language = 'en', string $locale = 'en_US', ?string $enabledThemes = null, string $enforcedTheme = '', array $localesByLanguage = [], bool $themingEnabled = true): \OCA\Office\Service\EditorLaunchSettings {
		$factory = $this->createMock(IFactory::class);
		$factory->method('findLanguage')->willReturn($language);
		$factory->method('findLocale')->willReturnCallback(static fn (?string $lang = null): string => $localesByLanguage[$lang ?? ''] ?? $locale);
		$config = $this->createMock(IConfig::class);
		$config->method('getSystemValueString')->willReturnCallback(
			static fn (string $key, string $default = ''): string => $key === 'enforce_theme' ? $enforcedTheme : $default,
		);
		$userSession = $this->createMock(IUserSession::class);
		$userConfig = $this->createMock(IUserConfig::class);
		if ($enabledThemes !== null) {
			$user = $this->createMock(IUser::class);
			$user->method('getUID')->willReturn('alice');
			$userSession->method('getUser')->willReturn($user);
			$userConfig->method('getValueString')->willReturnCallback(
				static fn (string $uid, string $app, string $key): string => $uid === 'alice' && $app === 'theming' && $key === 'enabled-themes' ? $enabledThemes : '',
			);
		}
		$appManager = $this->createMock(IAppManager::class);
		$appManager->method('isEnabledForUser')->willReturnCallback(static fn (string $app): bool => $app === 'theming' && $themingEnabled);
		return (new EditorLaunchSettingsResolver($factory, $userSession, $userConfig, $config, $appManager))->forCurrentRequest();
	}

	/** @return array<string, array{string, ?string}> */
	public static function languages(): array {
		return [
			'a language' => ['de', 'de'],
			'with a country, case kept' => ['de_DE', 'de-DE'],
			'with a script' => ['sr_Latn_RS', 'sr-Latn-RS'],
			'a variant the editor can\'t name' => ['sr@latin', null],
			'markup' => ['de"><x', null],
			'with a line break after it' => ["de\n", null],
			'empty' => ['', null],
		];
	}

	#[DataProvider('languages')]
	public function testTakesTheLanguageNextcloudUsesInTheEditorsForm(string $nextcloud, ?string $editor): void {
		$this->assertSame($editor, $this->resolve(language: $nextcloud)->language);
	}

	/** @return array<string, array{string, ?string}> */
	public static function locales(): array {
		return [
			'a country' => ['de_AT', 'de-AT'],
			'a numeric region' => ['es_419', 'es-419'],
			'English, Europe' => ['en_150', 'en-150'],
			'English, world' => ['en_001', 'en-001'],
			'a two-digit region' => ['en_15', null],
		];
	}

	#[DataProvider('locales')]
	public function testTakesTheRegionFromTheLocale(string $locale, ?string $region): void {
		$this->assertSame($region, $this->resolve(locale: $locale)->region);
	}

	/** @return array<string, array{string, ?string}> */
	public static function themes(): array {
		return [
			'dark' => ['["dark"]', '2'],
			'dark high contrast' => ['["dark-highcontrast"]', '2'],
			'light' => ['["light"]', '1'],
			'light high contrast' => ['["light-highcontrast"]', '1'],
			'after a font theme' => ['["opendyslexic","dark"]', '2'],
			'following the system' => ['["default"]', null],
			'none chosen' => ['', null],
			'not a list' => ['{"theme":"dark"}', null],
		];
	}

	#[DataProvider('themes')]
	public function testTakesTheFirstThemeWithAnEditorCounterpart(string $enabledThemes, ?string $themeId): void {
		$this->assertSame($themeId, $this->resolve(enabledThemes: $enabledThemes)->theme);
	}

	public function testKnowsNoThemeWithoutAUser(): void {
		$this->assertNull($this->resolve()->theme);
	}

	public function testAsksForTheLocaleOfTheLanguageInUse(): void {
		// A visitor with no locale of their own: Nextcloud's pages pass the language.
		$this->assertSame('fr', $this->resolve(language: 'fr', localesByLanguage: ['fr' => 'fr'])->region);
	}

	public function testAThemeTheAdminEnforcesComesBeforeTheUsersOwn(): void {
		$this->assertSame('2', $this->resolve(enabledThemes: '["light"]', enforcedTheme: 'dark')->theme);
	}

	public function testAThemeTheAdminEnforcesAppliesToVisitorsWithoutAnAccount(): void {
		$this->assertSame('2', $this->resolve(enforcedTheme: 'dark')->theme);
	}

	public function testAnEnforcedThemeWithoutAnEditorCounterpartLeavesTheUsersOwn(): void {
		$this->assertSame('2', $this->resolve(enabledThemes: '["dark"]', enforcedTheme: 'opendyslexic')->theme);
	}

	public function testSendsNoThemeWithTheThemingAppDisabled(): void {
		// Nextcloud then shows no theme either.
		$this->assertNull($this->resolve(enabledThemes: '["dark"]', enforcedTheme: 'dark', themingEnabled: false)->theme);
	}
}
