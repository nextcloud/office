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
	private const ALL = 31;
	private const LINK = 3;
	private const USER = 0;

	/**
	 * Each session, and what CheckFileInfo must say for it.
	 *
	 * @return array<string, array{string, array{UserCanWrite: string, UserCanRename: string, DisableExport: string}}>
	 */
	public static function sessions(): array {
		$flags = static fn (bool $write, bool $rename, bool $export = true): array => [
			'UserCanWrite' => $write ? '1' : '',
			'UserCanRename' => $rename ? '1' : '',
			'DisableExport' => $export ? '' : '1',
		];
		return [
			'owner' => ['owner', $flags(true, true)],
			'recipient, read-only' => ['recipientReadOnly', $flags(false, false)],
			'recipient with write, in a shared folder' => ['recipientInSharedFolder', $flags(true, true)],
			'file shared directly, with write (its mount root)' => ['directShareWithWrite', $flags(true, false)],
			'shared folder with edit, no create, file at its root' => ['editNoCreateAtShareRoot', $flags(true, true)],
			'shared folder with edit, no create, file in a subfolder' => ['editNoCreateInSubfolder', $flags(true, false)],
			'recipient who lost write after the token was issued' => ['lostWriteAfterIssue', $flags(false, false)],
			'link, read-only' => ['linkReadOnly', $flags(false, false)],
			'link with write' => ['linkWithWrite', $flags(true, false)],
			'link hiding downloads' => ['linkHidingDownloads', $flags(false, false, export: false)],
			'logged-in link visitor with their own access' => ['linkVisitorWithOwnAccess', $flags(false, false)],
			'logged-in link visitor without their own access' => ['linkVisitorWithoutOwnAccess', $flags(true, false)],
		];
	}

	/** @param array<string, string> $flags */
	#[DataProvider('sessions')]
	public function testCheckFileInfoAndTheEndpointsAgree(string $session, array $flags): void {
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
			// Let through by the gate; there's no lock to release.
			$this->assertStatus(409, $editor->unlockWith('no-such-lock'), 'UNLOCK');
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
