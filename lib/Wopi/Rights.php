<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Wopi;

/**
 * An immutable set of rights.
 */
final readonly class Rights {
	/** @var array<string, WopiRight> keyed by case name */
	private array $rights;

	private function __construct(WopiRight ...$rights) {
		$byName = [];
		foreach ($rights as $right) {
			$byName[$right->name] = $right;
		}
		$this->rights = $byName;
	}

	public static function of(WopiRight ...$rights): self {
		return new self(...$rights);
	}

	public static function all(): self {
		return new self(...WopiRight::cases());
	}

	/**
	 * Read a stored allow-list. A name no WopiRight carries is skipped, so a list written
	 * before a right was renamed or added grants nothing it doesn't name; null grants nothing.
	 */
	public static function fromNames(?string $names): self {
		$rights = [];
		foreach (explode(',', $names ?? '') as $name) {
			foreach (WopiRight::cases() as $right) {
				if ($right->name === $name) {
					$rights[] = $right;
				}
			}
		}
		return new self(...$rights);
	}

	/** The rights as a stored allow-list: their names, comma-separated, in declaration order. */
	public function names(): string {
		return implode(',', array_map(
			static fn (WopiRight $right): string => $right->name,
			array_values(array_filter(WopiRight::cases(), fn (WopiRight $right): bool => $this->has($right))),
		));
	}

	public function has(WopiRight $right): bool {
		return isset($this->rights[$right->name]);
	}

	/** The rights in both sets. */
	public function intersect(self $other): self {
		return new self(...array_values(array_intersect_key($this->rights, $other->rights)));
	}

	public function with(WopiRight ...$rights): self {
		return new self(...array_values($this->rights), ...$rights);
	}

	public function without(WopiRight ...$rights): self {
		return new self(...array_values(array_filter(
			$this->rights,
			static fn (WopiRight $right): bool => !in_array($right, $rights, true),
		)));
	}
}
