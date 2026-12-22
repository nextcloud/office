<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Tests\Unit\Listener;

use OCA\Office\Db\WopiLockMapper;
use OCA\Office\Listener\AppDisabledListener;
use OCA\Office\Service\FilesLockMirror;
use OCA\Office\Service\LogThrottle;
use OCP\App\Events\AppDisableEvent;
use OCP\Files\Cache\IFileAccess;
use OCP\Files\IRootFolder;
use OCP\Files\Lock\ILockManager;
use OCP\ICacheFactory;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

final class AppDisabledListenerTest extends TestCase {
	/** @return array<string, array{string, int}> */
	public static function disabledApps(): array {
		return [
			'this app' => ['office', 1],
			'another app' => ['files_sharing', 0],
		];
	}

	#[DataProvider('disabledApps')]
	public function testReleasesTheFilesLocksOnlyWhenThisAppIsDisabled(string $appId, int $releases): void {
		$lockManager = $this->createMock(ILockManager::class);
		$lockManager->method('isLockProviderAvailable')->willReturn(true);
		$locks = $this->createMock(WopiLockMapper::class);
		$locks->expects($this->exactly($releases))->method('lockedFileIds')->willReturn([]);
		$listener = new AppDisabledListener(new FilesLockMirror($lockManager, $this->createMock(IRootFolder::class), $locks, $this->createMock(LoggerInterface::class), $this->createMock(IUserSession::class), $this->createMock(IFileAccess::class), new LogThrottle($this->createMock(ICacheFactory::class))), $this->createMock(LoggerInterface::class));

		$listener->handle(new AppDisableEvent($appId));
	}

	public function testAFailureIsLoggedAndDoesNotFailTheDisable(): void {
		$lockManager = $this->createMock(ILockManager::class);
		$lockManager->method('isLockProviderAvailable')->willReturn(true);
		$locks = $this->createMock(WopiLockMapper::class);
		$locks->method('lockedFileIds')->willThrowException(new \RuntimeException('database gone'));
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('error');
		$listener = new AppDisabledListener(new FilesLockMirror($lockManager, $this->createMock(IRootFolder::class), $locks, $logger, $this->createMock(IUserSession::class), $this->createMock(IFileAccess::class), new LogThrottle($this->createMock(ICacheFactory::class))), $logger);

		$listener->handle(new AppDisableEvent('office'));
	}
}
