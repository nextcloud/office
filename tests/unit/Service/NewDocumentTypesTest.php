<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Tests\Unit\Service;

use OCA\Office\Service\DiscoveryService;
use OCA\Office\Service\NewDocumentTypes;
use OCP\Files\Template\TemplateFileCreator;
use OCP\IL10N;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class NewDocumentTypesTest extends TestCase {
	/** @param list<string> $editable Extensions discovery has an edit action for */
	private function types(array $editable): NewDocumentTypes {
		$discovery = $this->createMock(DiscoveryService::class);
		$discovery->method('getEditableExtensions')->willReturn($editable);
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnArgument(0);

		return new NewDocumentTypes($discovery, $l10n);
	}

	/**
	 * @param list<TemplateFileCreator> $creators
	 * @return array<string, array{app: string, label: string, extension: string, iconClass: ?string, iconSvgInline: ?string, mimetypes: list<string>, ratio: ?float, actionLabel: string}>
	 */
	private function byExtension(array $creators): array {
		$described = [];
		foreach ($creators as $creator) {
			$description = $creator->jsonSerialize();
			$described[$description['extension']] = $description;
		}
		return $described;
	}

	public function testOffersEachKindDiscoveryCanEdit(): void {
		$creators = $this->byExtension($this->types(['docx', 'xlsx', 'pptx', 'odg'])->editableCreators());

		$this->assertSame(['.docx', '.xlsx', '.pptx', '.odg'], array_keys($creators));
		$this->assertSame('Document', $creators['.docx']['label']);
		$this->assertSame('Spreadsheet', $creators['.xlsx']['label']);
		$this->assertSame('Presentation', $creators['.pptx']['label']);
		$this->assertSame('Diagram', $creators['.odg']['label']);
		foreach ($creators as $creator) {
			$this->assertSame('office', $creator['app']);
			$this->assertStringContainsString('<svg', (string)$creator['iconSvgInline']);
		}
	}

	public function testOffersNoKindDiscoveryCannotEdit(): void {
		$creators = $this->byExtension($this->types(['docx'])->editableCreators());

		$this->assertSame(['.docx'], array_keys($creators));
	}

	public function testOffersNothingWithoutDiscovery(): void {
		$this->assertSame([], $this->types([])->editableCreators());
	}

	/**
	 * The server lists a user's own templates under each creator whose mimetypes match
	 * them and copies the one picked as is, so a creator lists only what it creates.
	 */
	/**
	 * @return array<string, array{list<string>, bool}>
	 */
	public static function offersAnyCases(): array {
		return [
			'a kind it creates' => [['docx'], true],
			'only the diagram' => [['odg'], true],
			'only kinds it does not create' => [['doc', 'csv'], false],
			'nothing' => [[], false],
		];
	}

	/** @param list<string> $editable */
	#[DataProvider('offersAnyCases')]
	public function testOffersAnyAgreesWithTheCreators(array $editable, bool $expected): void {
		$types = $this->types($editable);
		$this->assertSame($expected, $types->offersAny());
		$this->assertSame($types->editableCreators() !== [], $types->offersAny());
	}

	public function testEachKindListsOnlyTheMimetypeItCreates(): void {
		$creators = $this->byExtension($this->types(['docx', 'xlsx', 'pptx', 'odg'])->editableCreators());

		$this->assertSame(['application/vnd.openxmlformats-officedocument.wordprocessingml.document'], $creators['.docx']['mimetypes']);
		$this->assertSame(['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'], $creators['.xlsx']['mimetypes']);
		$this->assertSame(['application/vnd.openxmlformats-officedocument.presentationml.presentation'], $creators['.pptx']['mimetypes']);
		$this->assertSame(['application/vnd.oasis.opendocument.graphics'], $creators['.odg']['mimetypes']);
	}

	public function testEmptyContentIsTheShippedTemplate(): void {
		$types = $this->types([]);
		foreach (['docx', 'xlsx', 'pptx', 'odg'] as $extension) {
			$content = $types->emptyContent($extension);
			$this->assertSame(file_get_contents(__DIR__ . '/../../../emptyTemplates/template.' . $extension), $content);
			$this->assertStringStartsWith("PK\x03\x04", (string)$content, $extension . ' is a zip package');
		}
	}

	public function testNoEmptyContentForAKindThisAppDoesNotCreate(): void {
		$types = $this->types([]);

		$this->assertNull($types->emptyContent('doc'));
		$this->assertNull($types->emptyContent('md'));
		$this->assertNull($types->emptyContent('../docx'));
	}
}
