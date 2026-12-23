<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * The editor publishes a proof key (the StubEditor does), so the WOPI endpoints
 * take only requests it signed. Every other test signs through static::$http;
 * these send their own headers.
 */

namespace OCA\Office\Tests\Integration;

use GuzzleHttp\Client;
use OCA\Office\Db\WopiMapper;
use OCP\Server;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Http\Message\ResponseInterface;

class WopiProofTest extends IntegrationTestCase {
	private Client $unsigned;

	protected function setUp(): void {
		$this->unsigned = new Client(['base_uri' => self::baseUrl(), 'http_errors' => false]);
	}

	/**
	 * @return array{0: string, 1: string} token and request path
	 */
	private function tokenForNewFile(string $name): array {
		$file = $this->createTestFile($name);
		$token = $this->generateToken($file)->token();

		return [$token, $this->wopiFilesUrl($file->getId(), $token)];
	}

	private function assertProofRefused(ResponseInterface $response): void {
		$this->assertSame(500, $response->getStatusCode());
		// Office's refusal answers with an empty list; a crash's 500 doesn't.
		$this->assertSame('[]', (string)$response->getBody());
	}

	public function testSignedRequestIsAccepted(): void {
		[$token, $path] = $this->tokenForNewFile('proof-signed.docx');

		$response = $this->unsigned->get($path, [
			'headers' => static::$editor->proofHeaders($token, self::baseUrl() . $path),
		]);

		$this->assertSame(200, $response->getStatusCode());
	}

	public function testUnsignedRequestIsRejected(): void {
		[, $path] = $this->tokenForNewFile('proof-unsigned.docx');

		$this->assertProofRefused($this->unsigned->get($path));
	}

	public function testRequestSignedWithAnotherKeyIsRejected(): void {
		[$token, $path] = $this->tokenForNewFile('proof-other-key.docx');

		$response = $this->unsigned->get($path, [
			'headers' => static::$editor->proofHeaders($token, self::baseUrl() . $path, key: StubEditor::newKey()),
		]);

		$this->assertProofRefused($response);
	}

	public function testProofOlderThan20MinutesIsRejected(): void {
		[$token, $path] = $this->tokenForNewFile('proof-stale.docx');

		$response = $this->unsigned->get($path, [
			'headers' => static::$editor->proofHeaders($token, self::baseUrl() . $path, unixTime: time() - 21 * 60),
		]);

		$this->assertProofRefused($response);
	}

	public function testProofForOneFileDoesNotOpenAnother(): void {
		[$token, $path] = $this->tokenForNewFile('proof-signed-for.docx');
		[$otherToken, $otherPath] = $this->tokenForNewFile('proof-replayed-to.docx');

		$response = $this->unsigned->get($otherPath, [
			'headers' => static::$editor->proofHeaders($token, self::baseUrl() . $path),
		]);

		$this->assertNotSame($token, $otherToken);
		$this->assertProofRefused($response);
	}

	/**
	 * A request the editor didn't sign properly, for each way it can fail.
	 *
	 * @return array<string, string>
	 */
	private function badProofHeaders(string $proof, string $token, string $path): array {
		return match ($proof) {
			'unsigned' => [],
			'other key' => static::$editor->proofHeaders($token, self::baseUrl() . $path, key: StubEditor::newKey()),
			'stale' => static::$editor->proofHeaders($token, self::baseUrl() . $path, unixTime: time() - 21 * 60),
		};
	}

	/** @return array<string, array{string}> */
	public static function badProofs(): array {
		return [
			'unsigned' => ['unsigned'],
			'signed with another key' => ['other key'],
			'older than 20 minutes' => ['stale'],
		];
	}

	#[DataProvider('badProofs')]
	public function testAnUnknownTokenIs401WhateverItsProof(string $proof): void {
		$file = $this->createTestFile('proof-unknown-token.docx');
		$token = 'not-a-token-this-server-issued';
		$path = $this->wopiFilesUrl($file->getId(), $token);

		$this->assertSame(401, $this->unsigned->get($path, ['headers' => $this->badProofHeaders($proof, $token, $path)])->getStatusCode());
	}

	#[DataProvider('badProofs')]
	public function testAnExpiredTokenIs401WhateverItsProof(string $proof): void {
		[$token, $path] = $this->tokenForNewFile('proof-expired-token.docx');
		$mapper = Server::get(WopiMapper::class);
		$row = $mapper->getWopiForToken($token);
		$row->setExpiry(time() - 60);
		$mapper->update($row);

		$this->assertSame(401, $this->unsigned->get($path, ['headers' => $this->badProofHeaders($proof, $token, $path)])->getStatusCode());
	}

	#[DataProvider('badProofs')]
	public function testARequestWithoutATokenIs401WhateverItsProof(string $proof): void {
		$file = $this->createTestFile('proof-no-token.docx');
		$path = '/index.php/apps/office/wopi/files/' . $this->wopiFileId($file->getId());

		$this->assertSame(401, $this->unsigned->get($path, ['headers' => $this->badProofHeaders($proof, '', $path)])->getStatusCode());
	}
}
