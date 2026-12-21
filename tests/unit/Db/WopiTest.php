<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Tests\Unit\Db;

use OCA\Office\Db\Wopi;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class WopiTest extends TestCase {
	/** @return array<string, array{?string, ?string, bool}> */
	public static function principals(): array {
		return [
			'a user, without a share' => [Wopi::PRINCIPAL_USER, null, true],
			'a link, through its share' => [Wopi::PRINCIPAL_LINK, 'shareTok', true],
			'a user, with a share' => [Wopi::PRINCIPAL_USER, 'shareTok', false],
			'a link, without a share' => [Wopi::PRINCIPAL_LINK, null, false],
			'nobody' => [null, null, false],
			'nobody, with a share' => [null, 'shareTok', false],
			'an unknown principal' => ['group', null, false],
		];
	}

	/** A session says who opened it, and its share token agrees, or it isn't honoured. */
	#[DataProvider('principals')]
	public function testASessionIsHonouredOnlyIfItsPrincipalAndShareAgree(?string $principal, ?string $shareToken, bool $valid): void {
		$wopi = Wopi::fromParams(['principal' => $principal, 'shareToken' => $shareToken]);

		$this->assertSame($valid, $wopi->hasValidPrincipal());
	}
}
