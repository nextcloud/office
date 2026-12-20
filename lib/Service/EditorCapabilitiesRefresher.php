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
	 * A 404 or 405 means the editor server has no capabilities now, which is stored as such: it
	 * may never have had the endpoint, or (Euro-Office) its tenant setup failed. Losing stored
	 * capabilities that way is worth a warning. Any other failure is a fault worth a warning and
	 * keeps what is stored.
	 */
	public function refresh(): void {
		$editorUrl = rtrim($this->appConfig->getValueString(Application::APP_ID, 'wopi_url', ''), '/');
		if ($editorUrl === '') {
			return;
		}

		try {
			$capabilities = $this->fetch($editorUrl);
			$previous = $this->store->get();
			$this->store->put($editorUrl, $capabilities ?? EditorCapabilities::none());
		} catch (\Throwable $e) {
			$this->logger->warning('Could not fetch the editor capabilities: ' . $e->getMessage(), ['exception' => $e]);
			return;
		}

		if ($capabilities === null) {
			$lost = $previous !== null && !$previous->isNone();
			$this->logger->log(
				$lost ? LogLevel::WARNING : LogLevel::INFO,
				$lost
					? 'The editor server no longer answers /hosting/capabilities; the capabilities stored for it are dropped'
					: 'The editor server does not answer /hosting/capabilities',
			);
		}
	}

	/**
	 * @return ?EditorCapabilities null when the editor server has no capabilities endpoint
	 */
	private function fetch(string $editorUrl): ?EditorCapabilities {
		try {
			$answer = $this->editorServerClient->fetch($editorUrl, '/hosting/capabilities', self::MAX_DOCUMENT_SIZE);
		} catch (\Throwable $e) {
			// Nextcloud's HTTP client reports an error status as the exception code.
			if (in_array($e->getCode(), [404, 405], true)) {
				return null;
			}
			throw $e;
		}
		return EditorCapabilities::fromJson($answer);
	}
}
