<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Service;

use OCA\Office\AppInfo\Application;
use OCP\IAppConfig;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;

/**
 * Replaces the stored capabilities with the configured editor server's current ones.
 *
 * They're fetched from `wopi_url` itself, never from the capabilities link in discovery, which
 * is part of what the editor server sends.
 */
final class EditorCapabilitiesRefresher {
	// Real answers are a few hundred bytes.
	private const int MAX_DOCUMENT_SIZE = 64 * 1024;

	/** @psalm-suppress PossiblyUnusedMethod Constructed by the DI container */
	public function __construct(
		private EditorServerClient $editorServerClient,
		private EditorCapabilitiesStore $store,
		private IAppConfig $appConfig,
		private LoggerInterface $logger,
	) {
	}

	/**
	 * A failure is logged and keeps what is stored. Not every editor server answers
	 * /hosting/capabilities, so a 404 or 405 is logged at info level; any other failure is a
	 * fault worth a warning.
	 */
	public function refresh(): void {
		$editorUrl = rtrim($this->appConfig->getValueString(Application::APP_ID, 'wopi_url', ''), '/');
		if ($editorUrl === '') {
			return;
		}

		try {
			$capabilities = EditorCapabilities::fromJson(
				$this->editorServerClient->fetch($editorUrl, '/hosting/capabilities', self::MAX_DOCUMENT_SIZE),
			);
			$this->store->put($editorUrl, $capabilities);
		} catch (\Throwable $e) {
			// Nextcloud's HTTP client reports an error status as the exception code.
			$level = in_array($e->getCode(), [404, 405], true) ? LogLevel::INFO : LogLevel::WARNING;
			$this->logger->log($level, 'Could not fetch the editor capabilities: ' . $e->getMessage(), ['exception' => $e]);
		}
	}
}
