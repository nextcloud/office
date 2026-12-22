<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Tests\Unit\BackgroundJob;

use OCA\Office\BackgroundJob\ForgetRemovedFilesJob;
use OCA\Office\Db\WriteCounts;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Files\Cache\ICacheEntry;
use OCP\Files\Cache\IFileAccess;
use PHPUnit\Framework\TestCase;

final class ForgetRemovedFilesJobTest extends TestCase {
	/** @var list<int> files with a count */
	private array $counted = [];
	/** @var list<int> files the server still has */
	private array $existing = [];

	public function testForgetsRemovedFilesInEveryBatch(): void {
		$this->counted = range(1, 1200);
		$this->existing = array_values(array_diff($this->counted, [3, 700, 1200]));

		$this->runJob();

		$this->assertSame($this->existing, $this->counted);
	}

	private function runJob(): void {
		$counts = $this->createMock(WriteCounts::class);
		$counts->method('fileIdsAfter')->willReturnCallback(fn (int $after, int $limit): array => array_slice(array_values(array_filter($this->counted, static fn (int $id): bool => $id > $after)), 0, $limit));
		$counts->method('forget')->willReturnCallback(function (array $ids): void {
			$this->counted = array_values(array_diff($this->counted, $ids));
		});
		$files = $this->createMock(IFileAccess::class);
		$files->method('getByFileIds')->willReturnCallback(function (array $ids): array {
			return array_map(function (int $id): ICacheEntry {
				$entry = $this->createMock(ICacheEntry::class);
				$entry->method('getId')->willReturn($id);
				return $entry;
			}, array_values(array_intersect($ids, $this->existing)));
		});

		$job = new ForgetRemovedFilesJob($this->createMock(ITimeFactory::class), $counts, $files);
		(new \ReflectionMethod($job, 'run'))->invoke($job, null);
	}
}
