<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Service;

/**
 * What an editor server advertises in its /hosting/capabilities answer. Only the keys this
 * app reads are kept, each with its type checked, since the answer comes from another
 * server. Code asks for a capability, never which editor it is.
 *
 * @psalm-api Read by the template creators (#224 3.1) and the admin status (#235 7.1).
 */
final readonly class EditorCapabilities {
	// Dotted numbers only, so a version can't carry markup or anything else into a page or log.
	private const string VERSION_PATTERN = '/^[0-9]{1,6}(\.[0-9]{1,6}){0,3}\z/';

	public function __construct(
		public ?string $productVersion,
		public bool $hasTemplateSource,
		public bool $hasMobileSupport,
		public bool $canConvert,
	) {
	}

	/**
	 * An editor server that says it has no capabilities: one without the endpoint.
	 */
	public static function none(): self {
		return new self(null, false, false, false);
	}

	public function isNone(): bool {
		return $this->toArray() === self::none()->toArray();
	}

	/**
	 * @throws \UnexpectedValueException if the answer is not a JSON object, or holds no capability
	 */
	public static function fromJson(string $json): self {
		try {
			$decoded = json_decode($json, false, 8, JSON_THROW_ON_ERROR);
		} catch (\JsonException $e) {
			throw new \UnexpectedValueException('The capabilities answer is not JSON', 0, $e);
		}
		if (!$decoded instanceof \stdClass) {
			throw new \UnexpectedValueException('The capabilities answer is not a JSON object');
		}
		$capabilities = self::fromArray([
			'productVersion' => $decoded->productVersion ?? null,
			'hasTemplateSource' => $decoded->hasTemplateSource ?? null,
			'hasMobileSupport' => $decoded->hasMobileSupport ?? null,
			'canConvert' => self::convertAvailable($decoded->{'convert-to'} ?? null),
		]);
		// An error page or a catch-all JSON answer would otherwise replace good capabilities
		// with "supports nothing"; an editor server without capabilities answers 404 or 405.
		if ($capabilities->isNone()) {
			throw new \UnexpectedValueException('The capabilities answer holds no capability');
		}
		return $capabilities;
	}

	/**
	 * @param array<array-key, mixed> $data as toArray() returns it; anything of another type is dropped
	 */
	public static function fromArray(array $data): self {
		return new self(
			self::version($data['productVersion'] ?? null),
			($data['hasTemplateSource'] ?? null) === true,
			($data['hasMobileSupport'] ?? null) === true,
			($data['canConvert'] ?? null) === true,
		);
	}

	private static function version(mixed $version): ?string {
		return is_string($version) && preg_match(self::VERSION_PATTERN, $version) === 1 ? $version : null;
	}

	private static function convertAvailable(mixed $convertTo): bool {
		return $convertTo instanceof \stdClass && ($convertTo->available ?? null) === true;
	}

	/**
	 * @return array{productVersion: ?string, hasTemplateSource: bool, hasMobileSupport: bool, canConvert: bool}
	 */
	public function toArray(): array {
		return [
			'productVersion' => $this->productVersion,
			'hasTemplateSource' => $this->hasTemplateSource,
			'hasMobileSupport' => $this->hasMobileSupport,
			'canConvert' => $this->canConvert,
		];
	}
}
