<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Tests\Unit\Listener;

use OCA\Office\Db\WriteCounts;
use OCA\Office\Listener\FileWrittenListener;
use OCA\Office\Service\LogThrottle;
use OCA\Office\Tests\Unit\Support\MemoryCache;
use OCP\EventDispatcher\Event;
use OCP\Files\Events\Node\NodeWrittenEvent;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\Node;
use OCP\Files\NotFoundException;
use OCP\ICacheFactory;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/** Restored versions are covered on a server (FileVersionTest): their event belongs to files_versions. */
final class FileWrittenListenerTest extends TestCase {
	private WriteCounts&MockObject $writeCounts;
	private LoggerInterface&MockObject $logger;
	private LogThrottle $logThrottle;

	protected function setUp(): void {
		$this->writeCounts = $this->createMock(WriteCounts::class);
		$this->logger = $this->createMock(LoggerInterface::class);
		$caches = $this->createMock(ICacheFactory::class);
		$caches->method('createLocal')->willReturn(new MemoryCache());
		$this->logThrottle = new LogThrottle($caches);
	}

	public function testCountsAWriteToAFile(): void {
		$this->writeCounts->expects($this->once())->method('increase')->with(82);
		$this->logger->expects($this->never())->method('error');

		$this->handle(new NodeWrittenEvent($this->node(File::class)));
	}

	public function testLeavesFoldersAndOtherEventsAlone(): void {
		$this->writeCounts->expects($this->never())->method('increase');

		$this->handle(new NodeWrittenEvent($this->node(Folder::class)));
		$this->handle(new Event());
	}

	public function testADatabaseErrorIsLoggedOnceAnHourAndTheUploadsGoOn(): void {
		$this->writeCounts->method('increase')->willThrowException(new \RuntimeException('no database'));
		$this->logger->expects($this->once())->method('error');
		$this->logger->expects($this->once())->method('debug');

		$this->handle(new NodeWrittenEvent($this->node(File::class)));
		$this->handle(new NodeWrittenEvent($this->node(File::class)));
	}

	public function testAFileGoneMeanwhileHasNothingToCount(): void {
		$file = $this->createMock(File::class);
		$file->method('getId')->willThrowException(new NotFoundException());
		$this->logger->expects($this->never())->method('error');

		$this->handle(new NodeWrittenEvent($file));
	}

	private function handle(Event $event): void {
		(new FileWrittenListener($this->writeCounts, $this->logger, $this->logThrottle))->handle($event);
	}

	/** @param class-string<Node> $type */
	private function node(string $type): Node {
		$node = $this->createMock($type);
		$node->method('getId')->willReturn(82);
		return $node;
	}
}
