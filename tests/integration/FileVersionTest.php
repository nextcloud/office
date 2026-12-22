<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * An editor keeps its copy of a document while the Version stays the same, so Version changes with
 * every write, however quickly they follow each other, and with nothing else.
 */

namespace OCA\Office\Tests\Integration;

use OCP\Files\File;
use Psr\Http\Message\ResponseInterface;

final class FileVersionTest extends ScenarioTestCase {
	/** @return array<string, array{string}> */
	public static function sessions(): array {
		return ['owner' => ['owner'], 'recipient' => ['recipient'], 'guest on a link' => ['guest']];
	}

	/** @dataProvider sessions */
	public function testEverySaveGivesANewVersionThatTheNextCheckFileInfoRepeats(string $who): void {
		$file = $this->upload($this->u1, 'template.odt', '/saves.odt');
		$session = match ($who) {
			'owner' => $this->open($this->u1, $file, EditorProfile::euroOffice()),
			'recipient' => $this->openAsRecipient($file),
			'guest' => $this->openShare((string)$this->share($this->u1, ['path' => '/saves.odt', 'shareType' => 3, 'permissions' => 3])['token'], EditorProfile::euroOffice()),
		};
		$seen = [$this->version($session)];
		$session->lock();

		// Same size, and at least two of them in the same second.
		foreach (['one', 'two', 'six', 'ten'] as $content) {
			$saved = $session->putFile($content);
			$this->assertStatus(200, $saved, 'PutFile');
			$version = $saved->getHeaderLine('X-WOPI-ItemVersion');
			$this->assertNotContains($version, $seen, 'a save gives a Version not seen before');
			$this->assertSame($version, $this->version($session), 'CheckFileInfo repeats the Version PutFile answered');
			$seen[] = $version;
		}
	}

	public function testAWriteOutsideTheEditorThatKeepsTimeAndSizeChangesVersion(): void {
		$file = $this->upload($this->u1, 'template.odt', '/outside.odt');
		$session = $this->open($this->u1, $file, EditorProfile::euroOffice());
		$this->put('/outside.odt', 'one', 1_700_000_000);
		$before = $this->version($session);

		$this->put('/outside.odt', 'two', 1_700_000_000);

		$this->assertNotSame($before, $this->version($session));
	}

	/** Restoring sets the file back to that version's time and size, so the same pair comes round again. */
	public function testRestoringAnOlderVersionChangesVersionEachTime(): void {
		$file = $this->upload($this->u1, 'template.odt', '/restored.odt');
		$session = $this->open($this->u1, $file, EditorProfile::euroOffice());
		$this->put('/restored.odt', 'one', 1_700_000_000);
		$this->put('/restored.odt', 'two', 1_700_000_100);
		$seen = [$this->version($session)];

		foreach ([1_700_000_000, 1_700_000_100, 1_700_000_000] as $revision) {
			$this->dav('MOVE', '/remote.php/dav/versions/' . $this->u1 . '/versions/' . $file->getId() . '/' . $revision, 201, ['headers' => ['Destination' => self::baseUrl() . '/remote.php/dav/versions/' . $this->u1 . '/restore/target']]);
			$version = $this->version($session);
			$this->assertNotContains($version, $seen, 'restoring ' . $revision);
			$seen[] = $version;
		}
	}

	public function testLockingRenamingMovingAndFavouritesLeaveVersionAlone(): void {
		$file = $this->upload($this->u1, 'template.odt', '/kept.odt');
		$this->newFolder($this->u2, '/theirs');
		$this->share($this->u2, ['path' => '/theirs', 'shareType' => 0, 'shareWith' => $this->u1, 'permissions' => 15]);
		$session = $this->open($this->u1, $file, EditorProfile::euroOffice());
		$before = $this->version($session);
		$home = '/remote.php/dav/files/' . $this->u1;
		$steps = [
			'LOCK' => fn () => $this->assertStatus(200, $session->lock(), 'LOCK'),
			'UNLOCK' => fn () => $this->assertStatus(200, $session->unlock(), 'UNLOCK'),
			'favourite' => fn () => $this->dav('PROPPATCH', $home . '/kept.odt', 207, ['body' => '<?xml version="1.0"?><d:propertyupdate xmlns:d="DAV:" xmlns:oc="http://owncloud.org/ns"><d:set><d:prop><oc:favorite>1</oc:favorite></d:prop></d:set></d:propertyupdate>']),
			'rename' => fn () => $this->dav('MOVE', $home . '/kept.odt', 201, ['headers' => ['Destination' => self::baseUrl() . $home . '/renamed.odt']]),
			"move to another user's storage" => fn () => $this->dav('MOVE', $home . '/renamed.odt', 201, ['headers' => ['Destination' => self::baseUrl() . $home . '/theirs/moved.odt']]),
		];
		foreach ($steps as $what => $step) {
			$step();
			$this->assertSame($before, $this->version($session), $what);
		}
	}

	private function openAsRecipient(File $file): WopiSession {
		$this->share($this->u1, ['path' => '/' . $file->getName(), 'shareType' => 0, 'shareWith' => $this->u2, 'permissions' => 19]);
		return $this->open($this->u2, $file, EditorProfile::euroOffice());
	}

	private function version(WopiSession $session): string {
		$response = $session->checkFileInfo();
		$this->assertStatus(200, $response, 'CheckFileInfo');
		return (string)json_decode((string)$response->getBody(), true, flags: JSON_THROW_ON_ERROR)['Version'];
	}

	private function put(string $path, string $content, int $mtime): void {
		$this->dav('PUT', '/remote.php/dav/files/' . $this->u1 . $path, 204, ['headers' => ['X-OC-Mtime' => (string)$mtime], 'body' => $content]);
	}

	/** @param array<string, mixed> $options */
	private function dav(string $method, string $path, int $expected, array $options): ResponseInterface {
		$response = static::$http->request($method, $path, ['auth' => [$this->u1, self::PASSWORD], ...$options]);
		$this->assertStatus($expected, $response, $method . ' ' . $path);
		return $response;
	}
}
