<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Tests\Unit\Service;

use OCA\Office\Db\Wopi;
use OCA\Office\Service\WopiFileLocation;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\NotFoundException;
use OCP\Files\NotPermittedException;
use OCP\IURLGenerator;
use OCP\User\Exceptions\UserNotFoundException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

final class WopiFileLocationTest extends TestCase {
	private const PATH = '/index.php/apps/files/files/82?dir=/Reports&openfile=false';

	public function testLinksToTheFilesViewOfTheFolderWithTheFileIdAndOpenfileFalse(): void {
		$urlGenerator = $this->urlGenerator();
		$urlGenerator->expects($this->once())->method('linkToRoute')
			->with('files.view.indexViewFileid', ['view' => 'files', 'fileid' => 82, 'dir' => '/Reports', 'openfile' => 'false'])
			->willReturn(self::PATH);

		$fields = (new WopiFileLocation($urlGenerator, $this->rootFolder('/Reports')))->breadcrumb($this->token(), $this->file('Reports'));

		$this->assertSame('https://cloud.example' . self::PATH, $fields['BreadcrumbFolderUrl'] ?? null);
	}

	/**
	 * CheckFileInfo comes from the editor server, which with callback_url set reaches Nextcloud
	 * by an address the user's browser may not: the link must not be built on it.
	 */
	public function testBuildsTheLinkOnTheAddressTheBrowserOpenedTheEditorFromNotTheEditorServers(): void {
		$urlGenerator = $this->urlGenerator('/cloud');
		$urlGenerator->method('linkToRoute')->willReturn('/cloud' . self::PATH);
		$urlGenerator->expects($this->never())->method('linkToRouteAbsolute');
		$urlGenerator->expects($this->never())->method('getAbsoluteURL');
		$token = $this->token();
		$token->setServerHost('https://cloud.example/cloud/');

		$fields = (new WopiFileLocation($urlGenerator, $this->rootFolder('/Reports')))->breadcrumb($token, $this->file('Reports'));

		$this->assertSame('https://cloud.example/cloud' . self::PATH, $fields['BreadcrumbFolderUrl'] ?? null);
	}

	/**
	 * Whether a link carries /index.php depends on the web server of the request it is built in:
	 * the editor server's may rewrite to the front controller where the browser's doesn't.
	 */
	#[DataProvider('webRoots')]
	public function testLinksThroughIndexPhpEvenWhenTheEditorServersRequestLeavesItOut(string $webroot): void {
		$urlGenerator = $this->urlGenerator($webroot);
		$urlGenerator->method('linkToRoute')->willReturn($webroot . '/apps/files/files/82?dir=/Reports&openfile=false');
		$token = $this->token();
		$token->setServerHost('https://cloud.example' . $webroot . '/');

		$fields = (new WopiFileLocation($urlGenerator, $this->rootFolder('/Reports')))->breadcrumb($token, $this->file('Reports'));

		$this->assertSame('https://cloud.example' . $webroot . self::PATH, $fields['BreadcrumbFolderUrl'] ?? null);
	}

	/** @return array<string, array{string}> */
	public static function webRoots(): array {
		return ['at the root' => [''], 'under a web root' => ['/cloud']];
	}

	/** With Files disabled its route doesn't resolve, and a link to Nextcloud's root would be no location. */
	public function testSendsNoLocationWhenFilesHasNoRouteForIt(): void {
		$urlGenerator = $this->urlGenerator();
		$urlGenerator->method('linkToRoute')->willReturn('');

		$this->assertSame([], (new WopiFileLocation($urlGenerator, $this->rootFolder('/Reports')))->breadcrumb($this->token(), $this->file('Reports')));
	}

	/** @return array<string, array{string}> */
	public static function addressesABrowserCannotOpen(): array {
		return [
			'none' => [''],
			// The column's default, which has no scheme: the link would resolve relative to the editor.
			'no scheme' => ['localhost'],
			'another scheme' => ['javascript:alert(1)//'],
			'a scheme not at the start' => ['x https://cloud.example/'],
		];
	}

	#[DataProvider('addressesABrowserCannotOpen')]
	public function testSendsNoLocationWithoutAnAddressTheBrowserCanOpen(string $serverHost): void {
		$token = $this->token();
		$token->setServerHost($serverHost);

		$this->assertSame([], $this->breadcrumb($token, $this->file('Reports'), '/Reports'));
	}

	/**
	 * A share recipient reaches the owner's file through their own mount, under the name they
	 * gave it: the location is that one, never the owner's.
	 */
	public function testLocatesTheFileInTheEditorsOwnFilesNotTheOwners(): void {
		$userFolder = $this->createMock(Folder::class);
		$userFolder->method('getRelativePath')->with('/alice/files/parent')->willReturn('/Mine');
		$rootFolder = $this->createMock(IRootFolder::class);
		$rootFolder->expects($this->once())->method('getUserFolder')->with('alice')->willReturn($userFolder);
		$urlGenerator = $this->urlGenerator();
		$urlGenerator->expects($this->once())->method('linkToRoute')
			->with('files.view.indexViewFileid', $this->callback(static fn (array $arguments): bool => $arguments['dir'] === '/Mine'))
			->willReturn(self::PATH);
		$token = $this->token();
		$token->setOwnerUid('bob');

		$fields = (new WopiFileLocation($urlGenerator, $rootFolder))->breadcrumb($token, $this->file('Mine'));

		$this->assertSame('Mine', $fields['BreadcrumbFolderName'] ?? null);
	}

	public function testNamesTheFolderTheFileIsIn(): void {
		$fields = $this->breadcrumb($this->token(), $this->file('Reports'), '/Reports');

		$this->assertSame('Reports', $fields['BreadcrumbFolderName'] ?? null);
	}

	public function testNamesNoFolderForAFileInTheHomeFolder(): void {
		$fields = $this->breadcrumb($this->token(), $this->file('files'), '/');

		$this->assertArrayHasKey('BreadcrumbFolderUrl', $fields);
		$this->assertArrayNotHasKey('BreadcrumbFolderName', $fields);
	}

	public function testSendsNoLocationWhenTheParentCannotBeFound(): void {
		$file = $this->createMock(File::class);
		$file->method('getId')->willReturn(82);
		$file->method('getParent')->willThrowException(new NotFoundException());

		$this->assertSame([], $this->breadcrumb($this->token(), $file, '/Reports'));
	}

	/** @return array<string, array{\Throwable}> */
	public static function userFolderFailures(): array {
		return [
			'no such user' => [new UserNotFoundException()],
			'not permitted' => [new NotPermittedException()],
		];
	}

	#[DataProvider('userFolderFailures')]
	public function testSendsNoLocationWithoutTheEditorsFolder(\Throwable $failure): void {
		$rootFolder = $this->createMock(IRootFolder::class);
		$rootFolder->method('getUserFolder')->willThrowException($failure);

		$this->assertSame([], (new WopiFileLocation($this->urlGenerator(), $rootFolder))->breadcrumb($this->token(), $this->file('Reports')));
	}

	public function testSendsNoLocationForAFolderOutsideTheEditorsTree(): void {
		$this->assertSame([], $this->breadcrumb($this->token(), $this->file('Reports'), null));
	}

	/** @return array<string, array{?string}> */
	public static function noEditor(): array {
		return ['null' => [null], 'empty' => ['']];
	}

	#[DataProvider('noEditor')]
	public function testLooksUpNoFolderWithoutAnEditor(?string $editorUid): void {
		$rootFolder = $this->createMock(IRootFolder::class);
		$rootFolder->expects($this->never())->method('getUserFolder');
		$token = $this->token();
		$token->setEditorUid($editorUid);

		$this->assertSame([], (new WopiFileLocation($this->urlGenerator(), $rootFolder))->breadcrumb($token, $this->file('Reports')));
	}

	public function testGivesAShareSessionNoLocation(): void {
		$rootFolder = $this->createMock(IRootFolder::class);
		$rootFolder->expects($this->never())->method('getUserFolder');
		$token = $this->token();
		$token->setShareToken('link-token');

		$this->assertSame([], (new WopiFileLocation($this->urlGenerator(), $rootFolder))->breadcrumb($token, $this->file('Reports')));
	}

	/** @return array<string, string> */
	private function breadcrumb(Wopi $token, File $file, ?string $relativeParentPath): array {
		$urlGenerator = $this->urlGenerator();
		$urlGenerator->method('linkToRoute')->willReturn(self::PATH);
		return (new WopiFileLocation($urlGenerator, $this->rootFolder($relativeParentPath)))->breadcrumb($token, $file);
	}

	private function urlGenerator(string $webroot = ''): IURLGenerator&MockObject {
		$urlGenerator = $this->createMock(IURLGenerator::class);
		$urlGenerator->method('getWebroot')->willReturn($webroot);
		return $urlGenerator;
	}

	private function rootFolder(?string $relativeParentPath): IRootFolder {
		$userFolder = $this->createMock(Folder::class);
		$userFolder->method('getRelativePath')->willReturnCallback(
			static fn (string $path): ?string => $path === '/alice/files/parent' ? $relativeParentPath : null,
		);
		$rootFolder = $this->createMock(IRootFolder::class);
		$rootFolder->method('getUserFolder')->willReturnCallback(
			fn (string $uid): Folder => $uid === 'alice' ? $userFolder : throw new NotFoundException(),
		);
		return $rootFolder;
	}

	private function file(string $parentName): File {
		$parent = $this->createMock(Folder::class);
		$parent->method('getPath')->willReturn('/alice/files/parent');
		$parent->method('getName')->willReturn($parentName);
		$file = $this->createMock(File::class);
		$file->method('getId')->willReturn(82);
		$file->method('getParent')->willReturn($parent);
		return $file;
	}

	private function token(): Wopi {
		$wopi = new Wopi();
		$wopi->setFileid(82);
		$wopi->setOwnerUid('alice');
		$wopi->setEditorUid('alice');
		$wopi->setServerHost('https://cloud.example/');
		return $wopi;
	}
}
