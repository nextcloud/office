<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Service;

use OCA\Office\AppInfo\Application;
use OCA\Office\Exception\EditorDiscoveryFailedException;
use OCA\Office\Exception\InvalidEditorSettingException;
use OCP\IAppConfig;

/**
 * Saves the editor server settings, then reads discovery and capabilities from the editor they
 * name, as the admin page and occ both do.
 */
final class EditorSettingsWriter {
	/** @psalm-suppress PossiblyUnusedMethod Constructed by the DI container */
	public function __construct(
		private IAppConfig $appConfig,
		private DiscoveryService $discoveryService,
		private EditorCapabilitiesRefresher $capabilitiesRefresher,
		private WopiAllowlist $allowlist,
	) {
	}

	/**
	 * @param ?string $allowlist the editors' addresses for the WOPI caller check; null keeps it
	 * @param bool $acceptUnsigned also replace a discovery with proof keys by one without; always
	 *                             for a new editor URL
	 * @return bool false when an editor is set and its discovery could not be read; the settings
	 *              are saved either way
	 * @throws InvalidEditorSettingException before anything is saved
	 * @throws EditorDiscoveryFailedException after the settings were saved
	 */
	public function save(string $wopiUrl, string $publicWopiUrl, string $callbackUrl, bool $disableCertificateVerification, ?string $allowlist = null, bool $acceptUnsigned = false): bool {
		$given = ['wopi_url' => $wopiUrl, 'public_wopi_url' => $publicWopiUrl, 'callback_url' => $callbackUrl];
		$urls = array_map(self::normalise(...), $given);
		foreach ($urls as $field => $url) {
			// Nothing but white space and slashes is checked as given: only '' clears a setting.
			$value = $url === '' ? $given[$field] : $url;
			if ($value !== '') {
				// MySQL and PostgreSQL refuse to store it, after the settings before it were saved.
				if (!mb_check_encoding($value, 'UTF-8')) {
					throw new InvalidEditorSettingException("$field is not valid UTF-8");
				}
				// Before parse_url(), which rewrites them.
				if (preg_match('/[\s\p{Cc}]/u', $value) === 1) {
					throw new InvalidEditorSettingException("$field must not contain spaces or control characters");
				}
				$parsed = parse_url($value);
				if ($parsed === false || !in_array($parsed['scheme'] ?? '', ['http', 'https'], true)) {
					throw new InvalidEditorSettingException("$field must use the http or https scheme");
				}
				// "http://" with its slashes dropped still has a scheme.
				if (($parsed['host'] ?? '') === '') {
					throw new InvalidEditorSettingException("$field must have a host name");
				}
				if (isset($parsed['user']) || isset($parsed['pass'])) {
					throw new InvalidEditorSettingException("$field must not contain credentials");
				}
			}
		}

		// The caller check skips an entry it can't read, so a typo would narrow or empty the list.
		$allowlistEntries = null;
		if ($allowlist !== null) {
			$allowlistEntries = $this->allowlist->entries($allowlist);
			// Separators alone would be stored and refuse every caller.
			if ($allowlistEntries === [] && trim($allowlist) !== '') {
				throw new InvalidEditorSettingException('wopi_allowlist has no IP addresses or ranges; leave it empty to let any address call');
			}
			$invalid = $this->allowlist->invalidEntries($allowlist);
			if ($invalid !== []) {
				throw new InvalidEditorSettingException('wopi_allowlist has entries that are not IP addresses or ranges: ' . implode(', ', $invalid));
			}
		}

		$wopiUrl = $urls['wopi_url'];
		// Set by hand, the stored URL may have slashes or white space around it: it still counts as
		// the same editor, so its proof keys stay. A discovery read under a spelling with white space
		// is only found again after the next successful fetch.
		$editorChanged = $wopiUrl !== self::normalise($this->appConfig->getValueString(Application::APP_ID, 'wopi_url', ''));
		$this->appConfig->setValueString(Application::APP_ID, 'wopi_url', $wopiUrl);
		$this->appConfig->setValueString(Application::APP_ID, 'public_wopi_url', $urls['public_wopi_url']);
		$this->appConfig->setValueString(Application::APP_ID, 'callback_url', $urls['callback_url']);
		$this->appConfig->setValueString(Application::APP_ID, 'disable_certificate_verification', $disableCertificateVerification ? 'yes' : 'no');
		if ($allowlistEntries !== null) {
			$this->appConfig->setValueString(Application::APP_ID, 'wopi_allowlist', implode(', ', $allowlistEntries));
		}

		// From here on the settings are in force: a failure says so rather than looking like a
		// refused save.
		try {
			return $this->fetchFromEditor($wopiUrl, $editorChanged, $acceptUnsigned);
		} catch (\Throwable $e) {
			throw new EditorDiscoveryFailedException('Reading the editor server failed after the settings were saved: ' . $e->getMessage(), 0, $e);
		}
	}

	/**
	 * A URL as it is saved and compared: without the white space around it, as pasting leaves it,
	 * and without slashes at its end.
	 */
	public static function normalise(string $url): string {
		$whiteSpace = " \t\n\r\0\x0B\x0C";
		// One set at the end, so white space between or before the slashes goes too.
		return rtrim(ltrim($url, $whiteSpace), '/' . $whiteSpace);
	}

	private function fetchFromEditor(string $wopiUrl, bool $editorChanged, bool $acceptUnsigned): bool {
		// The discovery document and proof keys belong to the editor at wopi_url: forget the
		// previous editor's, but keep a working copy when the save fails to fetch from the same one.
		if ($editorChanged) {
			$this->discoveryService->resetCache();
		}
		if ($wopiUrl === '') {
			return true;
		}
		// Fetch now, so the file actions don't wait for the background job and the admin sees
		// whether Nextcloud reaches the editor server.
		// Accepting an editor that stopped signing switches the proof checks off: only on a deliberate
		// change of editor or when the caller says so, never on a rerun with the same settings.
		if (!$this->discoveryService->refresh(force: true, acceptUnsigned: $acceptUnsigned || $editorChanged)) {
			return false;
		}
		// The capabilities too, once discovery shows the editor answers, so an unreachable one
		// costs one timeout. They are stored by URL, so the previous editor's no longer read.
		$this->capabilitiesRefresher->refresh();
		return true;
	}
}
