<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Service;

/**
 * How the editor should start for the person opening a file: interface language, regional
 * formats and theme, each null when unknown. Filled into the editor's urlsrc placeholders.
 */
final readonly class EditorLaunchSettings {
	/**
	 * @param ?string $language as `de` or `de-DE`
	 * @param ?string $region as `de-AT`
	 * @param ?string $theme WOPI's THEME_ID: '1' light, '2' dark
	 */
	public function __construct(
		public ?string $language,
		public ?string $region,
		public ?string $theme,
	) {
	}

	/**
	 * @return array<string, string> the value for each WOPI urlsrc placeholder that has one
	 */
	public function placeholderValues(): array {
		return array_filter([
			'UI_LLCC' => $this->language,
			'DC_LLCC' => $this->region,
			'THEME_ID' => $this->theme,
		], static fn (?string $value): bool => $value !== null);
	}
}
