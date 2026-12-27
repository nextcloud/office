<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Tests\Unit\SetupCheck;

use OCA\Office\Service\EncryptionMode;
use OCA\Office\SetupCheck\PerUserEncryptionKeys;
use OCP\Encryption\IManager as IEncryptionManager;
use OCP\IAppConfig;
use OCP\IL10N;
use OCP\SetupCheck\SetupResult;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PerUserEncryptionKeysTest extends TestCase {
	/** @return array<string, array{bool, bool, string}> */
	public static function encryptionModes(): array {
		return [
			'no encryption' => [false, true, SetupResult::SUCCESS],
			// Encryption turned off after it ran with per-user keys: the app's setting stays behind.
			'no encryption, per-user keys before' => [false, false, SetupResult::SUCCESS],
			'encryption with the master key' => [true, true, SetupResult::SUCCESS],
			'encryption with per-user keys' => [true, false, SetupResult::WARNING],
		];
	}

	#[DataProvider('encryptionModes')]
	public function testTheCheckWarnsOnlyAboutPerUserKeys(bool $enabled, bool $masterKey, string $severity): void {
		$check = $this->check($enabled, $masterKey, 'https://editor.example');
		$result = $check->run();

		$this->assertSame('office', $check->getCategory());
		$this->assertSame($severity, $result->getSeverity());
		if ($severity === SetupResult::WARNING) {
			$this->assertSame('Encryption uses per-user keys. When the owner of a document, or someone it is shared with, saves it through Nextcloud Office, all its earlier versions can become unreadable. The document itself is not affected.', $result->getDescription());
			$this->assertNull($result->getLinkToDoc());
		}
	}

	public function testTheCheckPassesWithoutAnEditorServer(): void {
		$result = $this->check(true, false, '')->run();

		$this->assertSame(SetupResult::SUCCESS, $result->getSeverity());
		$this->assertNull($result->getDescription());
	}

	private function check(bool $enabled, bool $masterKey, string $editorUrl): PerUserEncryptionKeys {
		$encryptionManager = $this->createMock(IEncryptionManager::class);
		$encryptionManager->method('isEnabled')->willReturn($enabled);
		$encryptionConfig = $this->createMock(IAppConfig::class);
		$encryptionConfig->method('getValueBool')->with('encryption', 'useMasterKey', true)->willReturn($masterKey);
		$officeConfig = $this->createMock(IAppConfig::class);
		$officeConfig->method('getValueString')->with('office', 'wopi_url', '')->willReturn($editorUrl);
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnArgument(0);

		return new PerUserEncryptionKeys($l10n, new EncryptionMode($encryptionManager, $encryptionConfig), $officeConfig);
	}
}
