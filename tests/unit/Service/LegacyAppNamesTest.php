<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Tests\Unit\Service;

use OCA\Office\Service\LegacyAppNames;
use OCP\App\IAppManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class LegacyAppNamesTest extends TestCase {
	/** @return array<string, array{string, ?array<string, mixed>, string}> */
	public static function names(): array {
		return [
			'its own name' => ['richdocuments', ['name' => 'Collabora Online'], 'Collabora Online (richdocuments)'],
			// eurooffice-nextcloud's info.xml name is this product's own.
			'named Nextcloud Office' => ['eurooffice', ['name' => 'Nextcloud Office'], 'eurooffice (Euro-Office connector)'],
			'an older richdocuments named Nextcloud Office' => ['richdocuments', ['name' => 'Nextcloud Office'], 'richdocuments (Collabora Online connector)'],
			// The app's folder is gone, so its info.xml with it.
			'no info.xml' => ['onlyoffice', null, 'onlyoffice (ONLYOFFICE connector)'],
			'an empty name' => ['officeonline', ['name' => ''], 'officeonline (Office Online connector)'],
		];
	}

	/** @param ?array<string, mixed> $info */
	#[DataProvider('names')]
	public function testNamesALegacyAppForAnAdmin(string $appId, ?array $info, string $label): void {
		$appManager = $this->createStub(IAppManager::class);
		$appManager->method('getAppInfo')->willReturn($info);

		$this->assertSame($label, (new LegacyAppNames($appManager))->label($appId));
	}

	public function testListsSeveral(): void {
		$appManager = $this->createStub(IAppManager::class);
		$appManager->method('getAppInfo')->willReturnCallback(static fn (string $id): ?array => $id === 'richdocuments' ? ['name' => 'Collabora Online'] : ['name' => 'Nextcloud Office']);

		$this->assertSame('Collabora Online (richdocuments), eurooffice (Euro-Office connector)', (new LegacyAppNames($appManager))->list(['richdocuments', 'eurooffice']));
	}
}
