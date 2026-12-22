<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Tests\Unit\Service;

use OCA\Office\Db\LegacyAppHolds;
use OCA\Office\Service\LegacyAppLockRelease;
use OCP\Files\File;
use OCP\Files\IRootFolder;
use OCP\Files\Lock\ILock;
use OCP\Files\Lock\ILockManager;
use OCP\Files\Lock\LockContext;
use OCP\PreConditionNotMetException;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * The lock manager here models files_lock (nextcloud/files_lock 12b8b11, LockProvider::unlock and
 * LockService::canUnlock): one lock per file; unlocking a file without a lock, or one held by a
 * different owner or type, throws PreConditionNotMetException.
 */
final class LegacyAppLockReleaseTest extends TestCase {
	/** @var array<int, array{int, string}> file id => [lock type, owner] */
	private array $locks = [];
	/** @var list<int> files on no mounted storage */
	private array $unreachable = [];
	private bool $providerAvailable = true;
	/** @var list<int> files whose lock another run releases just before this one does */
	private array $releasedElsewhere = [];
	/** the lock table can't be read from this read on; null for never */
	private ?int $unreadableFrom = null;
	/** @var list<string> the apps whose locks were looked up */
	private array $lookedUp = [];

	private function release(string $appId): array {
		$holds = $this->createStub(LegacyAppHolds::class);
		$holds->method('appLockedFileIds')->willReturnCallback(function (string $owner): array {
			$this->lookedUp[] = $owner;
			if ($this->unreadableFrom !== null && count($this->lookedUp) >= $this->unreadableFrom) {
				throw new \RuntimeException('database gone');
			}
			$ids = [];
			foreach ($this->locks as $fileId => [$type, $lockOwner]) {
				if ($type === ILock::TYPE_APP && $lockOwner === $owner) {
					$ids[] = $fileId;
				}
			}
			return [...$ids, ...$this->unreachable];
		});
		$rootFolder = $this->createStub(IRootFolder::class);
		$rootFolder->method('getFirstNodeById')->willReturnCallback(function (int $id): ?File {
			if (in_array($id, $this->unreachable, true)) {
				return null;
			}
			$file = $this->createStub(File::class);
			$file->method('getId')->willReturn($id);
			return $file;
		});
		$lockManager = $this->createStub(ILockManager::class);
		$lockManager->method('isLockProviderAvailable')->willReturnCallback(fn (): bool => $this->providerAvailable);
		$lockManager->method('unlock')->willReturnCallback(function (LockContext $context): void {
			$id = $context->getNode()->getId();
			if (in_array($id, $this->releasedElsewhere, true)) {
				unset($this->locks[$id]);
			}
			if (!isset($this->locks[$id])) {
				throw new PreConditionNotMetException('No lock found');
			}
			[$type, $owner] = $this->locks[$id];
			if ($type !== $context->getType() || $owner !== $context->getOwner()) {
				throw new PreConditionNotMetException('Unauth unlock');
			}
			unset($this->locks[$id]);
		});

		return (new LegacyAppLockRelease($holds, $rootFolder, $lockManager, new NullLogger()))->release($appId);
	}

	public function testReleasesEveryAppLockTheAppHolds(): void {
		$this->locks = [10 => [ILock::TYPE_APP, 'richdocuments'], 11 => [ILock::TYPE_APP, 'richdocuments']];

		$this->assertSame(['released' => 2, 'not_released' => []], $this->release('richdocuments'));
		$this->assertSame([], $this->locks);
	}

	public function testLeavesLocksOfUsersAndOtherAppsAlone(): void {
		$this->locks = [
			10 => [ILock::TYPE_APP, 'eurooffice'],
			11 => [ILock::TYPE_USER, 'bob'],
			12 => [ILock::TYPE_APP, 'office'],
			13 => [ILock::TYPE_APP, 'richdocuments'],
		];

		$this->assertSame(['released' => 1, 'not_released' => []], $this->release('richdocuments'));
		$this->assertSame([10, 11, 12], array_keys($this->locks));
	}

	public function testReportsALockItCouldNotRelease(): void {
		$this->locks = [10 => [ILock::TYPE_APP, 'eurooffice']];
		$this->unreachable = [77];

		$this->assertSame(['released' => 1, 'not_released' => [77]], $this->release('eurooffice'));
	}

	public function testWithoutALockProviderReportsTheStoredLocksAsNotReleased(): void {
		$this->providerAvailable = false;
		$this->locks = [10 => [ILock::TYPE_APP, 'richdocuments']];

		$this->assertSame(['released' => 0, 'not_released' => [10]], $this->release('richdocuments'));
	}

	public function testALockAnotherRunReleasedMeanwhileCountsAsReleased(): void {
		$this->locks = [10 => [ILock::TYPE_APP, 'richdocuments'], 11 => [ILock::TYPE_APP, 'richdocuments']];
		$this->releasedElsewhere = [10];

		$this->assertSame(['released' => 2, 'not_released' => []], $this->release('richdocuments'));
	}

	public function testLocksThatCanNotBeListedDoNotFailTheSwitch(): void {
		$this->locks = [10 => [ILock::TYPE_APP, 'richdocuments']];
		$this->unreadableFrom = 1;

		$this->assertSame(['released' => 0, 'not_released' => null], $this->release('richdocuments'));
	}

	public function testAFailedUnlockStaysReportedWhenTheLocksCanNotBeReadAgain(): void {
		$this->unreachable = [77];
		$this->unreadableFrom = 2;

		$this->assertSame(['released' => 0, 'not_released' => [77]], $this->release('richdocuments'));
	}
}
