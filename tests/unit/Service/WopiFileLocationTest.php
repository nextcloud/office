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
use PHPUnit\Framework\TestCase;

final class WopiFileLocationTest extends TestCase {
	private const LINK = 'http://nc.local/index.php/apps/files/files/82?dir=/Reports&openfile=false';

	public function testLinksToTheFileInTheFolderTheSessionReachesItThroughWithoutOpeningIt(): void {
		$urlGenerator = $this->createMock(IURLGenerator::class);
		$urlGenerator->expects($this->once())->method('linkToRouteAbsolute')
			->with('files.view.indexViewFileid', ['view' => 'files', 'fileid' => 82, 'dir' => '/Reports', 'openfile' => 'false'])
			->willReturn(self::LINK);

		$fields = (new WopiFileLocation($urlGenerator, $this->rootFolder('/Reports')))->breadcrumb($this->token(), $this->file('Reports'));

		$this->assertSame(self::LINK, $fields['BreadcrumbFolderUrl'] ?? null);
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

		$this->assertSame([], (new WopiFileLocation($this->createMock(IURLGenerator::class), $rootFolder))->breadcrumb($this->token(), $this->file('Reports')));
	}

	public function testSendsNoLocationForAFolderOutsideTheEditorsTree(): void {
		$this->assertSame([], $this->breadcrumb($this->token(), $this->file('Reports'), null));
	}

	public function testSendsNoLocationWithoutAnEditor(): void {
		$token = $this->token();
		$token->setEditorUid('');

		$this->assertSame([], $this->breadcrumb($token, $this->file('Reports'), '/Reports'));
	}

	public function testGivesAShareSessionNoLocation(): void {
		$token = $this->token();
		$token->setShareToken('link-token');

		$this->assertSame([], $this->breadcrumb($token, $this->file('Reports'), '/Reports'));
	}

	/** @return array<string, string> */
	private function breadcrumb(Wopi $token, File $file, ?string $relativeParentPath): array {
		$urlGenerator = $this->createMock(IURLGenerator::class);
		$urlGenerator->method('linkToRouteAbsolute')->willReturn(self::LINK);
		return (new WopiFileLocation($urlGenerator, $this->rootFolder($relativeParentPath)))->breadcrumb($token, $file);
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
		return $wopi;
	}
}
