<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Service;

use OCA\Office\AppInfo\Application;
use OCP\Files\Template\TemplateFileCreator;
use OCP\IL10N;

/**
 * The kinds of document "New" in Files creates for this app, each started from an empty
 * file shipped in emptyTemplates/. Only kinds the editor can edit are offered.
 *
 * A creator lists only the mimetype it creates: the server offers a user's own templates
 * under every creator whose mimetypes match them, and copies the chosen one byte for
 * byte, so a .doc template under the .docx creator would make a .docx holding .doc data.
 */
final class NewDocumentTypes {
	private const string APP_ROOT = __DIR__ . '/../../';

	/** @var array<string, array{mimetype: string, icon: string, ratio: float, order: int}> */
	private const array TYPES = [
		'docx' => [
			'mimetype' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
			'icon' => 'x-office-document.svg',
			'ratio' => 21.0 / 29.7,
			'order' => -30,
		],
		'xlsx' => [
			'mimetype' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
			'icon' => 'x-office-spreadsheet.svg',
			'ratio' => 16.0 / 9.0,
			'order' => -20,
		],
		'pptx' => [
			'mimetype' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
			'icon' => 'x-office-presentation.svg',
			'ratio' => 16.0 / 9.0,
			'order' => -10,
		],
		'odg' => [
			'mimetype' => 'application/vnd.oasis.opendocument.graphics',
			'icon' => 'x-office-drawing.svg',
			'ratio' => 1.0,
			'order' => 0,
		],
	];

	/** @psalm-suppress PossiblyUnusedMethod Constructed by the DI container */
	public function __construct(
		private DiscoveryService $discoveryService,
		private IL10N $l10n,
	) {
	}

	/**
	 * Whether editableCreators() would offer anything, without reading the icons.
	 */
	public function offersAny(): bool {
		return array_intersect(array_keys(self::TYPES), $this->discoveryService->getEditableExtensions()) !== [];
	}

	/**
	 * A creator for each kind whose extension the editor's discovery has an edit action
	 * for; none while no editor is configured or discovery can't be read.
	 *
	 * @return list<TemplateFileCreator>
	 */
	public function editableCreators(): array {
		$editable = $this->discoveryService->getEditableExtensions();
		$creators = [];
		foreach (self::TYPES as $extension => $type) {
			if (!in_array($extension, $editable, true)) {
				continue;
			}
			$creator = new TemplateFileCreator(Application::APP_ID, $this->label($extension), '.' . $extension);
			$creator->addMimetype($type['mimetype']);
			$creator->setRatio($type['ratio']);
			$creator->setOrder($type['order']);
			$icon = file_get_contents(self::APP_ROOT . 'img/' . $type['icon']);
			if ($icon !== false) {
				$creator->setIconSvgInline($icon);
			}
			$creators[] = $creator;
		}
		return $creators;
	}

	/**
	 * The empty file a new document of this extension starts from, or null for an
	 * extension this app doesn't create.
	 *
	 * @throws \RuntimeException if the shipped template can't be read
	 */
	public function emptyContent(string $extension): ?string {
		if (!isset(self::TYPES[$extension])) {
			return null;
		}
		$content = file_get_contents(self::APP_ROOT . 'emptyTemplates/template.' . $extension);
		if ($content === false) {
			throw new \RuntimeException('Could not read the empty template for .' . $extension);
		}
		return $content;
	}

	private function label(string $extension): string {
		return match ($extension) {
			'docx' => $this->l10n->t('Document'),
			'xlsx' => $this->l10n->t('Spreadsheet'),
			'pptx' => $this->l10n->t('Presentation'),
			default => $this->l10n->t('Diagram'),
		};
	}
}
