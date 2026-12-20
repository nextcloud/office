<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Tests\Unit\Wopi;

use OCA\Office\Wopi\WopiOverride;
use OCA\Office\Wopi\WopiRight;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class WopiOverrideTest extends TestCase {
	/** @return array<string, array{string, WopiRight}> */
	public static function overrides(): array {
		return [
			'LOCK' => ['LOCK', WopiRight::Write],
			'REFRESH_LOCK' => ['REFRESH_LOCK', WopiRight::Write],
			'UNLOCK' => ['UNLOCK', WopiRight::Write],
			'GET_LOCK' => ['GET_LOCK', WopiRight::Read],
			'RENAME_FILE' => ['RENAME_FILE', WopiRight::Rename],
			'PUT_RELATIVE' => ['PUT_RELATIVE', WopiRight::WriteRelative],
		];
	}

	#[DataProvider('overrides')]
	public function testEachOverrideNeedsItsRight(string $header, WopiRight $right): void {
		$this->assertSame($right, WopiOverride::from($header)->requiredRight());
	}

	public function testTheTableListsNoOtherOverride(): void {
		$this->assertEqualsCanonicalizing(array_keys(self::overrides()), array_map(static fn (WopiOverride $o): string => $o->value, WopiOverride::cases()));
	}

	public function testPutAndUnsupportedOverridesAreNotInTheTable(): void {
		// PutFile carries X-WOPI-Override: PUT on its own route; PUT_USER_INFO isn't supported.
		$this->assertNull(WopiOverride::tryFrom('PUT'));
		$this->assertNull(WopiOverride::tryFrom('PUT_USER_INFO'));
		$this->assertNull(WopiOverride::tryFrom('lock'));
	}
}
