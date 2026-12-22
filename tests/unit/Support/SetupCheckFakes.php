<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Tests\Unit\Support;

use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IDateTimeFormatter;
use OCP\IL10N;

/**
 * What the setup checks need around them: English text with its placeholders filled, a clock
 * at $now, and timestamps formatted as "@<timestamp>" so a test can see which time is shown.
 */
trait SetupCheckFakes {
	protected int $now = 1_800_000_000;

	protected function fakeL10n(): IL10N {
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(static fn (string $text, array|string $parameters = []): string => vsprintf($text, (array)$parameters));
		return $l10n;
	}

	protected function fakeClock(): ITimeFactory {
		$time = $this->createMock(ITimeFactory::class);
		$time->method('getTime')->willReturnCallback(fn (): int => $this->now);
		return $time;
	}

	protected function fakeDateTimeFormatter(): IDateTimeFormatter {
		$formatter = $this->createMock(IDateTimeFormatter::class);
		$formatter->method('formatDateTime')->willReturnCallback(static fn (int $timestamp): string => '@' . $timestamp);
		return $formatter;
	}
}
