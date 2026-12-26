<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * Timed saves leave one version an hour, so that the versions app doesn't thin out the one from
 * before the session. What is checked is what the owner can restore, and what the list says of it.
 */

namespace OCA\Office\Tests\Integration;

use OCA\Files_Versions\Storage;
use OCP\App\IAppManager;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\IDBConnection;
use OCP\Server;
use PHPUnit\Framework\Attributes\DataProvider;

final class SessionVersionsTest extends ScenarioTestCase {
	/** @return array<string, array{string, int, list<string>}> who edits, how old the document is, and what can be restored after four saves */
	public static function sessions(): array {
		$cases = [];
		foreach (['owner', 'recipient', 'recipient of its folder', 'guest on a link'] as $who) {
			$cases[$who . ', changed half an hour before'] = [$who, 1800, ['before']];
			$cases[$who . ', changed two hours before'] = [$who, 7200, ['before', 'one']];
		}
		return $cases;
	}

	/**
	 * This also shows whether the versions app still sends CreateVersionEvent and takes no for an answer. The
	 * event isn't public API, and without it every save silently leaves a version again.
	 *
	 * @param list<string> $expected
	 */
	#[DataProvider('sessions')]
	public function testTimedSavesLeaveOneVersionAnHour(string $who, int $age, array $expected): void {
		$file = $this->document($age);
		$editor = $this->openAs($who, $file);

		$this->save($editor, 'one', 'two', 'three', 'four');

		$this->assertSame($expected, $this->restorable($file), 'if all four are there, look at what files_versions does before it stores a version (Storage::store())');
		$this->assertSame('four', $file->getContent());
		$author = match ($who) {
			'owner' => $this->u1,
			'guest on a link' => null,
			default => $this->u2,
		};
		$this->assertSame($author, $this->authors($file)[$this->mtime($file)] ?? null, 'whom the list names for the current content');
		$this->assertCount(count($expected) + 1, $this->authors($file), 'each version and the current content');
	}

	/** Without the rule, the versions app has deleted it by then: the calculation in the server is its own. */
	public function testTheVersionFromBeforeOutlivesALongSession(): void {
		$file = $this->document(1800);
		$editor = $this->openAs('owner', $file);

		for ($i = 1; $i <= 12; $i++) {
			$this->save($editor, 'save ' . $i);
			$this->letTimePass($file, $editor, 600);
			$this->thinOut($file);
		}

		$this->assertSame('before', $this->restorable($file)[0] ?? null);
		$this->assertSame('save 12', $file->getContent());
	}

	/** Collabora's saves are left alone for now. */
	public function testEverySaveFromCollaboraLeavesAVersion(): void {
		$this->skipIfVersionsBecomeUnreadable();
		$file = $this->document(1800);
		$editor = $this->open($this->u1, $file, EditorProfile::collabora());
		$this->assertStatus(200, $editor->checkFileInfo(), 'CheckFileInfo');

		$this->save($editor, 'one', 'two', 'three');

		$this->assertSame(['before', 'one', 'two'], $this->restorable($file));
	}

	/** It isn't remembered as the session's last save either, so the next timed save leaves one too. */
	public function testTheSaveButtonLeavesAVersion(): void {
		$file = $this->document(1800);
		$editor = $this->openAs('owner', $file);

		$this->save($editor, 'one', 'two');
		$this->assertStatus(200, $editor->putFile('pressed', kind: SaveKind::SaveButton), 'the Save button');
		$this->assertSame(['before', 'two'], $this->restorable($file));

		$this->save($editor, 'three', 'four');
		$this->assertSame(['before', 'two', 'pressed'], $this->restorable($file));
	}

	/** @return array<string, array{SaveKind, list<string>, list<string>}> what can be restored after closing, and after reopening and saving once */
	public static function closings(): array {
		return [
			// Euro-Office doesn't send it again if its write breaks off.
			'something typed since the last save' => [SaveKind::Closing, ['before', 'two'], ['before', 'two', 'closing']],
			'nothing typed since' => [SaveKind::ClosingUnchanged, ['before'], ['before', 'closing']],
		];
	}

	/**
	 * @param list<string> $closed
	 * @param list<string> $reopened
	 */
	#[DataProvider('closings')]
	public function testTheClosingSaveOnlyLeavesAVersionIfItBringsSomethingNew(SaveKind $kind, array $closed, array $reopened): void {
		$file = $this->document(1800);
		$editor = $this->openAs('owner', $file);

		$this->save($editor, 'one', 'two');
		$this->assertStatus(200, $editor->putFile('closing', kind: $kind), 'closing save');
		$this->assertSame($closed, $this->restorable($file));

		// The session of someone who opened the document before that: it has the same lock.
		$this->assertStatus(200, $editor->checkFileInfo(), 'CheckFileInfo');
		$this->save($editor, 'reopened');
		$this->assertSame($reopened, $this->restorable($file));
	}

	/** @return array<string, array{SaveKind, list<string>}> what can be restored after the server has thinned out the versions */
	public static function closingsAfterAPause(): array {
		return [
			'nothing typed since the last save' => [SaveKind::ClosingUnchanged, ['before']],
			// A limit: see docs/how-it-works.md.
			'one more word typed' => [SaveKind::Closing, ['two']],
		];
	}

	/** Someone leaves the tab open, and Euro-Office ends the session after an hour. @param list<string> $expected */
	#[DataProvider('closingsAfterAPause')]
	public function testTheVersionFromBeforeOutlivesALongPauseIfNothingNewIsTyped(SaveKind $kind, array $expected): void {
		$file = $this->document(1800);
		$editor = $this->openAs('owner', $file);
		$this->save($editor, 'one', 'two');
		$this->letTimePass($file, $editor, 7200);

		$this->assertStatus(200, $editor->putFile('closing', kind: $kind), 'closing save');
		$this->thinOut($file);

		$this->assertSame($expected, $this->restorable($file));
		$this->assertSame('closing', $file->getContent());
	}

	/** The closing save of a session was held up, and has the older text. */
	public function testAClosingSaveOverANewerSessionsTextLeavesAVersionOfIt(): void {
		$file = $this->document(1800);
		$editor = $this->openAs('owner', $file);
		$this->save($editor, 'one', 'two');
		$newer = $this->open($this->u1, $file, EditorProfile::euroOffice());
		$newer->join($editor);
		$this->assertStatus(200, $newer->checkFileInfo(), 'CheckFileInfo');
		$this->save($newer, 'newer');

		$this->assertStatus(200, $editor->putFile('two', kind: SaveKind::ClosingUnchanged), 'closing save');

		$this->assertSame(['before', 'newer'], $this->restorable($file));
	}

	public function testAChangeOutsideTheEditorAndWhatItReplacedAreKept(): void {
		$file = $this->document(1800);
		$editor = $this->openAs('owner', $file);

		$this->save($editor, 'one');
		sleep(1);
		if (Server::get(IAppManager::class)->isEnabledForAnyone('files_lock')) {
			// It keeps uploads out while the document is open. Without it, nothing does.
			$qb = Server::get(IDBConnection::class)->getQueryBuilder();
			$qb->delete('files_lock')->where($qb->expr()->eq('file_id', $qb->createNamedParameter($file->getId())))->executeStatement();
		}
		$this->uploadOver($file, 'uploaded', time());
		$this->save($editor, 'two', 'three', 'four');

		// 'two' didn't start from what it replaced, so it doesn't count as the session's own last save.
		$this->assertSame(['before', 'one', 'uploaded', 'two'], $this->restorable($file));
	}

	public function testANamedVersionKeepsItsContent(): void {
		$file = $this->document(1800);
		$editor = $this->openAs('owner', $file);

		$this->save($editor, 'one', 'two');
		$named = $this->mtime($file);
		$response = static::$http->request('PROPPATCH', '/remote.php/dav/versions/' . $this->u1 . '/versions/' . $file->getId() . '/' . $named, [
			'auth' => [$this->u1, self::PASSWORD],
			'body' => '<?xml version="1.0"?><d:propertyupdate xmlns:d="DAV:" xmlns:nc="http://nextcloud.org/ns"><d:set><d:prop><nc:version-label>Sent</nc:version-label></d:prop></d:set></d:propertyupdate>',
		]);
		$this->assertStatus(207, $response, 'naming the current version');
		$this->save($editor, 'three', 'four');

		$this->assertSame(['before', 'two'], $this->restorable($file));
		$this->assertSame([$named => 'Sent'], array_filter($this->metadata($file, 'label')), 'the name is still on what was named');
	}

	/** Otherwise the guest's text would go under the other person's name. */
	public function testAGuestsSaveAfterSomeoneElsesLeavesAVersion(): void {
		if ($this->hasPerUserKeys()) {
			$this->markTestSkipped('No save names anyone then, so there is no name to go wrong.');
		}
		$file = $this->document(1800);
		$owner = $this->openAs('owner', $file);
		$guest = $this->openAs('guest on a link', $file);

		$this->save($owner, 'by the owner');
		$ownersTime = $this->mtime($file);
		$guest->join($owner);
		$this->save($guest, 'by the guest', 'by the guest again');
		$owner->join($guest);

		$this->assertSame(['before', 'by the owner'], $this->restorable($file));
		$authors = $this->authors($file);
		$this->assertSame([$this->u1, null], [$authors[$ownersTime], $authors[$this->mtime($file)]]);

		$this->save($owner, 'by the owner again');
		$this->assertSame(['before', 'by the owner'], $this->restorable($file));
		$this->assertSame($this->u1, $this->authors($file)[$this->mtime($file)]);
	}

	public function testTheFirstSaveAfterReopeningLeavesAVersion(): void {
		$file = $this->document(1800);
		$editor = $this->openAs('owner', $file);
		$this->save($editor, 'one', 'two');

		$this->assertStatus(200, $editor->unlock(), 'UNLOCK');
		$this->assertStatus(200, $editor->checkFileInfo(), 'CheckFileInfo');
		$this->assertStatus(200, $editor->lock(), 'LOCK');
		$this->save($editor, 'reopened', 'and on');

		$this->assertSame(['before', 'two'], $this->restorable($file));
	}

	/** As when the versions app was off for a while. Asking for the list adds the entry. */
	public function testContentThatIsMissingFromTheListIsListedAgain(): void {
		$file = $this->document(1800);
		$editor = $this->openAs('owner', $file);
		$this->save($editor, 'one', 'two');
		$qb = Server::get(IDBConnection::class)->getQueryBuilder();
		$qb->delete('files_versions')
			->where($qb->expr()->eq('file_id', $qb->createNamedParameter($file->getId())))
			->andWhere($qb->expr()->eq('timestamp', $qb->createNamedParameter($this->mtime($file))))
			->executeStatement();

		$this->save($editor, 'three');

		$this->assertSame(['before'], $this->restorable($file));
		$this->assertArrayHasKey($this->mtime($file), $this->authors($file));
	}

	/** A document of u1's that was last changed $age seconds ago. */
	private function document(int $age): File {
		$this->newFolder($this->u1, '/shared');
		$file = $this->userFolder($this->u1)->newFile('/shared/session.odt', 'created');
		$this->uploadOver($file, 'before', time() - $age);
		// The version of 'created', from when the test began.
		foreach ($this->davVersions($this->u1, $file->getId()) as $href) {
			if ((int)basename($href) !== $this->mtime($file)) {
				$this->assertStatus(204, static::$http->delete($href, ['auth' => [$this->u1, self::PASSWORD]]), 'DELETE ' . $href);
			}
		}
		$this->assertSame([], $this->restorable($file));
		return $file;
	}

	/** Makes everything $seconds older instead of waiting: the file, its versions, and what office noted of the session's last save. */
	private function letTimePass(File $file, WopiSession $editor, int $seconds): void {
		$db = Server::get(IDBConnection::class);
		$versions = $this->userFolder($this->u1)->getParent()->get('files_versions/shared');
		$this->assertInstanceOf(Folder::class, $versions);
		$stored = [];
		foreach ($versions->getDirectoryListing() as $version) {
			[$name, $time] = explode('.v', $version->getName());
			if ($name === $file->getName()) {
				$stored[(int)$time] = $version;
			}
		}
		// Oldest first, so that none takes the name of the next.
		ksort($stored);
		foreach ($stored as $time => $version) {
			$storage = $version->getStorage();
			$to = dirname($version->getInternalPath()) . '/' . $file->getName() . '.v' . ($time - $seconds);
			$this->assertTrue($storage->rename($version->getInternalPath(), $to));
			$storage->getUpdater()->renameFromStorage($storage, $version->getInternalPath(), $to);
		}
		$rows = $db->getQueryBuilder();
		$rows->select('id', 'timestamp')->from('files_versions')->where($rows->expr()->eq('file_id', $rows->createNamedParameter($file->getId())))->orderBy('timestamp');
		foreach ($rows->executeQuery()->fetchAll() as $row) {
			$qb = $db->getQueryBuilder();
			$qb->update('files_versions')->set('timestamp', $qb->createNamedParameter((int)$row['timestamp'] - $seconds))->where($qb->expr()->eq('id', $qb->createNamedParameter($row['id'])))->executeStatement();
		}

		$time = $this->mtime($file) - $seconds;
		$storage = $file->getStorage();
		// On the disk itself: files_lock refuses it here while the document is open.
		$path = $storage->getLocalFile($file->getInternalPath());
		$this->assertIsString($path);
		$this->assertTrue(touch($path, $time));
		$storage->getCache()->update($file->getId(), ['mtime' => $time, 'storage_mtime' => $time]);
		$qb = $db->getQueryBuilder();
		$lastSave = $qb->select('last_save')->from('office_wopi_locks')->where($qb->expr()->eq('fileid', $qb->createNamedParameter($file->getId())))->executeQuery()->fetchOne();
		if (is_string($lastSave)) {
			$qb = $db->getQueryBuilder();
			$qb->update('office_wopi_locks')->set('last_save', $qb->createNamedParameter(preg_replace('/^\d+/', (string)((int)$lastSave - $seconds), $lastSave)))
				->where($qb->expr()->eq('fileid', $qb->createNamedParameter($file->getId())))->executeStatement();
		}
		$this->assertStatus(200, $editor->checkFileInfo(), 'CheckFileInfo');
	}

	/** What the server's own background job does after a version was stored. */
	private function thinOut(File $file): void {
		Storage::expire('/shared/' . $file->getName(), $this->u1);
	}

	private function openAs(string $who, File $file): WopiSession {
		if ($who !== 'guest on a link') {
			$this->skipIfVersionsBecomeUnreadable();
		}
		if ($who === 'guest on a link') {
			$editor = $this->openShare((string)$this->share($this->u1, ['path' => '/shared/session.odt', 'shareType' => 3, 'permissions' => 3])['token'], EditorProfile::euroOffice());
		} elseif ($who === 'owner') {
			$editor = $this->open($this->u1, $file, EditorProfile::euroOffice());
		} else {
			$this->share($this->u1, ['path' => $who === 'recipient' ? '/shared/session.odt' : '/shared', 'shareType' => 0, 'shareWith' => $this->u2, 'permissions' => $who === 'recipient' ? 19 : 31]);
			$editor = $this->open($this->u2, $file, EditorProfile::euroOffice());
		}
		$this->assertStatus(200, $editor->checkFileInfo(), 'CheckFileInfo');
		return $editor;
	}

	private function save(WopiSession $editor, string ...$contents): void {
		foreach ($contents as $content) {
			$this->assertStatus(200, $editor->putFile($content), 'saving "' . $content . '"');
		}
	}

	private function mtime(File $file): int {
		$modified = static::$http->head($this->davPath($file), ['auth' => [$this->u1, self::PASSWORD]])->getHeaderLine('Last-Modified');
		return (new \DateTimeImmutable($modified))->getTimestamp();
	}

	private function uploadOver(File $file, string $content, int $mtime): void {
		$this->assertStatus(204, static::$http->put($this->davPath($file), ['auth' => [$this->u1, self::PASSWORD], 'headers' => ['X-OC-Mtime' => (string)$mtime], 'body' => $content]), 'uploading "' . $content . '"');
	}

	private function davPath(File $file): string {
		return '/remote.php/dav/files/' . $this->u1 . '/shared/' . $file->getName();
	}

	/** @return list<string> what the versions other than the current content hold, oldest first */
	private function restorable(File $file): array {
		$current = $this->mtime($file);
		$contents = [];
		foreach ($this->davVersions($this->u1, $file->getId()) as $href) {
			if ((int)basename($href) !== $current) {
				$response = static::$http->get($href, ['auth' => [$this->u1, self::PASSWORD]]);
				$this->assertStatus(200, $response, 'GET ' . $href);
				$contents[(int)basename($href)] = (string)$response->getBody();
			}
		}
		ksort($contents);
		return array_values($contents);
	}

	/** @return array<int, ?string> by the time of the version */
	private function authors(File $file): array {
		return $this->metadata($file, 'author');
	}

	/** @return array<int, ?string> by the time of the version */
	private function metadata(File $file, string $key): array {
		$qb = Server::get(IDBConnection::class)->getQueryBuilder();
		$result = $qb->select('timestamp', 'metadata')->from('files_versions')
			->where($qb->expr()->eq('file_id', $qb->createNamedParameter($file->getId())))
			->orderBy('timestamp')->executeQuery();
		$values = [];
		while (($row = $result->fetch()) !== false) {
			$values[(int)$row['timestamp']] = json_decode((string)$row['metadata'], true)[$key] ?? null;
		}
		$result->closeCursor();
		return $values;
	}
}
