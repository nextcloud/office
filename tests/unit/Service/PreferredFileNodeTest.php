<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Tests\Unit\Service;

use OCA\Office\Service\PreferredFileNode;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\Node;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PreferredFileNodeTest extends TestCase {
	/**
	 * Each path as [readable, updateable], or 'folder'; the expected pick by index, or null.
	 *
	 * @return array<string, array{list<array{bool, bool}|'folder'>, ?int}>
	 */
	public static function paths(): array {
		return [
			'no paths' => [[], null],
			'one writable path' => [[[true, true]], 0],
			'read-only first, writable second' => [[[true, false], [true, true]], 1],
			'two read-only paths' => [[[true, false], [true, false]], 0],
			'writable but unreadable first' => [[[false, true], [true, false]], 1],
			'nothing readable' => [[[false, true], [false, false]], null],
			'a folder is never picked' => [['folder', [true, false]], 1],
		];
	}

	/** @param list<array{bool, bool}|'folder'> $paths */
	#[DataProvider('paths')]
	public function testPicksTheFirstWritableElseTheFirstReadablePath(array $paths, ?int $expected): void {
		$nodes = array_map(fn (array|string $path): Node => $this->node($path), $paths);

		$this->assertSame($expected === null ? null : $nodes[$expected], PreferredFileNode::among($nodes));
	}

	/** @param array{bool, bool}|'folder' $path */
	private function node(array|string $path): Node {
		if ($path === 'folder') {
			$folder = $this->createMock(Folder::class);
			$folder->method('isReadable')->willReturn(true);
			$folder->method('isUpdateable')->willReturn(true);
			return $folder;
		}
		$file = $this->createMock(File::class);
		$file->method('isReadable')->willReturn($path[0]);
		$file->method('isUpdateable')->willReturn($path[1]);
		return $file;
	}
}
