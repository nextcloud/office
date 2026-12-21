<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Tests\Integration;

use OC\Installer;
use OCA\Office\Service\EditingAvailability;
use OCP\App\AppPathNotFoundException;
use OCP\App\IAppManager;
use OCP\IAppConfig;
use OCP\Server;

/**
 * Stand-ins for the legacy apps (tests/fixtures/legacy-apps, info.xml only, or another fixture
 * folder holding one by the same id): placed in the apps folder, installed and enabled the way
 * `occ app:enable` does it, and removed again. An id that's
 * installed in any apps root, or has app config, belongs to a real app and is left alone: the
 * test is skipped.
 */
trait LegacyAppStandIns {
	/** @var list<string> stand-in apps this class placed */
	private static array $placed = [];
	/** @var array<string, string> the fixture folder each placed stand-in came from */
	private static array $placedFrom = [];

	/**
	 * For tests that activate office or count enabled legacy apps: activating disables every
	 * enabled one, so a real one must not be there.
	 */
	private function skipIfARealLegacyAppIsEnabled(): void {
		$real = array_diff(Server::get(EditingAvailability::class)->enabledLegacyApps(), self::$placed);
		if ($real !== []) {
			$this->markTestSkipped('A real legacy app is enabled on this server: ' . implode(', ', $real));
		}
	}

	private function enableStandIn(string $appId, string $fixtures = 'legacy-apps'): void {
		$this->placeStandIn($appId, $fixtures);
		Server::get(Installer::class)->installApp($appId);
		Server::get(IAppManager::class)->enableApp($appId);
	}

	private function placeStandIn(string $appId, string $fixtures = 'legacy-apps'): void {
		if (in_array($appId, self::$placed, true)) {
			// A variant's code is autoloaded under its own namespace, registered once per process
			// when the app is first loaded: another variant's can't be swapped in.
			if (self::$placedFrom[$appId] !== $fixtures) {
				$this->fail("$appId was placed from " . self::$placedFrom[$appId] . " in this class; place $fixtures in a test class of its own");
			}
			return;
		}
		try {
			$path = Server::get(IAppManager::class)->getAppPath($appId, true);
			$this->markTestSkipped("$appId is installed at $path, so the stand-in can't be placed");
		} catch (AppPathNotFoundException) {
		}
		if (Server::get(IAppConfig::class)->getKeys($appId) !== []) {
			$this->markTestSkipped("$appId has app config on this server, so the stand-in can't be placed");
		}
		self::copyTree(__DIR__ . "/../fixtures/$fixtures/$appId", self::appsRoot() . '/' . $appId);
		if (self::$placed === []) {
			// Also when the process dies mid-class: an enabled stand-in would switch editing off
			// for every test class after this one.
			register_shutdown_function(static fn () => self::removeStandIns());
		}
		self::$placed[] = $appId;
		self::$placedFrom[$appId] = $fixtures;
	}

	private static function disableStandIns(): void {
		foreach (self::$placed as $appId) {
			try {
				Server::get(IAppManager::class)->disableApp($appId);
			} catch (\Throwable) {
				// A stand-in made to fail its disable: disableApp marks it disabled before it dies.
			}
		}
	}

	private static function removeStandIns(): void {
		self::disableStandIns();
		$appConfig = Server::get(IAppConfig::class);
		foreach (self::$placed as $appId) {
			$appConfig->deleteApp($appId);
			self::removeTree(self::appsRoot() . '/' . $appId);
		}
		self::$placed = [];
		self::$placedFrom = [];
	}

	private static function copyTree(string $from, string $to): void {
		mkdir($to, 0755, true);
		foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($from, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::SELF_FIRST) as $item) {
			$target = $to . '/' . substr($item->getPathname(), strlen($from) + 1);
			$item->isDir() ? mkdir($target, 0755) : copy($item->getPathname(), $target);
		}
	}

	private static function removeTree(string $dir): void {
		if (!is_dir($dir)) {
			return;
		}
		foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $item) {
			$item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
		}
		rmdir($dir);
	}

	private static function appsRoot(): string {
		foreach (\OC::$APPSROOTS as $root) {
			if (($root['writable'] ?? false) === true) {
				return $root['path'];
			}
		}
		return \OC::$SERVERROOT . '/apps';
	}
}
