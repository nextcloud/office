<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * Sessions × endpoints: for each kind of session, CheckFileInfo's flags are what the session's
 * access allows, and every endpoint agrees with them. Sessions that lose access altogether
 * (unshared, disabled) are in WopiGateTest.
 */

namespace OCA\Office\Tests\Integration;

use PHPUnit\Framework\Attributes\DataProvider;

final class WopiRightsMatrixTest extends ScenarioTestCase {
	private const READ = 1;
	private const READ_UPDATE = 3;
	/** Read, update and share: edit, but no create or delete. */
	private const EDIT_NO_CREATE = 19;
	private const READ_SHARE = 17;
	/** Read and create: new files, but no edit or delete. */
	private const READ_CREATE = 5;
	private const ALL = 31;
	private const LINK = 3;
	private const USER = 0;

	/**
	 * Each session, what CheckFileInfo must say for it, and where in the editor's own files a copy it
	 * saves lands: beside the document when the editor may create there, else their own folder. Null:
	 * it may not save a copy.
	 *
	 * @return array<string, array{string, array{UserCanWrite: string, UserCanRename: string, DisableExport: string, UserCanNotWriteRelative: string}, ?array{string, string}}>
	 */
	public static function sessions(): array {
		$flags = static fn (bool $write, bool $rename, bool $export = true, bool $saveCopy = true): array => [
			'UserCanWrite' => $write ? '1' : '',
			'UserCanRename' => $rename ? '1' : '',
			'DisableExport' => $export ? '' : '1',
			'UserCanNotWriteRelative' => $saveCopy ? '' : '1',
		];
		// A link session saves no copy: where a guest's copy would go isn't settled.
		$link = static fn (bool $write, bool $export = true): array => $flags($write, false, $export, saveCopy: false);
		return [
			'owner' => ['owner', $flags(true, true), ['u1', '']],
			'recipient, read-only' => ['recipientReadOnly', $flags(false, false), ['u2', '']],
			'recipient with write, in a shared folder' => ['recipientInSharedFolder', $flags(true, true), ['u2', '/matrix-folder']],
			'recipient who may create but not edit, in a shared folder' => ['recipientCreateOnly', $flags(false, false), ['u2', '/from-u1-create-only']],
			'file shared directly, with write (its mount root)' => ['directShareWithWrite', $flags(true, false), ['u2', '']],
			'shared folder with edit, no create, file at its root' => ['editNoCreateAtShareRoot', $flags(true, true), ['u2', '']],
			'shared folder with edit, no create, file in a subfolder' => ['editNoCreateInSubfolder', $flags(true, false), ['u2', '']],
			'recipient who lost write after the token was issued' => ['lostWriteAfterIssue', $flags(false, false), ['u2', '']],
			'recipient whose share forbids downloads' => ['recipientWithoutDownload', $flags(false, false, export: false, saveCopy: false), null],
			'link, read-only' => ['linkReadOnly', $link(false), null],
			'link with write' => ['linkWithWrite', $link(true), null],
			'link hiding downloads' => ['linkHidingDownloads', $link(false, export: false), null],
			// Opened from the link, but the share page gives them a session of their own: a user session.
			'logged-in link visitor with their own access' => ['linkVisitorWithOwnAccess', $flags(false, false), ['u2', '']],
			'logged-in link visitor without their own access' => ['linkVisitorWithoutOwnAccess', $link(true), null],
		];
	}

	/**
	 * @param array<string, string> $flags
	 * @param ?array{string, string} $copyLandsIn
	 */
	#[DataProvider('sessions')]
	public function testCheckFileInfoAndTheEndpointsAgree(string $session, array $flags, ?array $copyLandsIn): void {
		/** @var WopiSession $editor */
		$editor = $this->{$session}();

		$this->assertCheckFileInfo($editor, $flags);
		$this->assertSame(true, $editor->checkFileInfo['SupportsRename'] ?? null, 'SupportsRename');
		$canWrite = $flags['UserCanWrite'] === '1';
		$canRename = $flags['UserCanRename'] === '1';

		$this->assertStatus(200, $editor->getFile(), 'GetFile');
		$this->assertStatus(200, $editor->getLock(), 'GET_LOCK');
		if ($canWrite) {
			$this->assertStatus(200, $editor->lock(), 'LOCK');
			$this->assertStatus(200, $editor->putFile(self::fixture('template.ods')), 'PutFile');
			$this->assertStatus(200, $editor->unlock(), 'UNLOCK');
		} else {
			$this->assertStatus(403, $editor->lock(), 'LOCK');
			$this->assertStatus(403, $editor->putFile(self::fixture('template.ods'), lockFirst: false), 'PutFile');
			$this->assertStatus(403, $editor->unlockWith('no-such-lock'), 'UNLOCK');
		}

		$copyName = 'copy-of-' . $session . '.odt';
		$saved = $editor->putRelative(self::fixture('template.odt'), $copyName);
		if ($copyLandsIn === null) {
			$this->assertStatus(501, $saved, 'PUT_RELATIVE');
		} else {
			$this->assertStatus(200, $saved, 'PUT_RELATIVE');
			$this->assertSame($copyName, json_decode((string)$saved->getBody(), true)['Name'] ?? null);
			[$who, $folder] = $copyLandsIn;
			$this->assertNotNull($this->davFileId($this->{$who}, $folder . '/' . $copyName), 'the copy is in ' . $who . "'s " . ($folder === '' ? 'own folder' : $folder));
		}

		$this->assertStatus($canRename ? 200 : 403, $editor->rename('renamed-by-matrix'), 'RENAME_FILE');
	}

	// --- the sessions ---

	private function owner(): WopiSession {
		$file = $this->upload($this->u1, 'template.odt', '/matrix-owner.odt');
		return $this->open($this->u1, $file, EditorProfile::euroOffice());
	}

	private function recipientReadOnly(): WopiSession {
		$file = $this->upload($this->u1, 'template.odt', '/matrix-ro.odt');
		$this->share($this->u1, ['path' => '/matrix-ro.odt', 'shareType' => self::USER, 'shareWith' => $this->u2, 'permissions' => self::READ]);
		return $this->open($this->u2, $file, EditorProfile::euroOffice());
	}

	private function recipientWithoutDownload(): WopiSession {
		$file = $this->upload($this->u1, 'template.odt', '/matrix-no-download.odt');
		$this->share($this->u1, [
			'path' => '/matrix-no-download.odt', 'shareType' => self::USER, 'shareWith' => $this->u2, 'permissions' => self::READ,
			'attributes' => (string)json_encode([['scope' => 'permissions', 'key' => 'download', 'value' => false]]),
		]);
		return $this->open($this->u2, $file, EditorProfile::euroOffice());
	}

	private function recipientCreateOnly(): WopiSession {
		$this->newFolder($this->u1, '/matrix-create-only');
		$file = $this->upload($this->u1, 'template.odt', '/matrix-create-only/doc.odt');
		$this->share($this->u1, ['path' => '/matrix-create-only', 'shareType' => self::USER, 'shareWith' => $this->u2, 'permissions' => self::READ_CREATE]);
		// The recipient keeps the share under another path than the owner's, so a copy placed by the owner's path shows.
		$moved = static::$http->request('MOVE', '/remote.php/dav/files/' . $this->u2 . '/matrix-create-only', [
			'auth' => [$this->u2, self::PASSWORD],
			'headers' => ['Destination' => self::baseUrl() . '/remote.php/dav/files/' . $this->u2 . '/from-u1-create-only'],
		]);
		$this->assertStatus(201, $moved, 'recipient moves the share');
		return $this->open($this->u2, $file, EditorProfile::euroOffice());
	}

	private function recipientInSharedFolder(): WopiSession {
		$this->newFolder($this->u1, '/matrix-folder');
		$file = $this->upload($this->u1, 'template.odt', '/matrix-folder/doc.odt');
		$this->share($this->u1, ['path' => '/matrix-folder', 'shareType' => self::USER, 'shareWith' => $this->u2, 'permissions' => self::ALL]);
		return $this->open($this->u2, $file, EditorProfile::euroOffice());
	}

	private function directShareWithWrite(): WopiSession {
		$file = $this->upload($this->u1, 'template.odt', '/matrix-direct.odt');
		$this->share($this->u1, ['path' => '/matrix-direct.odt', 'shareType' => self::USER, 'shareWith' => $this->u2, 'permissions' => self::EDIT_NO_CREATE]);
		return $this->open($this->u2, $file, EditorProfile::euroOffice());
	}

	private function editNoCreateAtShareRoot(): WopiSession {
		$this->newFolder($this->u1, '/matrix-nocreate');
		$file = $this->upload($this->u1, 'template.odt', '/matrix-nocreate/doc.odt');
		$this->share($this->u1, ['path' => '/matrix-nocreate', 'shareType' => self::USER, 'shareWith' => $this->u2, 'permissions' => self::EDIT_NO_CREATE]);
		return $this->open($this->u2, $file, EditorProfile::euroOffice());
	}

	private function editNoCreateInSubfolder(): WopiSession {
		$this->newFolder($this->u1, '/matrix-nocreate-sub');
		$this->newFolder($this->u1, '/matrix-nocreate-sub/inner');
		$file = $this->upload($this->u1, 'template.odt', '/matrix-nocreate-sub/inner/doc.odt');
		$this->share($this->u1, ['path' => '/matrix-nocreate-sub', 'shareType' => self::USER, 'shareWith' => $this->u2, 'permissions' => self::EDIT_NO_CREATE]);
		return $this->open($this->u2, $file, EditorProfile::euroOffice());
	}

	private function lostWriteAfterIssue(): WopiSession {
		$file = $this->upload($this->u1, 'template.odt', '/matrix-lost-write.odt');
		$share = $this->share($this->u1, ['path' => '/matrix-lost-write.odt', 'shareType' => self::USER, 'shareWith' => $this->u2, 'permissions' => self::EDIT_NO_CREATE]);
		$editor = $this->open($this->u2, $file, EditorProfile::euroOffice());
		$this->updateShare($this->u1, $share['id'], ['permissions' => self::READ_SHARE]);
		return $editor;
	}

	private function linkReadOnly(): WopiSession {
		$this->upload($this->u1, 'template.odt', '/matrix-link-ro.odt');
		$share = $this->share($this->u1, ['path' => '/matrix-link-ro.odt', 'shareType' => self::LINK, 'permissions' => self::READ]);
		return $this->openShare((string)$share['token'], EditorProfile::euroOffice());
	}

	private function linkWithWrite(): WopiSession {
		$this->upload($this->u1, 'template.odt', '/matrix-link-rw.odt');
		$share = $this->share($this->u1, ['path' => '/matrix-link-rw.odt', 'shareType' => self::LINK, 'permissions' => self::READ_UPDATE]);
		return $this->openShare((string)$share['token'], EditorProfile::euroOffice());
	}

	private function linkHidingDownloads(): WopiSession {
		$this->upload($this->u1, 'template.odt', '/matrix-link-hide.odt');
		$share = $this->share($this->u1, ['path' => '/matrix-link-hide.odt', 'shareType' => self::LINK, 'permissions' => self::READ]);
		$this->updateShare($this->u1, $share['id'], ['hideDownload' => 'true']);
		return $this->openShare((string)$share['token'], EditorProfile::euroOffice());
	}

	/** Their own read-only share decides, and the link's download restriction isn't theirs. */
	private function linkVisitorWithOwnAccess(): WopiSession {
		$this->upload($this->u1, 'template.odt', '/matrix-visitor-own.odt');
		$this->share($this->u1, ['path' => '/matrix-visitor-own.odt', 'shareType' => self::USER, 'shareWith' => $this->u2, 'permissions' => self::READ]);
		$link = $this->share($this->u1, ['path' => '/matrix-visitor-own.odt', 'shareType' => self::LINK, 'permissions' => self::READ]);
		$this->updateShare($this->u1, $link['id'], ['hideDownload' => 'true']);
		return $this->openShare((string)$link['token'], EditorProfile::euroOffice(), asUser: $this->u2);
	}

	private function linkVisitorWithoutOwnAccess(): WopiSession {
		$this->upload($this->u1, 'template.odt', '/matrix-visitor-link.odt');
		$share = $this->share($this->u1, ['path' => '/matrix-visitor-link.odt', 'shareType' => self::LINK, 'permissions' => self::READ_UPDATE]);
		return $this->openShare((string)$share['token'], EditorProfile::euroOffice(), asUser: $this->u3);
	}
}
