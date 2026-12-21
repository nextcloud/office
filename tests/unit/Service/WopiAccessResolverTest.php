<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Tests\Unit\Service;

use OCA\Office\Db\Wopi;
use OCA\Office\Service\WopiAccess;
use OCA\Office\Service\WopiAccessResolver;
use OCA\Office\Tests\Unit\Support\RightsList;
use OCA\Office\Tests\Unit\Support\StoredSession;
use OCA\Office\Wopi\Rights;
use OCA\Office\Wopi\WopiRight;
use OCP\Constants;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\Mount\IMountPoint;
use OCP\Files\Mount\IMovableMount;
use OCP\Files\Node;
use OCP\Files\NotFoundException;
use OCP\Files\Storage\ISharedStorage;
use OCP\Files\Storage\IStorage;
use OCP\IUser;
use OCP\IUserManager;
use OCP\Share\Exceptions\ShareNotFound;
use OCP\Share\IManager as IShareManager;
use OCP\Share\IShare;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

final class WopiAccessResolverTest extends TestCase {
	private const array DOWNLOAD_RIGHTS = [WopiRight::Download, WopiRight::Print, WopiRight::Copy, WopiRight::Export];

	private IRootFolder&MockObject $rootFolder;
	private IShareManager&MockObject $shareManager;
	/** @var array<string, bool> uid => enabled */
	private array $accounts = ['alice' => true, 'bob' => true];
	private WopiAccessResolver $resolver;

	protected function setUp(): void {
		$this->rootFolder = $this->createMock(IRootFolder::class);
		$this->shareManager = $this->createMock(IShareManager::class);
		$userManager = $this->createMock(IUserManager::class);
		$userManager->method('get')->willReturnCallback(function (string $uid): ?IUser {
			if (!array_key_exists($uid, $this->accounts)) {
				return null;
			}
			$user = $this->createMock(IUser::class);
			$user->method('getUID')->willReturn($uid);
			$user->method('isEnabled')->willReturn($this->accounts[$uid]);
			return $user;
		});
		$this->resolver = new WopiAccessResolver($this->rootFolder, $this->shareManager, $userManager);
	}

	/**
	 * @param array{updateable?: bool, readable?: bool, share?: IShare, parent?: Folder, movableRoot?: bool} $o
	 */
	private function file(int $id = 82, array $o = []): File&MockObject {
		$file = $this->createMock(File::class);
		$file->method('getId')->willReturn($id);
		$file->method('isReadable')->willReturn($o['readable'] ?? true);
		$file->method('isUpdateable')->willReturn($o['updateable'] ?? true);
		$file->method('getStorage')->willReturn($this->storage($o['share'] ?? null));
		$file->method('getParent')->willReturn($o['parent'] ?? $this->folder(creatable: true));
		$movableRoot = $o['movableRoot'] ?? false;
		$file->method('getInternalPath')->willReturn($movableRoot ? '' : 'files/report.docx');
		$file->method('getMountPoint')->willReturn($movableRoot ? $this->createMockForIntersectionOfInterfaces([IMountPoint::class, IMovableMount::class]) : $this->createMock(IMountPoint::class));

		return $file;
	}

	private function folder(bool $creatable): Folder&MockObject {
		$folder = $this->createMock(Folder::class);
		$folder->method('isCreatable')->willReturn($creatable);
		$folder->method('getInternalPath')->willReturn('files');
		$folder->method('getMountPoint')->willReturn($this->createMock(IMountPoint::class));

		return $folder;
	}

	private function storage(?IShare $share): IStorage {
		if ($share === null) {
			return $this->createMock(IStorage::class);
		}
		$storage = $this->createMock(ISharedStorage::class);
		$storage->method('instanceOfStorage')->willReturnCallback(static fn (string $class): bool => $class === ISharedStorage::class);
		$storage->method('getShare')->willReturn($share);

		return $storage;
	}

	private function userShare(bool $canDownload = true, bool $canSeeContent = true): IShare&MockObject {
		$share = $this->createMock(IShare::class);
		$share->method('canDownload')->willReturn($canDownload);
		$share->method('canSeeContent')->willReturn($canSeeContent);

		return $share;
	}

	private function token(?string $shareToken, ?string $editorUid, bool $canWrite = true, bool $hideDownload = false): Wopi {
		$wopi = new Wopi();
		$wopi->setFileid(82);
		$wopi->setOwnerUid('alice');
		$wopi->setEditorUid($editorUid);
		$wopi->setShareToken($shareToken);

		return StoredSession::issuedWith($wopi, $canWrite, $hideDownload);
	}

	/** @param list<Node> $nodes */
	private function bobReaches(array $nodes): void {
		$folder = $this->createMock(Folder::class);
		$folder->method('getById')->with(82)->willReturn($nodes);
		$this->rootFolder->method('getUserFolder')->with('bob')->willReturn($folder);
	}

	private function shareReturns(int $permissions, Node $node, bool $hideDownload = false, bool $canDownload = true, bool $canSeeContent = true, ?string $password = null): void {
		$share = $this->createMock(IShare::class);
		$share->method('getPassword')->willReturn($password);
		$share->method('getPermissions')->willReturn($permissions);
		$share->method('getNode')->willReturn($node);
		$share->method('getHideDownload')->willReturn($hideDownload);
		$share->method('canDownload')->willReturn($canDownload);
		$share->method('canSeeContent')->willReturn($canSeeContent);
		$this->shareManager->method('getShareByToken')->with('shareTok')->willReturn($share);
	}

	/** The editor is checked first, as the gate does. */
	private function access(Wopi $wopi, ?Rights $asked = null): WopiAccess {
		return $this->resolver->resolve($wopi, $this->resolver->editor($wopi), $asked ?? Rights::of(...WopiRight::cases()));
	}

	/** @return list<WopiRight> */
	private function rights(Wopi $wopi, ?Rights $asked = null): array {
		return RightsList::of($this->access($wopi, $asked)->rights);
	}

	// --- user sessions ---

	public function testUserTokenResolvesThroughTheEditorsFolder(): void {
		$file = $this->file();
		$this->bobReaches([$file]);
		$this->shareManager->expects($this->never())->method('getShareByToken');

		$access = $this->access($this->token(null, 'bob'));

		$this->assertSame($file, $access->file);
		$this->assertSame('bob', $access->editor?->getUID());
		$this->assertSame(WopiRight::cases(), RightsList::of($access->rights));
	}

	public function testUserWhoLostWriteSinceTheTokenWasIssuedCannotWrite(): void {
		$this->bobReaches([$this->file(o: ['updateable' => false])]);

		$rights = $this->rights($this->token(null, 'bob', canWrite: true));

		$this->assertNotContains(WopiRight::Write, $rights);
		$this->assertNotContains(WopiRight::Rename, $rights);
		$this->assertContains(WopiRight::Read, $rights);
	}

	public function testUserTokenSkipsAWritablePathTheEditorCannotRead(): void {
		$unreadable = $this->file(o: ['readable' => false]);
		$readable = $this->file(o: ['updateable' => false]);
		$this->bobReaches([$unreadable, $readable]);

		$this->assertSame($readable, $this->access($this->token(null, 'bob', canWrite: false))->file);
	}

	public function testUserTokenForAFileTheEditorCanNoLongerReadIsRejected(): void {
		$this->bobReaches([$this->file(o: ['readable' => false])]);

		$this->expectException(NotFoundException::class);
		$this->rights($this->token(null, 'bob'));
	}

	public function testTokenWithNeitherUserNorShareIsRejected(): void {
		$this->expectException(NotFoundException::class);
		$this->rights($this->token(null, null));
	}

	public function testDeletedEditorIsRejected(): void {
		$this->bobReaches([$this->file()]);
		unset($this->accounts['bob']);

		$this->expectException(NotFoundException::class);
		$this->rights($this->token(null, 'bob'));
	}

	public function testDisabledEditorIsRejected(): void {
		$this->bobReaches([$this->file()]);
		$this->accounts['bob'] = false;

		$this->expectException(NotFoundException::class);
		$this->rights($this->token(null, 'bob'));
	}

	public function testDownloadForbiddenOnAnyPathTakesTheDownloadRights(): void {
		// The chosen, writable path allows downloading; a second path, shared without download, doesn't.
		$this->bobReaches([$this->file(), $this->file(o: ['updateable' => false, 'share' => $this->userShare(canDownload: false)])]);

		$rights = $this->rights($this->token(null, 'bob'));

		$this->assertSame([WopiRight::Read, WopiRight::Write, WopiRight::Rename], $rights);
	}

	/** Saving a copy needs no write on the file: the copy goes where the user can create files. */
	public function testAUserWhoCanOnlyReadMaySaveACopy(): void {
		$this->bobReaches([$this->file(o: ['updateable' => false])]);

		$this->assertSame([WopiRight::Read, ...self::DOWNLOAD_RIGHTS, WopiRight::WriteRelative], $this->rights($this->token(null, 'bob')));
	}

	public function testShareWhoseContentCannotBeSeenGivesNoRights(): void {
		$this->bobReaches([$this->file(o: ['share' => $this->userShare(canDownload: false, canSeeContent: false)])]);

		$this->assertSame([], $this->rights($this->token(null, 'bob')));
	}

	public function testRenameIsWorkedOutOnlyWhenAskedFor(): void {
		$parent = $this->folder(creatable: true);
		$parent->expects($this->never())->method('isCreatable');
		$this->bobReaches([$this->file(o: ['parent' => $parent])]);

		$rights = $this->rights($this->token(null, 'bob'), Rights::of(WopiRight::Write));

		$this->assertSame([WopiRight::Read, WopiRight::Write], $rights);
	}

	public function testNoRenameWhereTheFolderTakesNoNewFiles(): void {
		// Edit without create, in a shared folder: Node::move() would refuse the new name.
		$this->bobReaches([$this->file(o: ['parent' => $this->folder(creatable: false)])]);

		$this->assertNotContains(WopiRight::Rename, $this->rights($this->token(null, 'bob')));
	}

	public function testNoRenameOfAFileSharedDirectly(): void {
		// Renaming the root of the recipient's mount would rename only their mount point.
		$this->bobReaches([$this->file(o: ['movableRoot' => true])]);

		$rights = $this->rights($this->token(null, 'bob'));

		$this->assertContains(WopiRight::Write, $rights);
		$this->assertNotContains(WopiRight::Rename, $rights);
	}

	public function testRightsNotAskedForAreLeftOut(): void {
		$this->bobReaches([$this->file()]);

		$this->assertSame([WopiRight::Read], $this->rights($this->token(null, 'bob'), Rights::of(WopiRight::Read)));
	}

	// --- share-link sessions ---

	public function testShareSessionNeverUsesTheVisitorsOwnFolder(): void {
		$this->shareReturns(Constants::PERMISSION_READ, $this->file());
		$this->rootFolder->expects($this->never())->method('getUserFolder');

		$this->rights($this->token('shareTok', 'bob'));
	}

	public function testDisabledLinkVisitorIsRejected(): void {
		$this->shareReturns(Constants::PERMISSION_READ, $this->file());
		$this->accounts['bob'] = false;

		$this->expectException(NotFoundException::class);
		$this->rights($this->token('shareTok', 'bob'));
	}

	public function testAnonymousLinkVisitorHasNoEditor(): void {
		$this->shareReturns(Constants::PERMISSION_READ, $this->file());

		$this->assertNull($this->access($this->token('shareTok', null))->editor);
	}

	public function testDeletedOrExpiredShareEndsAccess(): void {
		$this->shareManager->method('getShareByToken')->willThrowException(new ShareNotFound());

		$this->expectException(NotFoundException::class);
		$this->rights($this->token('shareTok', null));
	}

	/** @return array<string, array{?string, ?string}> */
	public static function passwordsChangedSinceOpening(): array {
		return [
			'a password set on an open link' => [null, 'new-hash'],
			'the password changed' => ['old-hash', 'new-hash'],
			'the password removed' => ['old-hash', null],
		];
	}

	/** Setting, changing or removing a link's password ends the sessions opened through it. */
	#[DataProvider('passwordsChangedSinceOpening')]
	public function testALinkWhosePasswordChangedEndsAccess(?string $whenOpened, ?string $now): void {
		$this->shareReturns(Constants::PERMISSION_READ, $this->file(), password: $now);
		$wopi = $this->token('shareTok', null);
		$wopi->setLinkPasswordFp(Wopi::linkPasswordFingerprint($whenOpened));

		$this->expectException(NotFoundException::class);
		$this->rights($wopi);
	}

	public function testALinkWithTheSamePasswordKeepsAccess(): void {
		$this->shareReturns(Constants::PERMISSION_READ, $this->file(), password: 'same-hash');
		$wopi = $this->token('shareTok', null);
		$wopi->setLinkPasswordFp(Wopi::linkPasswordFingerprint('same-hash'));

		$this->assertSame([WopiRight::Read, ...self::DOWNLOAD_RIGHTS], $this->rights($wopi));
	}

	public function testALinkSessionWithoutAPasswordFingerprintIsRefused(): void {
		$this->shareReturns(Constants::PERMISSION_READ, $this->file());
		$wopi = $this->token('shareTok', null);
		$wopi->setLinkPasswordFp(null);

		$this->expectException(NotFoundException::class);
		$this->rights($wopi);
	}

	public function testShareThatIsNoLongerReadableEndsAccess(): void {
		$this->shareReturns(0, $this->file());

		$this->expectException(NotFoundException::class);
		$this->rights($this->token('shareTok', null));
	}

	public function testShareNarrowedToReadOnlyRevokesWrite(): void {
		$this->shareReturns(Constants::PERMISSION_READ, $this->file());

		$this->assertSame([WopiRight::Read, ...self::DOWNLOAD_RIGHTS], $this->rights($this->token('shareTok', null)));
	}

	public function testWritableShareAllowsWriteButNeverRename(): void {
		$this->shareReturns(Constants::PERMISSION_READ | Constants::PERMISSION_UPDATE, $this->file());

		$this->assertSame([WopiRight::Read, WopiRight::Write, ...self::DOWNLOAD_RIGHTS], $this->rights($this->token('shareTok', null)));
	}

	public function testWritableShareOfAFileTheOwnerCannotWrite(): void {
		// Read-only storage or a group folder ACL on the owner's side.
		$this->shareReturns(Constants::PERMISSION_READ | Constants::PERMISSION_UPDATE, $this->file(o: ['updateable' => false]));

		$this->assertNotContains(WopiRight::Write, $this->rights($this->token('shareTok', null)));
	}

	public function testHideDownloadOnTheLinkTakesTheDownloadRights(): void {
		// canDownload() doesn't read the link's hide-download flag.
		$this->shareReturns(Constants::PERMISSION_READ, $this->file(), hideDownload: true, canDownload: true);

		$this->assertSame([WopiRight::Read], $this->rights($this->token('shareTok', null)));
	}

	public function testDownloadAttributeOffTakesTheDownloadRights(): void {
		$this->shareReturns(Constants::PERMISSION_READ, $this->file(), canDownload: false);

		$this->assertSame([WopiRight::Read], $this->rights($this->token('shareTok', null)));
	}

	public function testLinkWhoseContentCannotBeSeenGivesNoRights(): void {
		$this->shareReturns(Constants::PERMISSION_READ | Constants::PERMISSION_UPDATE, $this->file(), canDownload: false, canSeeContent: false);

		$this->assertSame([], $this->rights($this->token('shareTok', null)));
	}

	public function testFolderShareResolvesTheFileInsideTheFolder(): void {
		$file = $this->file();
		$folder = $this->createMock(Folder::class);
		$folder->method('getFirstNodeById')->with(82)->willReturn($file);
		$this->shareReturns(Constants::PERMISSION_READ, $folder);

		$this->assertSame($file, $this->access($this->token('shareTok', null))->file);
	}

	public function testFolderShareCannotReachAFileOutsideIt(): void {
		$folder = $this->createMock(Folder::class);
		$folder->method('getFirstNodeById')->with(82)->willReturn(null);
		$this->shareReturns(Constants::PERMISSION_READ, $folder);

		$this->expectException(NotFoundException::class);
		$this->rights($this->token('shareTok', null));
	}

	public function testFileShareOfAnotherFileIsRejected(): void {
		$this->shareReturns(Constants::PERMISSION_READ, $this->file(99));

		$this->expectException(NotFoundException::class);
		$this->rights($this->token('shareTok', null));
	}
}
