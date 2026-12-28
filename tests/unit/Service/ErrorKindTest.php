<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Tests\Unit\Service;

use OCA\Office\Service\ErrorKind;
use OCP\Files\NotFoundException;
use OCP\Lock\LockedException;
use PHPUnit\Framework\TestCase;

final class ErrorKindTest extends TestCase {
	public function testItNamesTheErrorAndItsCausesButNoPath(): void {
		$first = new \RuntimeException('/alice/files/plan.odt');
		$cause = new NotFoundException('/alice/files/plan.odt', previous: $first);
		$error = new LockedException('files/plan.odt', $cause);

		$this->assertSame(
			'OCP\Lock\LockedException (ErrorKindTest.php:' . $error->getLine() . '), caused by OCP\Files\NotFoundException (ErrorKindTest.php:' . $cause->getLine() . '), caused by RuntimeException (ErrorKindTest.php:' . $first->getLine() . ')',
			ErrorKind::of($error),
		);
	}
}
