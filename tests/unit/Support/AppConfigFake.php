<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Tests\Unit\Support;

use OCP\IAppConfig;
use PHPUnit\Framework\MockObject\MockObject;

/**
 * An in-memory IAppConfig for office's own keys. Like Nextcloud's, a lazy value isn't returned
 * to a read without `lazy`. $appConfigWrites counts the writes that changed a value.
 */
trait AppConfigFake {
	/** @var array<string, mixed> */
	protected array $appConfigValues = [];
	/** @var array<string, bool> */
	protected array $appConfigLazy = [];
	protected int $appConfigWrites = 0;

	protected function fakeAppConfig(): IAppConfig&MockObject {
		$appConfig = $this->createMock(IAppConfig::class);
		$read = fn (string $key, mixed $default, bool $lazy): mixed
			=> !array_key_exists($key, $this->appConfigValues) || (($this->appConfigLazy[$key] ?? false) && !$lazy) ? $default : $this->appConfigValues[$key];
		$write = function (string $app, string $key, mixed $value, bool $lazy = false): bool {
			if (($this->appConfigValues[$key] ?? null) === $value && ($this->appConfigLazy[$key] ?? false) === $lazy) {
				return false;
			}
			$this->appConfigValues[$key] = $value;
			$this->appConfigLazy[$key] = $lazy;
			$this->appConfigWrites++;
			return true;
		};
		$appConfig->method('getValueString')->willReturnCallback(
			fn (string $app, string $key, string $default = '', bool $lazy = false): string => (string)$read($key, $default, $lazy),
		);
		$appConfig->method('getValueInt')->willReturnCallback(
			fn (string $app, string $key, int $default = 0, bool $lazy = false): int => (int)$read($key, $default, $lazy),
		);
		$appConfig->method('getValueArray')->willReturnCallback(
			fn (string $app, string $key, array $default = [], bool $lazy = false): array => (array)$read($key, $default, $lazy),
		);
		$appConfig->method('setValueString')->willReturnCallback($write);
		$appConfig->method('setValueInt')->willReturnCallback($write);
		$appConfig->method('setValueArray')->willReturnCallback($write);
		$appConfig->method('deleteKey')->willReturnCallback(function (string $app, string $key): void {
			unset($this->appConfigValues[$key], $this->appConfigLazy[$key]);
		});
		return $appConfig;
	}
}
