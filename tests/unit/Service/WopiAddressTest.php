<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Tests\Unit\Service;

use OCA\Office\Tests\Unit\Support\WopiAddresses;
use OCP\IURLGenerator;
use PHPUnit\Framework\TestCase;

final class WopiAddressTest extends TestCase {
	use WopiAddresses;

	public function testAFileIsNamedByItsIdAndTheServersInstanceId(): void {
		$this->assertSame('82_ocinst', $this->wopiAddress()->id(82));
		$this->assertSame('82_ocother', $this->wopiAddress(instanceId: 'ocother')->id(82), 'two servers, one editor: two names');
	}

	public function testTheAddressIsCheckFileInfosRouteForThatName(): void {
		$urlGenerator = $this->createMock(IURLGenerator::class);
		$urlGenerator->expects($this->once())->method('linkToRouteAbsolute')
			->with('office.wopi.checkFileInfo', ['fileId' => '82_ocinst'])
			->willReturn('https://nc.local/index.php/apps/office/wopi/files/82_ocinst');

		$this->assertSame('https://nc.local/index.php/apps/office/wopi/files/82_ocinst', $this->wopiAddress($urlGenerator)->url(82));
	}

	public function testAServerWithoutAnInstanceIdHasNoAddressRatherThanHalfOfOne(): void {
		$urlGenerator = $this->createMock(IURLGenerator::class);
		$urlGenerator->expects($this->never())->method('linkToRouteAbsolute');

		$this->expectException(\RuntimeException::class);
		$this->expectExceptionMessage('instanceid');

		$this->wopiAddress($urlGenerator, '')->url(82);
	}
}
