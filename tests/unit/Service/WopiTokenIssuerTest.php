<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Tests\Unit\Service;

use OCA\Office\Db\Wopi;
use OCA\Office\Db\WopiMapper;
use OCA\Office\Service\IssuedToken;
use OCA\Office\Service\WopiTokenIssuer;
use OCA\Office\Wopi\Rights;
use OCA\Office\Wopi\WopiRight;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Files\Events\Node\BeforeNodeReadEvent;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\NotPermittedException;
use OCP\IURLGenerator;
use OCP\IUser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Constraint\Callback;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * Token generation and expiry are WopiMapper's; with it mocked, this covers what the issuer decides.
 */
final class WopiTokenIssuerTest extends TestCase {
	private IRootFolder&MockObject $rootFolder;
	private WopiMapper&MockObject $wopiMapper;
	private IURLGenerator&MockObject $urlGenerator;
	private IEventDispatcher&MockObject $eventDispatcher;

	protected function setUp(): void {
		$this->rootFolder = $this->createMock(IRootFolder::class);
		$this->wopiMapper = $this->createMock(WopiMapper::class);
		$this->urlGenerator = $this->createMock(IURLGenerator::class);
		$this->eventDispatcher = $this->createMock(IEventDispatcher::class);
	}

	/** What the mapper hands back: the stored session and its token. */
	private static function stored(): IssuedToken {
		return new IssuedToken(Wopi::fromParams(['tokenHash' => WopiMapper::hash('tok-from-mapper')]), 'tok-from-mapper');
	}

	/** The ceiling the session is stored with, exactly. */
	private function ceilingIs(string $names): Callback {
		return $this->callback(static fn (Rights $ceiling): bool => $ceiling->names() === $names);
	}

	/** A ceiling that allows writing and renaming, or neither. */
	private function ceilingWrites(bool $writes): Callback {
		return $this->callback(static fn (Rights $ceiling): bool
			=> $ceiling->has(WopiRight::Write) === $writes && $ceiling->has(WopiRight::Rename) === $writes);
	}

	/** A ceiling that leaves out every way to take the content away, or none. */
	private function ceilingHidesDownload(bool $hidden): Callback {
		return $this->callback(static function (Rights $ceiling) use ($hidden): bool {
			// A copy saved from the document is a download too.
			foreach ([WopiRight::Download, WopiRight::Print, WopiRight::Copy, WopiRight::Export, WopiRight::WriteRelative] as $right) {
				if ($ceiling->has($right) === $hidden) {
					return false;
				}
			}
			return true;
		});
	}

	private function issuer(?string $userId = 'admin'): WopiTokenIssuer {
		return new WopiTokenIssuer(
			$this->rootFolder,
			$this->wopiMapper,
			$this->urlGenerator,
			$this->eventDispatcher,
			$userId,
		);
	}

	/** @param array{readable?: bool, updateable?: bool, mtime?: int, owner?: ?IUser} $overrides */
	private function fileMock(array $overrides = []): File&MockObject {
		$file = $this->createMock(File::class);
		$file->method('isReadable')->willReturn($overrides['readable'] ?? true);
		$file->method('isUpdateable')->willReturn($overrides['updateable'] ?? true);
		$file->method('getMTime')->willReturn($overrides['mtime'] ?? 1700000000);
		$file->method('getOwner')->willReturn($overrides['owner'] ?? null);
		$file->method('getStorage')->willReturn($this->createMock(\OCP\Files\Storage\IStorage::class));

		return $file;
	}

	/** @param list<File> $otherPaths further nodes of the same file, e.g. received through shares */
	private function userFolderReturning(?File $file, string $expectedUid = 'admin', array $otherPaths = []): void {
		$folder = $this->createMock(Folder::class);
		$folder->method('getFirstNodeById')->willReturn($file);
		$folder->method('getById')->willReturn($file === null ? [] : [$file, ...$otherPaths]);
		$this->rootFolder->method('getUserFolder')->with($expectedUid)->willReturn($folder);
	}

	private function nodeReceivedThroughShare(?bool $download): File&MockObject {
		$attributes = $this->createMock(\OCP\Share\IAttributes::class);
		$attributes->method('getAttribute')->willReturnCallback(
			static fn (string $scope, string $key): mixed => $scope === 'permissions' && $key === 'download' ? $download : null,
		);
		$share = $this->createMock(\OCP\Share\IShare::class);
		$share->method('getAttributes')->willReturn($attributes);

		$storage = $this->createMock(\OCP\Files\Storage\ISharedStorage::class);
		$storage->method('instanceOfStorage')->willReturnCallback(static fn (string $class): bool => $class === \OCP\Files\Storage\ISharedStorage::class);
		$storage->method('getShare')->willReturn($share);

		$node = $this->createMock(File::class);
		$node->method('getStorage')->willReturn($storage);

		return $node;
	}

	/** @return array<string, array{list<?bool>, bool}> */
	public static function downloadAttributes(): array {
		return [
			'own file only' => [[], false],
			'received share allows download' => [[true], false],
			'received share without the attribute' => [[null], false],
			'received share forbids download' => [[false], true],
			'one of two paths forbids download' => [[true, false], true],
		];
	}

	/** @param list<?bool> $shares */
	#[\PHPUnit\Framework\Attributes\DataProvider('downloadAttributes')]
	public function testForUserHidesDownloadWhenAShareForbidsIt(array $shares, bool $expected): void {
		$this->userFolderReturning($this->fileMock(), 'admin', array_map(fn (?bool $d): File => $this->nodeReceivedThroughShare($d), $shares));

		$this->wopiMapper->expects($this->once())
			->method('generateFileToken')
			->with($this->anything(), $this->anything(), $this->anything(), $this->anything(), $this->ceilingHidesDownload($expected), $this->anything())
			->willReturn(self::stored());

		$this->issuer()->forUser(82);
	}

	// --- forUser() ---

	public function testForUserCapturesServerHostFromUrlGenerator(): void {
		$this->userFolderReturning($this->fileMock());
		$this->urlGenerator->method('getAbsoluteURL')->with('/')->willReturn('https://nc.example.com/');

		$this->wopiMapper->expects($this->once())
			->method('generateFileToken')
			->with($this->anything(), $this->anything(), $this->anything(), $this->anything(), $this->anything(), 'https://nc.example.com/')
			->willReturn(self::stored());

		$this->issuer()->forUser(82);
	}

	public function testForUserPassesFileIdOwnerEditorVersionAndCanWrite(): void {
		$owner = $this->createMock(IUser::class);
		$owner->method('getUID')->willReturn('owner-uid');
		$this->userFolderReturning($this->fileMock(['owner' => $owner, 'updateable' => true, 'mtime' => 1700000000]));

		$this->wopiMapper->expects($this->once())
			->method('generateFileToken')
			->with(82, 'owner-uid', 'admin', '1700000000', $this->ceilingIs('Read,Write,Rename,Download,Print,Copy,Export,WriteRelative'), $this->anything())
			->willReturn(self::stored());

		$this->issuer('admin')->forUser(82);
	}

	public function testForUserCanWriteFalseWhenFileNotUpdateable(): void {
		$this->userFolderReturning($this->fileMock(['updateable' => false]));

		$this->wopiMapper->expects($this->once())
			->method('generateFileToken')
			->with($this->anything(), $this->anything(), $this->anything(), $this->anything(), $this->ceilingWrites(false), $this->anything())
			->willReturn(self::stored());

		$this->issuer()->forUser(82);
	}

	public function testForUserCanWriteWhenALaterPathIsWritable(): void {
		$this->userFolderReturning($this->fileMock(['updateable' => false]), 'admin', [$this->fileMock(['updateable' => true])]);

		$this->wopiMapper->expects($this->once())
			->method('generateFileToken')
			->with($this->anything(), $this->anything(), $this->anything(), $this->anything(), $this->ceilingWrites(true), $this->anything())
			->willReturn(self::stored());

		$this->issuer()->forUser(82);
	}

	public function testForUserOpensThroughTheWritablePath(): void {
		$writable = $this->fileMock(['updateable' => true]);
		$this->userFolderReturning($this->fileMock(['updateable' => false]), 'admin', [$writable]);
		$this->wopiMapper->method('generateFileToken')->willReturn(self::stored());

		$this->eventDispatcher->expects($this->once())
			->method('dispatchTyped')
			->with($this->callback(static fn (BeforeNodeReadEvent $event): bool => $event->getNode() === $writable));

		$this->issuer()->forUser(82);
	}

	public function testAReadOnlySessionOnAWritableFileCannotChangeIt(): void {
		$this->userFolderReturning($this->fileMock(['updateable' => true]));

		$this->wopiMapper->expects($this->once())
			->method('generateFileToken')
			->with($this->anything(), $this->anything(), $this->anything(), $this->anything(), $this->ceilingIs('Read,Download,Print,Copy,Export,WriteRelative'), $this->anything())
			->willReturn(self::stored());

		$this->issuer()->forUser(82, readOnly: true);
	}

	public function testNodesForUserIsEveryPathOfTheFile(): void {
		$first = $this->fileMock(['updateable' => false]);
		$second = $this->fileMock(['updateable' => true]);
		$this->userFolderReturning($first, 'admin', [$second]);

		$this->assertSame([$first, $second], $this->issuer()->nodesForUser(82));
	}

	/** The caller has decided something from these paths already, so a change in between must not show. */
	public function testForUserOpensOnThePathsHandedOverWithoutLookingTheFileUpAgain(): void {
		$this->rootFolder->expects($this->never())->method('getUserFolder');
		$this->wopiMapper->expects($this->once())
			->method('generateFileToken')
			->with($this->anything(), $this->anything(), $this->anything(), $this->anything(), $this->ceilingWrites(false), $this->anything())
			->willReturn(self::stored());

		$this->issuer()->forUser(82, nodes: [$this->fileMock(['updateable' => false])]);
	}

	public function testForUserThrowsWhenNoPathCanBeRead(): void {
		$this->userFolderReturning($this->fileMock(['readable' => false]));
		$this->wopiMapper->expects($this->never())->method('generateFileToken');
		$this->expectException(NotPermittedException::class);

		$this->issuer()->forUser(82);
	}

	public function testForUserSkipsAPathTheUserCannotRead(): void {
		$this->userFolderReturning($this->fileMock(['readable' => false, 'updateable' => true]), 'admin', [$this->fileMock(['updateable' => false])]);

		$this->wopiMapper->expects($this->once())
			->method('generateFileToken')
			->with($this->anything(), $this->anything(), $this->anything(), $this->anything(), $this->ceilingWrites(false), $this->anything())
			->willReturn(self::stored());

		$this->issuer()->forUser(82);
	}

	public function testForUserFallsBackToUserIdWhenFileHasNoOwner(): void {
		$this->userFolderReturning($this->fileMock(['owner' => null]));

		$this->wopiMapper->expects($this->once())
			->method('generateFileToken')
			->with($this->anything(), 'admin', $this->anything(), $this->anything(), $this->anything(), $this->anything())
			->willReturn(self::stored());

		$this->issuer('admin')->forUser(82);
	}

	public function testForUserDispatchesBeforeNodeReadEvent(): void {
		$this->userFolderReturning($this->fileMock());
		$this->wopiMapper->method('generateFileToken')->willReturn(self::stored());

		$this->eventDispatcher->expects($this->once())
			->method('dispatchTyped')
			->with($this->isInstanceOf(BeforeNodeReadEvent::class));

		$this->issuer()->forUser(82);
	}

	public function testForUserThrowsWhenFileNotReadable(): void {
		$this->userFolderReturning($this->fileMock(['readable' => false]));

		$this->expectException(NotPermittedException::class);
		$this->issuer()->forUser(82);
	}

	public function testForUserThrowsWhenFileNotFound(): void {
		$this->userFolderReturning(null);

		$this->expectException(NotPermittedException::class);
		$this->issuer()->forUser(82);
	}

	public function testForUserHandsOutTheStoredSessionAndItsToken(): void {
		$this->userFolderReturning($this->fileMock());
		$expected = self::stored();
		$this->wopiMapper->method('generateFileToken')->willReturn($expected);

		$issued = $this->issuer()->forUser(82);

		$this->assertSame($expected, $issued);
	}

	// --- forShareLink() ---

	public function testForShareLinkPropagatesGuestNameCanWriteAndHideDownload(): void {
		$this->userFolderReturning($this->fileMock(), 'owner-uid');

		$this->wopiMapper->expects($this->once())
			->method('generateGuestToken')
			->with(82, 'owner-uid', 'shareTok', null, 'Guest Name', $this->anything(), $this->ceilingIs('Read,Write,Rename'), $this->anything())
			->willReturn(self::stored());

		$this->issuer()->forShareLink(82, 'owner-uid', 'shareTok', null, 'Guest Name', true, true, null);
	}

	public function testForShareLinkBindsTheShareAndTheLoggedInVisitor(): void {
		$this->userFolderReturning($this->fileMock(), 'owner-uid');

		$this->wopiMapper->expects($this->once())
			->method('generateGuestToken')
			->with(82, 'owner-uid', 'shareTok', 'bob', 'Bob', $this->anything(), $this->ceilingIs('Read,Download,Print,Copy,Export'), $this->anything())
			->willReturn(self::stored());

		$this->issuer()->forShareLink(82, 'owner-uid', 'shareTok', 'bob', 'Bob', false, false, null);
	}

	/** A link that neither edits nor downloads opens a session that can read, and nothing a later right might add. */
	public function testANewSessionHoldsOnlyTheRightsItWasGranted(): void {
		$this->userFolderReturning($this->fileMock(), 'owner-uid');

		$this->wopiMapper->expects($this->once())
			->method('generateGuestToken')
			->with($this->anything(), $this->anything(), $this->anything(), $this->anything(), $this->anything(), $this->anything(), $this->ceilingIs('Read'), $this->anything())
			->willReturn(self::stored());

		$this->issuer()->forShareLink(82, 'owner-uid', 'shareTok', null, 'Guest', false, true, null);
	}

	/** A link session can't save a copy, whatever the link allows: where a guest's copy would go isn't settled. */
	public function testALinkSessionCannotSaveACopy(): void {
		$this->userFolderReturning($this->fileMock(), 'owner-uid');

		$this->wopiMapper->expects($this->once())
			->method('generateGuestToken')
			->with($this->anything(), $this->anything(), $this->anything(), $this->anything(), $this->anything(), $this->anything(), $this->ceilingIs('Read,Write,Rename,Download,Print,Copy,Export'), $this->anything())
			->willReturn(self::stored());

		$this->issuer()->forShareLink(82, 'owner-uid', 'shareTok', 'bob', 'Bob', true, false, null);
	}

	/** A right added to WopiRight is in no session until the issuer's rule places it. */
	public function testTheIssuersRulePlacesEveryRight(): void {
		$this->userFolderReturning($this->fileMock(['updateable' => true]));
		$widest = null;
		$this->wopiMapper->method('generateFileToken')->willReturnCallback(function (int $fileId, string $owner, string $editor, string $version, Rights $ceiling) use (&$widest): IssuedToken {
			$widest = $ceiling;
			return self::stored();
		});

		$this->issuer('admin')->forUser(82);

		foreach (WopiRight::cases() as $right) {
			$this->assertTrue($widest?->has($right), $right->name . ' is placed by the issuer\'s rule');
		}
	}

	public function testForShareLinkResolvesFileViaOwnerFolderNotCurrentUser(): void {
		$folder = $this->createMock(Folder::class);
		$folder->method('getFirstNodeById')->willReturn($this->fileMock());
		$this->rootFolder->expects($this->once())->method('getUserFolder')->with('owner-uid')->willReturn($folder);
		$this->wopiMapper->method('generateGuestToken')->willReturn(self::stored());

		// The issuer's own userId ('current-user') must play no part in a guest
		// token - the file is resolved via the file OWNER's folder, since guests
		// have no folder of their own.
		$this->issuer('current-user')->forShareLink(82, 'owner-uid', 'shareTok', null, 'Guest', true, false, null);
	}

	public function testForShareLinkCapturesServerHostFromUrlGenerator(): void {
		$this->userFolderReturning($this->fileMock(), 'owner-uid');
		$this->urlGenerator->method('getAbsoluteURL')->with('/')->willReturn('https://nc.example.com/');

		$this->wopiMapper->expects($this->once())
			->method('generateGuestToken')
			->with($this->anything(), $this->anything(), $this->anything(), $this->anything(), $this->anything(), $this->anything(), $this->anything(), 'https://nc.example.com/')
			->willReturn(self::stored());

		$this->issuer()->forShareLink(82, 'owner-uid', 'shareTok', null, 'Guest', true, false, null);
	}

	public function testForShareLinkDispatchesBeforeNodeReadEvent(): void {
		$this->userFolderReturning($this->fileMock(), 'owner-uid');
		$this->wopiMapper->method('generateGuestToken')->willReturn(self::stored());

		$this->eventDispatcher->expects($this->once())
			->method('dispatchTyped')
			->with($this->isInstanceOf(BeforeNodeReadEvent::class));

		$this->issuer()->forShareLink(82, 'owner-uid', 'shareTok', null, 'Guest', true, false, null);
	}

	public function testForShareLinkThrowsWhenFileNotReadable(): void {
		$this->userFolderReturning($this->fileMock(['readable' => false]), 'owner-uid');

		$this->expectException(NotPermittedException::class);
		$this->issuer()->forShareLink(82, 'owner-uid', 'shareTok', null, 'Guest', true, false, null);
	}

	public function testForShareLinkThrowsWhenFileNotFound(): void {
		$this->userFolderReturning(null, 'owner-uid');

		$this->expectException(NotPermittedException::class);
		$this->issuer()->forShareLink(82, 'owner-uid', 'shareTok', null, 'Guest', true, false, null);
	}

	/** @return array<string, array{?string, string}> */
	public static function sharePasswords(): array {
		return [
			'a link with a password' => ['stored-password-hash', hash('sha256', 'stored-password-hash')],
			'a link without one' => [null, hash('sha256', '')],
		];
	}

	/** The session keeps a fingerprint of the share's stored password hash, never the hash itself. */
	#[DataProvider('sharePasswords')]
	public function testForShareLinkStoresTheFingerprintOfTheSharesPassword(?string $sharePassword, string $fingerprint): void {
		$this->userFolderReturning($this->fileMock(), 'owner-uid');
		$this->wopiMapper->expects($this->once())
			->method('generateGuestToken')
			->with($this->anything(), $this->anything(), $this->anything(), $this->anything(), $this->anything(), $this->anything(), $this->anything(), $this->anything(), $fingerprint)
			->willReturn(self::stored());

		$this->issuer()->forShareLink(82, 'owner-uid', 'shareTok', null, 'Guest', true, false, $sharePassword);
	}

	public function testForShareLinkHandsOutTheStoredSessionAndItsToken(): void {
		$this->userFolderReturning($this->fileMock(), 'owner-uid');
		$expected = self::stored();
		$this->wopiMapper->method('generateGuestToken')->willReturn($expected);

		$issued = $this->issuer()->forShareLink(82, 'owner-uid', 'shareTok', null, 'Guest', true, false, null);

		$this->assertSame($expected, $issued);
	}

	/** The session that saved the copy: alice's, read-only, ending at 5000. */
	private static function creator(): Wopi {
		return Wopi::fromParams([
			'editorUid' => 'alice',
			'rightsCeiling' => 'Read,Download,Print,Copy,Export,WriteRelative',
			'expiry' => 5000,
			'serverHost' => 'https://cloud.example/nc/',
		]);
	}

	private function copyMock(): File&MockObject {
		$copy = $this->createMock(File::class);
		$copy->method('getId')->willReturn(901);
		return $copy;
	}

	/**
	 * WOPI requests carry no logged-in user: the copy opens for the creator's editor, with their own
	 * rights on it. Saved from a document they could only read, the copy is theirs to edit.
	 */
	public function testACopyOpensForTheCreatorsEditorWithTheirRightsOnIt(): void {
		$this->userFolderReturning($this->fileMock(['updateable' => true]), 'alice');

		$this->wopiMapper->expects($this->once())
			->method('generateFileToken')
			->with(901, 'alice', 'alice', '1700000000', $this->ceilingIs('Read,Write,Rename,Download,Print,Copy,Export,WriteRelative'), 'https://cloud.example/nc/', 5000)
			->willReturn(self::stored());

		$this->issuer(null)->forCopy(self::creator(), $this->copyMock());
	}

	/** The request comes from the editor server, so its address is not one to give the browser unless there is no other. */
	public function testACopyOfASessionWithoutAnAddressTakesTheRequests(): void {
		$creator = self::creator();
		$creator->setServerHost('');
		$this->userFolderReturning($this->fileMock(), 'alice');
		$this->urlGenerator->method('getAbsoluteURL')->with('/')->willReturn('http://nextcloud.internal/');

		$this->wopiMapper->expects($this->once())
			->method('generateFileToken')
			->with($this->anything(), $this->anything(), $this->anything(), $this->anything(), $this->anything(), 'http://nextcloud.internal/', 5000)
			->willReturn(self::stored());

		$this->issuer(null)->forCopy($creator, $this->copyMock());
	}

	public function testACopyTheEditorCantReachGetsNoSession(): void {
		$this->userFolderReturning(null, 'alice');
		$this->wopiMapper->expects($this->never())->method('generateFileToken');

		$this->expectException(NotPermittedException::class);
		$this->issuer(null)->forCopy(self::creator(), $this->copyMock());
	}

	public function testOpeningACopyIsAuditedAsARead(): void {
		$this->userFolderReturning($this->fileMock(), 'alice');
		$this->wopiMapper->method('generateFileToken')->willReturn(self::stored());

		$this->eventDispatcher->expects($this->once())
			->method('dispatchTyped')
			->with($this->isInstanceOf(BeforeNodeReadEvent::class));

		$this->issuer(null)->forCopy(self::creator(), $this->copyMock());
	}

	/** A session opened from the editor page has no creator to end by. */
	public function testAUsersSessionIsNotCappedByAnother(): void {
		$this->userFolderReturning($this->fileMock());

		$this->wopiMapper->expects($this->once())
			->method('generateFileToken')
			->with($this->anything(), $this->anything(), $this->anything(), $this->anything(), $this->anything(), $this->anything(), null)
			->willReturn(self::stored());

		$this->issuer()->forUser(82);
	}
}
