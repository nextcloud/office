<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Tests\Integration;

use OCA\Office\Service\EditorServerClient;
use OCP\Http\Client\ResponseTooLargeException;
use OCP\Server;

/**
 * Requests to the editor server through Nextcloud's own HTTP client: which redirects it
 * follows, and where it stops reading a compressed answer.
 */
final class EditorServerClientTest extends IntegrationTestCase {
	private const int CAP = 1024 * 1024;

	public function testRefusesARedirectToAnotherHost(): void {
		// The same server and port under another host name, so only the host differs.
		$otherHost = str_replace('127.0.0.1', 'localhost', static::$editor->url) . '/hit.php';
		try {
			Server::get(EditorServerClient::class)->fetch(static::$editor->url, '/hosting/redirect.php?to=' . rawurlencode($otherHost), self::CAP);
			$this->fail('The redirect to another host was followed');
		} catch (\RuntimeException $e) {
			$this->assertSame('The editor server redirected to another server', $e->getMessage());
		}
		$this->assertFalse(static::$editor->wasHit(), 'nothing was requested from the other host');
	}

	public function testFollowsARedirectOnTheSameHost(): void {
		$document = Server::get(EditorServerClient::class)->fetch(
			static::$editor->url,
			'/hosting/redirect.php?to=' . rawurlencode(static::$editor->url . '/hosting/discovery'),
			self::CAP,
		);

		$this->assertStringContainsString('<wopi-discovery>', $document);
	}

	public function testRefusesACompressedAnswerThatInflatesPastTheCap(): void {
		// 8 MiB of zeros, a few KiB on the wire. ResponseTooLargeException comes from Nextcloud's
		// limit on the inflated size; the capped read in fetch() would throw LengthException.
		$this->expectException(ResponseTooLargeException::class);

		Server::get(EditorServerClient::class)->fetch(static::$editor->url, '/hosting/gzip-bomb.php', self::CAP);
	}

	public function testRefusesAnAnswerLargerOnTheWireThanTheCapThatInflatesToNothing(): void {
		// About 4 MiB of empty deflate blocks: the inflated size never grows, so only the count of
		// bytes on the wire refuses it; without that the fetch returns an empty document.
		$this->expectException(\LengthException::class);
		$this->expectExceptionMessage('on the wire');

		Server::get(EditorServerClient::class)->fetch(static::$editor->url, '/hosting/empty-blocks.php', self::CAP);
	}
}
