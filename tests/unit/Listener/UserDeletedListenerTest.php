<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Tests\Unit\Listener;

use OCA\Office\Db\PostponedSaves;
use OCA\Office\Db\WopiLockMapper;
use OCA\Office\Db\WopiMapper;
use OCA\Office\Listener\UserDeletedListener;
use OCA\Office\Service\SessionFilesInFolder;
use OCP\EventDispatcher\Event;
use OCP\Files\Config\IMountProviderCollection;
use OCP\Files\Mount\IMountPoint;
use OCP\IUser;
use OCP\User\Events\BeforeUserDeletedEvent;
use OCP\User\Events\UserDeletedEvent;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

final class UserDeletedListenerTest extends TestCase {
	private const int HOME_STORAGE = 5;

	private WopiMapper&MockObject $wopiMapper;
	private WopiLockMapper&MockObject $wopiLockMapper;
	private PostponedSaves&MockObject $postponedSaves;
	private SessionFilesInFolder&MockObject $sessionFilesInFolder;
	private IMountProviderCollection&MockObject $mountProviderCollection;
	private LoggerInterface&MockObject $logger;
	private UserDeletedListener $listener;
	/** @var list<string> */
	private array $calls = [];

	protected function setUp(): void {
		$this->wopiMapper = $this->createMock(WopiMapper::class);
		$this->wopiLockMapper = $this->createMock(WopiLockMapper::class);
		$this->postponedSaves = $this->createMock(PostponedSaves::class);
		$this->sessionFilesInFolder = $this->createMock(SessionFilesInFolder::class);
		$this->mountProviderCollection = $this->createMock(IMountProviderCollection::class);
		$this->logger = $this->createMock(LoggerInterface::class);
		$this->wopiMapper->method('deleteByUser')->willReturnCallback(function (string $uid): void {
			$this->calls[] = 'tokens of ' . $uid;
		});
		$this->wopiMapper->method('deleteByFileIds')->willReturnCallback(function (array $ids): void {
			$this->calls[] = 'tokens on ' . implode(',', $ids);
		});
		$this->wopiLockMapper->method('deleteByFileIds')->willReturnCallback(function (array $ids): void {
			$this->calls[] = 'locks on ' . implode(',', $ids);
		});
		$this->postponedSaves->method('deleteByFileIds')->willReturnCallback(function (array $ids): void {
			$this->calls[] = 'postponed saves of ' . implode(',', $ids);
		});
		$home = $this->createMock(IMountPoint::class);
		$home->method('getNumericStorageId')->willReturn(self::HOME_STORAGE);
		$this->mountProviderCollection->method('getHomeMountForUser')->willReturn($home);
		$this->listener = new UserDeletedListener($this->wopiMapper, $this->wopiLockMapper, $this->sessionFilesInFolder, $this->mountProviderCollection, $this->logger, $this->postponedSaves);
	}

	private function user(string $uid): IUser {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn($uid);
		return $user;
	}

	public function testDropsTheirTokensAndTheTokensAndLocksOnTheFilesInTheirHome(): void {
		$this->sessionFilesInFolder->expects($this->once())->method('findInStorage')->with(self::HOME_STORAGE)->willReturn([11, 13]);

		$this->listener->handle(new BeforeUserDeletedEvent($this->user('alice')));
		$this->assertSame([], $this->calls, 'nothing is dropped before the user is deleted');
		$this->listener->handle(new UserDeletedEvent($this->user('alice')));

		$this->assertSame(['tokens of alice', 'tokens on 11,13', 'locks on 11,13', 'postponed saves of 11,13'], $this->calls);
	}

	public function testWithoutTheBeforeEventOnlyTheirTokensAreDropped(): void {
		$this->listener->handle(new UserDeletedEvent($this->user('bob')));

		$this->assertSame(['tokens of bob', 'tokens on ', 'locks on ', 'postponed saves of '], $this->calls);
	}

	public function testWhatIsFoundInAHomeIsUsedForThatUserOnly(): void {
		$this->sessionFilesInFolder->method('findInStorage')->willReturn([11]);

		$this->listener->handle(new BeforeUserDeletedEvent($this->user('alice')));
		$this->listener->handle(new UserDeletedEvent($this->user('bob')));

		$this->assertSame(['tokens of bob', 'tokens on ', 'locks on ', 'postponed saves of '], $this->calls);
	}

	public function testAUserDeletionThatFailsDropsNothing(): void {
		$this->sessionFilesInFolder->method('findInStorage')->willReturn([11]);

		$this->listener->handle(new BeforeUserDeletedEvent($this->user('alice')));

		$this->assertSame([], $this->calls);
	}

	public function testAFailureFindingTheHomeIsLoggedAndTheTokensStillGo(): void {
		$this->sessionFilesInFolder->method('findInStorage')->willThrowException(new \RuntimeException('database gone'));
		$this->logger->expects($this->once())->method('error')
			->with($this->anything(), $this->callback(static fn (array $context): bool => $context['uid'] === 'alice'));

		$this->listener->handle(new BeforeUserDeletedEvent($this->user('alice')));
		$this->listener->handle(new UserDeletedEvent($this->user('alice')));

		$this->assertSame(['tokens of alice', 'tokens on ', 'locks on ', 'postponed saves of '], $this->calls);
	}

	public function testAFailedTokenDeleteIsLoggedAndTheLocksStillGo(): void {
		$wopiMapper = $this->createMock(WopiMapper::class);
		// An \Error, not an \Exception: the user is gone and nothing may fail the request now.
		$wopiMapper->method('deleteByUser')->willThrowException(new \TypeError('bad row'));
		$listener = new UserDeletedListener($wopiMapper, $this->wopiLockMapper, $this->sessionFilesInFolder, $this->mountProviderCollection, $this->logger, $this->postponedSaves);
		$this->sessionFilesInFolder->method('findInStorage')->willReturn([11]);
		$this->logger->expects($this->once())->method('error')
			->with($this->anything(), $this->callback(static fn (array $context): bool => $context['rows'] === 'tokens' && $context['uid'] === 'alice' && $context['exception'] instanceof \TypeError));

		$listener->handle(new BeforeUserDeletedEvent($this->user('alice')));
		$listener->handle(new UserDeletedEvent($this->user('alice')));

		$this->assertSame(['locks on 11', 'postponed saves of 11'], $this->calls);
	}

	public function testAnErrorBeforeTheDeletionIsLoggedAndDoesNotStopIt(): void {
		$this->sessionFilesInFolder->method('findInStorage')->willThrowException(new \TypeError('bad cache entry'));
		$this->logger->expects($this->once())->method('error');

		$this->listener->handle(new BeforeUserDeletedEvent($this->user('alice')));
	}

	public function testWhatAStoppedDeletionFoundIsNotUsedByTheNextOne(): void {
		$calls = 0;
		$this->sessionFilesInFolder->method('findInStorage')->willReturnCallback(static function () use (&$calls): array {
			if ($calls++ === 0) {
				return [11];
			}
			throw new \RuntimeException('database gone');
		});
		$this->logger->expects($this->once())->method('error');

		// The first deletion fails after its before event; the second finds nothing.
		$this->listener->handle(new BeforeUserDeletedEvent($this->user('alice')));
		$this->listener->handle(new BeforeUserDeletedEvent($this->user('alice')));
		$this->listener->handle(new UserDeletedEvent($this->user('alice')));

		$this->assertSame(['tokens of alice', 'tokens on ', 'locks on ', 'postponed saves of '], $this->calls);
	}

	public function testOtherEventsAreIgnored(): void {
		$this->listener->handle(new Event());

		$this->assertSame([], $this->calls);
	}
}
