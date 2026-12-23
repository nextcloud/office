<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Service;

use OCA\Office\AppInfo\Application;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IAppConfig;
use Psr\Log\LoggerInterface;

/**
 * When discovery was last fetched from the configured editor server and, for a failed fetch,
 * why: what the setup checks report, without fetching anything themselves. Kept with the editor
 * URL it is about, so a previous editor's record reads as none.
 */
final class DiscoveryFetchLog {
	// Lazy: written by the discovery fetch and read by the setup checks, never on a page.
	private const string CONFIG = 'discovery_fetch';

	/** @psalm-suppress PossiblyUnusedMethod Constructed by the DI container */
	public function __construct(
		private IAppConfig $appConfig,
		private ITimeFactory $timeFactory,
		private LoggerInterface $logger,
	) {
	}

	public function recordSuccess(string $editorUrl): void {
		// Ends the failure rather than outdate it: within the same second, a timestamp couldn't.
		$this->write($editorUrl, fn (array $record): array => ['succeeded_at' => $this->timeFactory->getTime()] + array_diff_key($record, array_flip(['failed_at', 'problem', 'detail'])));
	}

	/**
	 * @param ?\Throwable $failure what the fetch threw; only its HTTP status or cURL error number
	 *                             is kept, since the admin overview renders the text as Markdown
	 *                             and an exception message can quote the answer
	 */
	public function recordFailure(string $editorUrl, DiscoveryFetchProblem $problem, ?\Throwable $failure = null): void {
		if ($failure instanceof \LengthException) {
			$problem = DiscoveryFetchProblem::TooLarge;
		}
		$this->write($editorUrl, fn (array $record): array => [
			'failed_at' => $this->timeFactory->getTime(),
			'problem' => $problem->value,
			'detail' => $problem === DiscoveryFetchProblem::Unreachable && $failure !== null ? self::detailOf($failure) : '',
		] + $record);
	}

	/**
	 * "HTTP status 502" or "cURL error 28", or '' when the failure names neither.
	 */
	private static function detailOf(\Throwable $failure): string {
		// Nextcloud's HTTP client reports an error status as the exception code.
		$code = $failure->getCode();
		if (is_int($code) && $code >= 400 && $code <= 599) {
			return 'HTTP status ' . $code;
		}
		return preg_match('/^cURL error (\d{1,4}):/', $failure->getMessage(), $matches) === 1 ? 'cURL error ' . $matches[1] : '';
	}

	/**
	 * The record for $editorUrl, or null when nothing was fetched from it since this was kept.
	 *
	 * @psalm-api Read by the setup checks.
	 */
	public function forEditor(string $editorUrl): ?DiscoveryFetchState {
		$record = $this->appConfig->getValueArray(Application::APP_ID, self::CONFIG, lazy: true);
		if (!self::isRecordOf($record, $editorUrl)) {
			return null;
		}
		return new DiscoveryFetchState(
			isset($record['succeeded_at']) && is_int($record['succeeded_at']) ? $record['succeeded_at'] : null,
			isset($record['failed_at']) && is_int($record['failed_at']) ? $record['failed_at'] : null,
			isset($record['problem']) && is_string($record['problem']) ? DiscoveryFetchProblem::tryFrom($record['problem']) : null,
			isset($record['detail']) && is_string($record['detail']) ? $record['detail'] : '',
		);
	}

	/** Whatever slashes or white space the address is set or was recorded with. */
	private static function isRecordOf(array $record, string $editorUrl): bool {
		/** @var mixed $url */
		$url = $record['url'] ?? null;

		return is_string($url) && EditorSettingsWriter::normalise($url) === EditorSettingsWriter::normalise($editorUrl);
	}

	/**
	 * @param \Closure(array): array $update the record for $editorUrl, changed
	 */
	private function write(string $editorUrl, \Closure $update): void {
		try {
			$record = $this->appConfig->getValueArray(Application::APP_ID, self::CONFIG, lazy: true);
			if (!self::isRecordOf($record, $editorUrl)) {
				$record = [];
			}
			$this->appConfig->setValueArray(Application::APP_ID, self::CONFIG, ['url' => $editorUrl] + $update($record), lazy: true);
		} catch (\Throwable $e) {
			// The fetch's own outcome stands; only the setup check loses its detail.
			$this->logger->warning('Could not record the result of reading discovery', ['exception' => $e]);
		}
	}
}
