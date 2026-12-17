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
		$decoy = StubEditor::start();
		try {
			// The decoy listens on the same machine, under a host name other than the editor's.
			$decoyUrl = str_replace('127.0.0.1', 'localhost', $decoy->url) . '/hit.php';
			try {
				Server::get(EditorServerClient::class)->fetch(static::$editor->url, '/hosting/redirect.php?to=' . rawurlencode($decoyUrl), self::CAP);
				$this->fail('The redirect to another host was followed');
			} catch (\RuntimeException $e) {
				$this->assertSame('The editor server redirected to another server', $e->getMessage());
			}
			$this->assertFalse($decoy->wasHit(), 'nothing reached the other host');
		} finally {
			$decoy->stop();
		}
	}

	public function testFollowsARedirectOnTheSameHost(): void {
		$document = Server::get(EditorServerClient::class)->fetch(
			static::$editor->url,
			'/hosting/redirect.php?to=' . rawurlencode(static::$editor->url . '/hosting/discovery'),
			self::CAP,
		);

		$this->assertStringContainsString('<wopi-discovery>', $document);
	}

	public function testStopsReadingACompressedAnswerOnceItInflatesPastTheCap(): void {
		// 8 MiB of zeros, a few KiB on the wire: only a limit on the inflated size stops it
		// while it is received, rather than after it has all been written out.
		$this->expectException(ResponseTooLargeException::class);

		Server::get(EditorServerClient::class)->fetch(static::$editor->url, '/hosting/gzip-bomb.php', self::CAP);
	}
}
