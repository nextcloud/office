<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Tests\Unit\Service;

use OCA\Office\Service\DiscoveryService;
use OCA\Office\Service\EditorActionChooser;
use OCA\Office\Wopi\Rights;
use OCA\Office\Wopi\WopiRight;
use OCP\IRequest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class EditorActionChooserTest extends TestCase {
	private const DESKTOP = 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36';
	private const ANDROID_PHONE = 'Mozilla/5.0 (Linux; Android 14; Pixel 8) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Mobile Safari/537.36';
	private const ANDROID_TABLET = 'Mozilla/5.0 (Linux; Android 14; SM-X710) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36';
	private const IPHONE = 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_1 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.1 Mobile/15E148 Safari/604.1';
	private const IPAD = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.1 Safari/605.1.15';
	private const NEXTCLOUD_ANDROID = 'Mozilla/5.0 (Android) Nextcloud-android/33.0.0';
	private const NEXTCLOUD_IOS = 'Mozilla/5.0 (iOS) Nextcloud-iOS/7.0.0';

	private const EURO_OFFICE = ['edit', 'view', 'mobileEdit', 'mobileView'];
	// Collabora's discovery has no mobile actions.
	private const NO_MOBILE = ['edit', 'view'];

	/** @return array<string, array{bool, string, list<string>, ?string}> */
	public static function sessions(): array {
		return [
			'can write, desktop' => [true, self::DESKTOP, self::EURO_OFFICE, 'edit'],
			'read only, desktop' => [false, self::DESKTOP, self::EURO_OFFICE, 'view'],
			'read only, no view action' => [false, self::DESKTOP, ['edit'], 'edit'],
			'can write, no edit action' => [true, self::DESKTOP, ['view'], 'view'],
			'can write, Android phone' => [true, self::ANDROID_PHONE, self::EURO_OFFICE, 'mobileEdit'],
			'read only, iPhone' => [false, self::IPHONE, self::EURO_OFFICE, 'mobileView'],
			'can write, phone, no mobile actions' => [true, self::ANDROID_PHONE, self::NO_MOBILE, 'edit'],
			'read only, phone, no mobile actions' => [false, self::IPHONE, self::NO_MOBILE, 'view'],
			'can write, Android tablet' => [true, self::ANDROID_TABLET, self::EURO_OFFICE, 'edit'],
			'can write, iPad' => [true, self::IPAD, self::EURO_OFFICE, 'edit'],
			'can write, Nextcloud Android app' => [true, self::NEXTCLOUD_ANDROID, self::EURO_OFFICE, 'mobileEdit'],
			'read only, Nextcloud iOS app' => [false, self::NEXTCLOUD_IOS, self::EURO_OFFICE, 'mobileView'],
			'no user agent' => [true, '', self::EURO_OFFICE, 'edit'],
			'read only, iPhone, no mobile view' => [false, self::IPHONE, ['edit', 'view', 'mobileEdit'], 'view'],
			'can write, Android phone, no mobile edit' => [true, self::ANDROID_PHONE, ['edit', 'view', 'mobileView'], 'edit'],
			'read only, iPhone, edit only' => [false, self::IPHONE, ['edit'], 'edit'],
			'nothing offered' => [true, self::DESKTOP, [], null],
		];
	}

	/** @param list<string> $offered the actions discovery has for the extension */
	#[DataProvider('sessions')]
	public function testOpensTheFirstOfferedActionInTheSessionsOrder(bool $canWrite, string $userAgent, array $offered, ?string $expected): void {
		$rights = $canWrite ? Rights::of(WopiRight::Read, WopiRight::Write) : Rights::of(WopiRight::Read);

		$urlsrc = (new EditorActionChooser($this->request($userAgent), $this->discovery($offered)))->urlSrc('docx', $rights);

		$this->assertSame($expected === null ? null : 'urlsrc:' . $expected, $urlsrc);
	}

	/** Matches as core's Request::isUserAgent does: any of the patterns against the header. */
	private function request(string $userAgent): IRequest {
		$request = $this->createMock(IRequest::class);
		$request->method('isUserAgent')->willReturnCallback(static function (array $patterns) use ($userAgent): bool {
			if ($userAgent === '') {
				return false;
			}
			foreach ($patterns as $pattern) {
				if (preg_match($pattern, $userAgent) === 1) {
					return true;
				}
			}
			return false;
		});
		return $request;
	}

	/** @param list<string> $offered */
	private function discovery(array $offered): DiscoveryService {
		$discovery = $this->createMock(DiscoveryService::class);
		$discovery->method('getUrlSrc')->willReturnCallback(
			static fn (string $extension, string $action): ?string => $extension === 'docx' && in_array($action, $offered, true) ? 'urlsrc:' . $action : null,
		);
		return $discovery;
	}
}
