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
			'IPv6, port, path, query and fragment' => ['http://u:p@[::1]:8080/x?y#z', 'http://[::1]:8080/x?y#z'],
			'upper-case scheme' => ['HTTPS://admin:x@nc.example.com', 'HTTPS://nc.example.com'],
		];
	}

	#[DataProvider('urls')]
	public function testShowsAnHttpUrlWithoutItsUserNameAndPassword(string $url, string $shown): void {
		$this->assertSame($shown, UrlForDisplay::of($url));
	}

	/**
	 * occ takes any string. A value that isn't an http or https URL with a host isn't shown at all:
	 * where its user info ends can't be told.
	 *
	 * @return array<string, array{string}>
	 */
	public static function invalidUrls(): array {
		return [
			'no scheme' => ['admin:s3cret@nc.example.com'],
			'scheme-relative' => ['//admin:s3cret@nc.example.com'],
			'leading white space' => [" \thttp://admin:s3cret@nc.example.com"],
			'a non-breaking space first' => ["\u{00A0}http://admin:s3cret@nc.example.com"],
			'three slashes' => ['http:///admin:s3cret@nc.example.com'],
			'a backslash' => ['http:/\\admin:s3cret@nc.example.com'],
			'a slash in the password' => ['http://admin:s3/cret@nc.example.com'],
			'a ? in the password' => ['http://admin:s3?cret@nc.example.com'],
			'a # in the password' => ['http://admin:s3#cret@nc.example.com'],
			'a space in the scheme' => ['ht tp://admin:s3cret@nc.example.com'],
			'no colon after the scheme' => ['http//admin:s3cret@nc.example.com'],
			'another scheme' => ['ftp://admin:s3cret@nc.example.com'],
			'no host' => ['https://'],
		];
	}

	#[DataProvider('invalidUrls')]
	public function testShowsNothingOfAValueThatIsNotAnHttpUrl(string $value): void {
		$this->assertSame('[invalid URL]', UrlForDisplay::of($value));
	}
}
