<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Tests\Unit\Service;

use OCA\Office\Db\WopiLockMapper;
use OCA\Office\Db\WopiMapper;
use OCA\Office\Service\SessionFilesInFolder;
use OCP\Files\Cache\ICacheEntry;
use OCP\Files\Cache\IFileAccess;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

final class SessionFilesInFolderTest extends TestCase {
	private const int STORAGE = 3;

	private IFileAccess&MockObject $fileAccess;
	private WopiMapper&MockObject $wopiMapper;
	private WopiLockMapper&MockObject $wopiLockMapper;
	/** @var array<int, array{int, string}> the file cache: storage and path by file ID */
	private array $cache = [];
	private int $pagesRead = 0;

	protected function setUp(): void {
		$this->fileAccess = $this->createMock(IFileAccess::class);
		$this->wopiMapper = $this->createMock(WopiMapper::class);
		$this->wopiLockMapper = $this->createMock(WopiLockMapper::class);

		$this->fileAccess->method('getByFileId')->willReturnCallback(fn (int $id): ?ICacheEntry => isset($this->cache[$id]) ? $this->entry($id) : null);
		$this->fileAccess->method('getByFileIdsInStorage')->willReturnCallback(function (array $ids, int $storage): array {
			$entries = [];
			foreach ($ids as $id) {
				if (isset($this->cache[$id]) && $this->cache[$id][0] === $storage) {
					$entries[$id] = $this->entry($id);
				}
			}
			return $entries;
		});
	}

	private function entry(int $id): ICacheEntry {
		$entry = $this->createMock(ICacheEntry::class);
		$entry->method('getId')->willReturn($id);
		$entry->method('getStorageId')->willReturn($this->cache[$id][0]);
		$entry->method('getPath')->willReturn($this->cache[$id][1]);
		return $entry;
	}

	/**
	 * A mapper holding rows for these file IDs, paged as getLiveFileIdsAfter() does.
	 *
	 * @param int[] $fileIds
	 */
	private function holding((WopiMapper&MockObject)|(WopiLockMapper&MockObject) $mapper, array $fileIds): void {
		sort($fileIds);
		$mapper->method('getLiveFileIdsAfter')->willReturnCallback(function (int $after, int $limit) use ($fileIds): array {
			$this->pagesRead++;
			return array_slice(array_values(array_filter($fileIds, static fn (int $id): bool => $id > $after)), 0, $limit);
		});
	}

	private function find(int $folderId): array {
		$ids = (new SessionFilesInFolder($this->fileAccess, $this->wopiMapper, $this->wopiLockMapper))->find($folderId);
		sort($ids);
		return $ids;
	}

	public function testFindsFilesWithTokensOrLocksAtAnyDepthUnderTheFolder(): void {
		$this->cache = [
			10 => [self::STORAGE, 'files/dir'],
			11 => [self::STORAGE, 'files/dir/a.odt'],
			12 => [self::STORAGE, 'files/dir/sub/b.odt'],
			13 => [self::STORAGE, 'files/dir/sub/c.odt'],
			20 => [self::STORAGE, 'files/other.odt'],
		];
		$this->holding($this->wopiMapper, [11, 12, 20]);
		$this->holding($this->wopiLockMapper, [13, 11]);

		$this->assertSame([11, 12, 13], $this->find(10));
	}

	public function testLeavesASiblingWhoseNameStartsWithTheFolders(): void {
		$this->cache = [
			10 => [self::STORAGE, 'files/dir'],
			11 => [self::STORAGE, 'files/dir/a.odt'],
			21 => [self::STORAGE, 'files/dir2/a.odt'],
			22 => [self::STORAGE, 'files/dir.odt'],
		];
		$this->holding($this->wopiMapper, [11, 21, 22]);
		$this->holding($this->wopiLockMapper, []);

		$this->assertSame([11], $this->find(10));
	}

	public function testLeavesFilesInOtherStorages(): void {
		$this->cache = [
			10 => [self::STORAGE, 'files/dir'],
			11 => [self::STORAGE + 1, 'files/dir/a.odt'],
		];
		$this->holding($this->wopiMapper, [11]);
		$this->holding($this->wopiLockMapper, [11]);

		$this->assertSame([], $this->find(10));
	}

	public function testAFolderAtTheRootOfItsStorageHoldsEveryFileInIt(): void {
		$this->cache = [
			10 => [self::STORAGE, ''],
			11 => [self::STORAGE, 'a.odt'],
			12 => [self::STORAGE, 'sub/b.odt'],
		];
		$this->holding($this->wopiMapper, [11, 12]);
		$this->holding($this->wopiLockMapper, []);

		$this->assertSame([11, 12], $this->find(10));
	}

	public function testReadsSessionsPageByPage(): void {
		$this->cache = [10 => [self::STORAGE, 'files/dir']];
		$fileIds = range(100, 2600);
		foreach ($fileIds as $id) {
			$this->cache[$id] = [self::STORAGE, $id % 2 === 0 ? 'files/dir/' . $id : 'files/elsewhere/' . $id];
		}
		$this->holding($this->wopiMapper, $fileIds);
		$this->holding($this->wopiLockMapper, []);

		$this->assertSame(array_values(array_filter($fileIds, static fn (int $id): bool => $id % 2 === 0)), $this->find(10));
		// 2501 token files in pages of 1000, then one empty page of locks.
		$this->assertSame(4, $this->pagesRead);
	}

	public function testFindsTheFilesWithSessionsInAStorage(): void {
		$this->cache = [
			11 => [self::STORAGE, 'files/a.odt'],
			12 => [self::STORAGE, 'files_trashbin/files/b.odt.d1'],
			21 => [self::STORAGE + 1, 'files/c.odt'],
		];
		$this->holding($this->wopiMapper, [11, 21]);
		$this->holding($this->wopiLockMapper, [12]);

		$ids = (new SessionFilesInFolder($this->fileAccess, $this->wopiMapper, $this->wopiLockMapper))->findInStorage(self::STORAGE);
		sort($ids);

		$this->assertSame([11, 12], $ids);
	}

	public function testAFolderNoLongerInTheFileCacheHasNothingUnderIt(): void {
		$this->holding($this->wopiMapper, [11]);
		$this->holding($this->wopiLockMapper, [11]);

		$this->assertSame([], $this->find(10));
		$this->assertSame(0, $this->pagesRead);
	}
}
