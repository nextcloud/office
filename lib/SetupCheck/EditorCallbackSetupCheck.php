<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\SetupCheck;

use OCA\Office\AppInfo\Application;
use OCA\Office\Service\WopiAllowlist;
use OCP\IAppConfig;
use OCP\IL10N;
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
		private WopiAllowlist $allowlist,
		private IL10N $l10n,
	) {
	}

	#[\Override]
	public function getCategory(): string {
		return 'office';
	}

	#[\Override]
	public function getName(): string {
		return $this->l10n->t('Nextcloud Office editor server calls to Nextcloud');
	}

	#[\Override]
	public function run(): SetupResult {
		if (trim($this->appConfig->getValueString(Application::APP_ID, 'wopi_url', '')) === '') {
			return SetupResult::success();
		}

		// Not trimmed: the editor server is given the value as stored.
		$callbackUrl = $this->appConfig->getValueString(Application::APP_ID, 'callback_url', '');
		// occ config:app:set bypasses the admin settings' own check of this value.
		if ($callbackUrl !== '' && !self::isPlainHttpUrl($callbackUrl)) {
			// Not quoted: where a mistyped value's user info ends can't be told.
			return SetupResult::error($this->l10n->t('The callback URL is not an http or https URL without a user name or password. The editor server calls Nextcloud at this URL, so no document can be opened or saved. Correct it in the Nextcloud Office admin settings.'));
		}

		$warnings = [];
		// Nextcloud answers a request for any other host with an error page before office sees it.
		if ($callbackUrl !== '' && !$this->trustedDomainHelper->isTrustedUrl($callbackUrl)) {
			$warnings[] = $this->l10n->t('The host of the callback URL %s is not one of Nextcloud\'s trusted domains, so Nextcloud refuses the editor server\'s calls, unless a proxy in front of Nextcloud changes the host. Add it to "trusted_domains" in config.php.', [UrlForDisplay::of($callbackUrl)]);
		}
		// Read as WopiAllowlistMiddleware reads it, which treats any non-blank value as a list and
		// refuses everyone when none of its entries is usable, separators alone included.
		$allowlist = $this->appConfig->getValueString(Application::APP_ID, 'wopi_allowlist', '');
		$allowlistSet = trim($allowlist) !== '';
		$entries = $this->allowlist->entries($allowlist);
		$invalid = $this->allowlist->invalidEntries($allowlist);
		if ($allowlistSet && $entries === []) {
			return SetupResult::error($this->l10n->t('The WOPI allowlist has no IP address or range, so Nextcloud refuses every request from the editor server and no document can be opened or saved. Correct it, or empty it to allow any address.'));
		}
		// Not quoted with an "@" or "://" in the list, which no address holds: where the parts of a
		// value pasted there by mistake end can't be told.
		$quoted = str_contains($allowlist, '@') || str_contains($allowlist, '://') ? '…' : implode(', ', $invalid);
		if ($entries !== [] && count($invalid) === count($entries)) {
			return SetupResult::error($this->l10n->t('No entry of the WOPI allowlist is an IP address or range (%s), so Nextcloud refuses every request from the editor server and no document can be opened or saved. Correct it, or empty it to allow any address.', [$quoted]));
		}
		if ($invalid !== []) {
			$warnings[] = $this->l10n->t('These entries of the WOPI allowlist are not IP addresses or ranges and are ignored: %s.', [$quoted]);
		}
		if ($warnings !== []) {
			return SetupResult::warning(implode(' ', $warnings));
		}

		return SetupResult::success($this->l10n->t('Nothing in Nextcloud\'s configuration blocks the editor server\'s calls. Whether the editor server reaches %s, and whether its address is in the WOPI allowlist, is not tested from here. Requests the WOPI allowlist turns away are only in the Nextcloud log.', [
			$callbackUrl !== '' ? UrlForDisplay::of($callbackUrl) : $this->l10n->t('the address users open Nextcloud at'),
		]));
	}

	private static function isPlainHttpUrl(string $url): bool {
		// Also false, so refused, for text that isn't UTF-8.
		if (preg_match('/[\s\p{Cc}]/u', $url) !== 0) {
			return false;
		}
		$parts = parse_url($url);
		return is_array($parts)
			&& in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true)
			&& ($parts['host'] ?? '') !== ''
			&& !isset($parts['user'])
			&& !isset($parts['pass']);
	}
}
