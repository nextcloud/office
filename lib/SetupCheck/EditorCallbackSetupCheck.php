<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\SetupCheck;

use OCA\Office\AppInfo\Application;
use OCP\IAppConfig;
use OCP\IL10N;
use OCP\Security\Ip\IFactory;
use OCP\Security\ITrustedDomainHelper;
use OCP\SetupCheck\ISetupCheck;
use OCP\SetupCheck\SetupResult;

/**
 * What in Nextcloud's own configuration stops the editor server's calls (CheckFileInfo,
 * GetFile, PutFile) from reaching office. Whether the editor can reach Nextcloud at all, and
 * from which address, is only seen from the editor's side; the result says so.
 */
final class EditorCallbackSetupCheck implements ISetupCheck {
	public function __construct(
		private IAppConfig $appConfig,
		private ITrustedDomainHelper $trustedDomainHelper,
		private IFactory $ipFactory,
		private IL10N $l10n,
	) {
	}

	#[\Override]
	public function getCategory(): string {
		return 'office';
	}

	#[\Override]
	public function getName(): string {
		return $this->l10n->t('Office editor server calls to Nextcloud');
	}

	#[\Override]
	public function run(): SetupResult {
		if (trim($this->appConfig->getValueString(Application::APP_ID, 'wopi_url', '')) === '') {
			return SetupResult::success();
		}

		$callbackUrl = trim($this->appConfig->getValueString(Application::APP_ID, 'callback_url', ''));
		// occ config:app:set bypasses the admin settings' own check of this value.
		if ($callbackUrl !== '' && !self::isPlainHttpUrl($callbackUrl)) {
			return SetupResult::error($this->l10n->t('The callback URL "%s" is not an http or https URL without a user name or password. The editor server calls Nextcloud at this URL, so no document can be opened or saved. Correct it in the Office admin settings.', [UrlForDisplay::withoutCredentials($callbackUrl)]));
		}

		$warnings = [];
		// Nextcloud answers a request for any other host with an error page before office sees it.
		if ($callbackUrl !== '' && !$this->trustedDomainHelper->isTrustedUrl($callbackUrl)) {
			$warnings[] = $this->l10n->t('The host of the callback URL %s is not one of Nextcloud\'s trusted domains, so Nextcloud refuses the editor server\'s calls, unless a proxy in front of Nextcloud changes the host. Add it to "trusted_domains" in config.php.', [UrlForDisplay::withoutCredentials($callbackUrl)]);
		}
		[$entries, $invalid] = $this->allowlistEntries();
		// WopiAllowlistMiddleware treats any non-blank value as a list, and refuses everyone when
		// none of its entries is usable, separators alone included.
		$allowlistSet = trim($this->appConfig->getValueString(Application::APP_ID, 'wopi_allowlist', '')) !== '';
		if ($allowlistSet && $entries === []) {
			return SetupResult::error($this->l10n->t('The WOPI allowlist has no IP address or range, so Nextcloud refuses every request from the editor server and no document can be opened or saved. Correct it, or empty it to allow any address.'));
		}
		if ($entries !== [] && count($invalid) === count($entries)) {
			return SetupResult::error($this->l10n->t('No entry of the WOPI allowlist is an IP address or range (%s), so Nextcloud refuses every request from the editor server and no document can be opened or saved. Correct it, or empty it to allow any address.', [implode(', ', $invalid)]));
		}
		if ($invalid !== []) {
			$warnings[] = $this->l10n->t('These entries of the WOPI allowlist are not IP addresses or ranges and are ignored: %s.', [implode(', ', $invalid)]);
		}
		if ($warnings !== []) {
			return SetupResult::warning(implode(' ', $warnings));
		}

		return SetupResult::success($this->l10n->t('Nothing in Nextcloud\'s configuration blocks the editor server\'s calls. Whether the editor server reaches %s, and whether its address is in the WOPI allowlist, is not tested from here. Requests the WOPI allowlist turns away are only in the Nextcloud log.', [
			$callbackUrl !== '' ? UrlForDisplay::withoutCredentials($callbackUrl) : $this->l10n->t('the address users open Nextcloud at'),
		]));
	}

	private static function isPlainHttpUrl(string $url): bool {
		$parts = parse_url($url);
		return is_array($parts)
			&& in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true)
			&& ($parts['host'] ?? '') !== ''
			&& !isset($parts['user'])
			&& !isset($parts['pass']);
	}

	/**
	 * Every entry, and those WopiAllowlistMiddleware skips, parsed the same way.
	 *
	 * @return array{list<string>, list<string>}
	 */
	private function allowlistEntries(): array {
		$entries = preg_split('/[\s,;|]+/', trim($this->appConfig->getValueString(Application::APP_ID, 'wopi_allowlist', '')), -1, PREG_SPLIT_NO_EMPTY);
		$entries = $entries === false ? [] : $entries;
		$invalid = [];
		foreach ($entries as $entry) {
			try {
				$this->ipFactory->rangeFromString($entry);
			} catch (\InvalidArgumentException) {
				$invalid[] = $entry;
			}
		}
		return [$entries, $invalid];
	}
}
