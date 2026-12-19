<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Tests\Unit\Listener;

use OCA\Office\Listener\FileCreatedFromTemplateListener;
use OCA\Office\Service\DiscoveryService;
use OCA\Office\Service\NewDocumentTypes;
use OCP\EventDispatcher\Event;
use OCP\Files\File;
use OCP\Files\NotPermittedException;
use OCP\Files\Template\FileCreatedFromTemplateEvent;
use OCP\IL10N;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

final class FileCreatedFromTemplateListenerTest extends TestCase {
	/** @var list<string> */
	private array $written = [];

	private function listener(?LoggerInterface $logger = null): FileCreatedFromTemplateListener {
		return new FileCreatedFromTemplateListener(
			new NewDocumentTypes($this->createMock(DiscoveryService::class), $this->createMock(IL10N::class)),
			$logger ?? $this->createMock(LoggerInterface::class),
		);
	}

	private function target(string $name, int $size = 0): File {
		$file = $this->createMock(File::class);
		$file->method('getExtension')->willReturn(pathinfo($name, PATHINFO_EXTENSION));
		$file->method('getSize')->willReturn($size);
		$file->method('putContent')->willReturnCallback(function (string $content): void {
			$this->written[] = $content;
		});
		return $file;
	}

	private function template(string $extension): string {
		return (string)file_get_contents(__DIR__ . '/../../../emptyTemplates/template.' . $extension);
	}

	public function testFillsANewEmptyDocumentWithTheEmptyTemplate(): void {
		foreach (['docx', 'xlsx', 'pptx', 'odg'] as $extension) {
			$this->written = [];
			$this->listener()->handle(new FileCreatedFromTemplateEvent(null, $this->target('New.' . $extension), []));

			$this->assertSame([$this->template($extension)], $this->written, $extension);
		}
	}

	public function testMatchesTheExtensionInAnyCase(): void {
		$this->listener()->handle(new FileCreatedFromTemplateEvent(null, $this->target('New.DOCX'), []));

		$this->assertSame([$this->template('docx')], $this->written);
	}

	public function testLeavesAFileCopiedFromATemplateAlone(): void {
		$this->listener()->handle(new FileCreatedFromTemplateEvent($this->target('Letter.docx', 2048), $this->target('New.docx'), []));

		$this->assertSame([], $this->written);
	}

	public function testLeavesAFileAnotherAppAlreadyFilledAlone(): void {
		$this->listener()->handle(new FileCreatedFromTemplateEvent(null, $this->target('New.docx', 790), []));

		$this->assertSame([], $this->written);
	}

	public function testLeavesOtherKindsOfFileAlone(): void {
		foreach (['New.md', 'New.doc', 'New.odt', 'New'] as $name) {
			$this->listener()->handle(new FileCreatedFromTemplateEvent(null, $this->target($name), []));
		}

		$this->assertSame([], $this->written);
	}

	/**
	 * The server created the file before the event, so a throw would fail the creation
	 * and still leave the empty file behind.
	 */
	public function testLogsAFailedWriteInsteadOfFailingTheCreation(): void {
		$target = $this->createMock(File::class);
		$target->method('getExtension')->willReturn('docx');
		$target->method('getSize')->willReturn(0);
		$target->method('putContent')->willThrowException(new NotPermittedException('Could not create path'));
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('warning');

		$this->listener($logger)->handle(new FileCreatedFromTemplateEvent(null, $target, []));
	}

	public function testIgnoresOtherEvents(): void {
		$this->listener()->handle(new Event());

		$this->assertSame([], $this->written);
	}
}
