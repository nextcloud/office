<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Tests\Unit\SetupCheck;

use OCA\Office\SetupCheck\UrlForDisplay;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class UrlForDisplayTest extends TestCase {
	/** @return array<string, array{string, string}> */
	public static function urls(): array {
		return [
			'user and password' => ['https://admin:s3cret@nc.example.com/path?x=1', 'https://nc.example.com/path?x=1'],
			'a user name' => ['http://admin@eo:8080', 'http://eo:8080'],
			'an @ in the password' => ['https://a:p@ss@nc.example.com', 'https://nc.example.com'],
			'an @ in the query only' => ['https://nc.example.com/?mail=a@b', 'https://nc.example.com/?mail=a@b'],
			'an @ in the path only' => ['https://nc.example.com/@x', 'https://nc.example.com/@x'],
			'a URL with credentials in its query only' => ['https://nc.example.com/?next=http://a:b@x', 'https://nc.example.com/?next=http://a:b@x'],
			'no credentials' => ['http://eo', 'http://eo'],
			// occ takes any string; the checks quote it on the invalid-URL path too.
			'no scheme' => ['admin:x@nc.example.com', 'nc.example.com'],
			'no scheme, a user name' => ['admin@nc.example.com:8080/x', 'nc.example.com:8080/x'],
			'no scheme, an @ in the path only' => ['nc.example.com/@x', 'nc.example.com/@x'],
			'scheme-relative' => ['//admin:x@nc.example.com', '//nc.example.com'],
			'leading white space' => [" \thttp://admin:x@nc.example.com", " \thttp://nc.example.com"],
			'three slashes' => ['http:///admin:x@nc.example.com', 'http:///nc.example.com'],
			'a backslash' => ['http:/\\admin:x@nc.example.com', 'http:/\\nc.example.com'],
		];
	}

	#[DataProvider('urls')]
	public function testDropsTheUserNameAndPasswordOnly(string $url, string $shown): void {
		$this->assertSame($shown, UrlForDisplay::withoutCredentials($url));
	}
}
