<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Service;

use OCP\Security\Ip\IFactory;
use OCP\Security\Ip\IRange;

/**
 * Reads the wopi_allowlist app config: IPs or CIDR ranges separated by commas, semicolons, bars
 * or white space. The one parser for the WOPI caller check and for whoever sets the list.
 */
final class WopiAllowlist {
	/** @psalm-suppress PossiblyUnusedMethod Constructed by the DI container */
	public function __construct(
		private IFactory $ipFactory,
	) {
	}

	/**
	 * @return list<string> the entries, in the order given
	 */
	public function entries(string $allowlist): array {
		$entries = preg_split('/[\s,;|]+/', $allowlist, -1, PREG_SPLIT_NO_EMPTY);
		return $entries === false ? [] : $entries;
	}

	/**
	 * The addresses an entry names, or null when it names none.
	 */
	public function range(string $entry): ?IRange {
		try {
			return $this->ipFactory->rangeFromString($entry);
		} catch (\InvalidArgumentException) {
			return null;
		}
	}

	/**
	 * @return list<string> the entries that name no addresses
	 */
	public function invalidEntries(string $allowlist): array {
		return array_values(array_filter($this->entries($allowlist), fn (string $entry): bool => $this->range($entry) === null));
	}
}
