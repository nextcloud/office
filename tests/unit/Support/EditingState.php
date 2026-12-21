<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Tests\Unit\Support;

use OCA\Office\Http\EditingOffResponder;
use OCA\Office\Service\EditingAvailability;
use OCA\Office\Service\LegacyAppNames;
use OCP\App\IAppManager;
use OCP\IAppConfig;
use OCP\IConfig;
use OCP\IGroupManager;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\TestCase;

/**
 * The real EditingAvailability and EditingOffResponder over stubbed server APIs, for unit tests of
 * the classes that ask them. The fields can be changed after the objects are built, until the
 * first read: from then on every object built here answers from what was read, as the server's
 * app manager and app config answer from their cache for the rest of the request, and a change
 * fails the test rather than going unseen. A test of more than one request takes a state for each.
 */
final class EditingState {
	/** @var list<string> */
	public array $enabledApps = [];
	/** @var array<string, string> office app config */
	public array $officeConfig = ['wopi_url' => 'https://editor.example', 'editing_activated' => 'yes'];
	public ?string $userId = 'alice';
	public bool $isAdmin = false;
	public bool $devAlongside = false;

	public static function on(): self {
		return new self();
	}

	public static function off(): self {
		$state = new self();
		$state->enabledApps = ['richdocuments'];
		return $state;
	}

	/** @var ?array{list<string>, array<string, string>} enabled apps and office app config, as first read */
	private ?array $read = null;

	/** @return array{list<string>, array<string, string>} */
	private function cached(): array {
		$now = [$this->enabledApps, $this->officeConfig];
		$this->read ??= $now;
		if ($this->read !== $now) {
			throw new \LogicException('EditingState changed after it was read: the server would answer from what it read first. Use a new EditingState.');
		}
		return $this->read;
	}

	public function availability(): EditingAvailability {
		$appManager = $this->stub(IAppManager::class);
		$appManager->method('isEnabledForAnyone')->willReturnCallback(fn (string $id): bool => in_array($id, $this->cached()[0], true));
		$appConfig = $this->stub(IAppConfig::class);
		$appConfig->method('getValueString')->willReturnCallback(
			fn (string $app, string $key, string $default = ''): string => $app === 'office' ? ($this->cached()[1][$key] ?? $default) : $default,
		);
		$config = $this->stub(IConfig::class);
		$config->method('getSystemValueBool')->willReturnCallback(fn (): bool => $this->devAlongside);
		return new EditingAvailability($appManager, $appConfig, $config);
	}

	public function responder(): EditingOffResponder {
		$user = $this->stub(IUser::class);
		$user->method('getUID')->willReturnCallback(fn (): string => (string)$this->userId);
		$userSession = $this->stub(IUserSession::class);
		$userSession->method('getUser')->willReturnCallback(fn (): ?IUser => $this->userId === null ? null : $user);
		$groupManager = $this->stub(IGroupManager::class);
		$groupManager->method('isAdmin')->willReturnCallback(fn (string $uid): bool => $this->isAdmin && $uid === $this->userId);
		$urlGenerator = $this->stub(IURLGenerator::class);
		$urlGenerator->method('linkToRouteAbsolute')->willReturnCallback(
			static fn (string $route, array $params = []): string => 'https://cloud.example/index.php/f/' . (string)$params['fileid'],
		);
		$urlGenerator->method('linkToRoute')->willReturnCallback(
			static fn (string $route, array $params = []): string => match ($route) {
				'files.view.showFile' => '/index.php/f/' . (string)$params['fileid'],
				'files_sharing.sharecontroller.showShare' => '/index.php/s/' . (string)$params['token'],
				default => "/$route",
			},
		);
		return new EditingOffResponder($this->availability(), $this->names(), $userSession, $groupManager, $urlGenerator, $this->l10n());
	}

	/** richdocuments named as on Nextcloud 36, eurooffice as eurooffice-nextcloud names itself. */
	public function names(): LegacyAppNames {
		$appManager = $this->stub(IAppManager::class);
		$appManager->method('getAppInfo')->willReturnCallback(static fn (string $id): ?array => match ($id) {
			'richdocuments' => ['name' => 'Collabora Online'],
			'eurooffice' => ['name' => 'Nextcloud Office'],
			default => null,
		});
		return new LegacyAppNames($appManager);
	}

	/** Translates to the English text, with the parameters filled in. */
	public function l10n(): IL10N {
		$l10n = $this->stub(IL10N::class);
		$l10n->method('t')->willReturnCallback(static fn (string $text, array $params = []): string => vsprintf($text, $params));
		$l10n->method('n')->willReturnCallback(
			static fn (string $one, string $many, int $count, array $params = []): string => vsprintf($count === 1 ? $one : $many, $params),
		);
		return $l10n;
	}

	/**
	 * @template T of object
	 * @param class-string<T> $class
	 * @return T&\PHPUnit\Framework\MockObject\Stub
	 */
	private function stub(string $class): object {
		// TestCase::createStub is protected and static.
		return (new \ReflectionMethod(TestCase::class, 'createStub'))->invoke(null, $class);
	}
}
