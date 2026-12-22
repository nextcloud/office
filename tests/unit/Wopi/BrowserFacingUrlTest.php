<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Tests\Unit\Wopi;

use OCA\Office\Wopi\BrowserFacingUrl;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class BrowserFacingUrlTest extends TestCase {
	/** @return array<string, array{string, string, string, ?string}> */
	public static function links(): array {
		return [
			'at the root' => ['https://cloud.example/', '', '/index.php/apps/office/open?fileId=8', 'https://cloud.example/index.php/apps/office/open?fileId=8'],
			'without /index.php' => ['https://cloud.example/', '', '/apps/office/open?fileId=8', 'https://cloud.example/index.php/apps/office/open?fileId=8'],
			'under a web root' => ['https://cloud.example/nc/', '/nc', '/nc/index.php/apps/office/open', 'https://cloud.example/nc/index.php/apps/office/open'],
			'the browser sees a web root the editor server does not' => ['https://cloud.example/nc/', '', '/index.php/apps/office/open', 'https://cloud.example/nc/index.php/apps/office/open'],
			'no address' => ['', '', '/index.php/apps/office/open', null],
			'not a web address' => ['javascript:alert(1)//', '', '/index.php/apps/office/open', null],
		];
	}

	#[DataProvider('links')]
	public function testBuildsTheLinkOnTheBrowsersAddress(string $serverHost, string $webroot, string $path, ?string $expected): void {
		$this->assertSame($expected, BrowserFacingUrl::build($serverHost, $webroot, $path));
	}
}
