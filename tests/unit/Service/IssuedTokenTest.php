<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Tests\Unit\Service;

use OCA\Office\Db\Wopi;
use OCA\Office\Service\IssuedToken;
use PHPUnit\Framework\TestCase;

final class IssuedTokenTest extends TestCase {
	/** Nextcloud's log serialiser reads an object argument with get_object_vars() from outside it. */
	public function testTheTokenIsNotAmongTheFieldsALogSerialiserReads(): void {
		$issued = new IssuedToken(new Wopi(), 'the-plain-access-token');

		$this->assertArrayNotHasKey('token', get_object_vars($issued));
		$this->assertStringNotContainsString('the-plain-access-token', print_r(get_object_vars($issued), true));
	}

	public function testTheTokenIsHandedOutOnRequest(): void {
		$this->assertSame('the-plain-access-token', (new IssuedToken(new Wopi(), 'the-plain-access-token'))->token());
	}
}
