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
