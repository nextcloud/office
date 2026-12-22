<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Service;

use OCA\Office\AppInfo\Application;
use OCA\Office\Db\WindowClaims;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IAppConfig;
use OCP\ICacheFactory;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;
use SimpleXMLElement;

class DiscoveryService {
	// The last discovery document fetched from the editor server. Kept in app config so every
	// node reads the same copy and nothing is fetched while a page renders: RefreshDiscoveryJob
	// fetches it in the background, the admin settings save and an explicit editor open fetch it
	// only when nothing is stored yet. Lazy, so it's loaded only by the requests that read it.
	// Stored as "<editor URL>\n<document>": after `wopi_url` changes (occ, or the admin settings
	// while a background fetch runs) the old editor's document is not used, whatever order the
	// writes of different processes land in.
	private const string DISCOVERY_CONFIG = 'discovery';
	// The mimetypes the file actions need on every Files page, and the extensions with an edit
	// action the "New" menu needs, parsed when the document is stored and kept next to it with
	// the same editor URL, so pages read a small value instead of the document.
	private const string MIMES_CONFIG = 'supported_mimes';
	// Files can be opened as these before discovery is stored for the configured editor (`occ`
	// config, or a failed install or upgrade fetch): opening one fetches it. The OOXML and ODF
	// documents, spreadsheets and presentations, which Euro-Office's discovery lists with an edit
	// action.
	private const array FALLBACK_MIMES = [
		'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
		'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
		'application/vnd.openxmlformats-officedocument.presentationml.presentation',
		'application/vnd.oasis.opendocument.text',
		'application/vnd.oasis.opendocument.spreadsheet',
		'application/vnd.oasis.opendocument.presentation',
	];
	// The extensions of FALLBACK_MIMES, editable under the same assumption.
	private const array FALLBACK_EDITABLE_EXTENSIONS = ['docx', 'xlsx', 'pptx', 'odt', 'ods', 'odp'];
	// A failed fetch is not retried by this web server for a minute, so opening files while the
	// editor server is down doesn't wait on it each time. Per node (memcache.local): whether the
	// editor is reachable is per web server. The background job ignores it.
	private const string FAILURE_CACHE_KEY = 'discovery_failed';
	private const int FAILURE_CACHE_TTL = 60;
	// Real documents are below 100 KiB; a larger answer is something else, and receiving it
	// whole would cost memory or disk on every node and end up in app config.
	private const int MAX_DOCUMENT_SIZE = 1024 * 1024;
	// The editor's proof keys, remembered in app config rather than a memcache: WOPI requests
	// check them on every call, and once the editor has been seen signing, a failed discovery
	// fetch must not switch the checks off.
	private const string PROOF_KEYS_CONFIG = 'proof_keys';
	private const string PROOF_KEYS_CHECKED_AT_CONFIG = 'proof_keys_checked_at';
	private const int PROOF_KEYS_TTL = 3600;
	// A proof that doesn't verify against the known keys may mean the editor's keys changed;
	// rereading discovery for it is allowed once per period, so forged proofs can't turn every
	// WOPI request into a discovery fetch. One request claims each period.
	private const string PROOF_REFRESH_CLAIM = 'proof_keys_refresh';
	private const int PROOF_REFRESH_PERIOD = 60;

	public function __construct(
		private EditorServerClient $editorServerClient,
		private ICacheFactory $cacheFactory,
		private IAppConfig $appConfig,
		private LoggerInterface $logger,
		private ITimeFactory $timeFactory,
		private WindowClaims $windowClaims,
		private DiscoveryFetchLog $fetchLog,
	) {
	}

	/**
	 * The stored discovery document, or null before the first successful fetch from the current
	 * `wopi_url`, however that is spelled (see EditorSettingsWriter::normalise()). Never fetches.
	 */
	public function get(): ?string {
		$stored = $this->appConfig->getValueString(Application::APP_ID, self::DISCOVERY_CONFIG, '', lazy: true);
		[$url, $xml] = array_pad(explode("\n", $stored, 2), 2, '');
		return $this->isCurrentEditorUrl($url) && $xml !== '' ? $xml : null;
	}

	/**
	 * Fetch discovery from the editor server and store it.
	 *
	 * @param bool $force also fetch while this node remembers a recent failure
	 * @param bool $acceptUnsigned also replace a document with proof keys by one without; only
	 *                             for the admin's save or `occ office:setup
	 *                             --accept-unsigned-discovery`, a background fetch could have
	 *                             reached something else than the editor (a misrouted proxy)
	 * @return bool whether a valid document was fetched and stored
	 */
	public function refresh(bool $force = false, bool $acceptUnsigned = false): bool {
		$localCache = $this->cacheFactory->createLocal('office');
		$url = $this->getEditorUrl();
		if ($url === '' || (!$force && $localCache->get(self::FAILURE_CACHE_KEY) !== null)) {
			return false;
		}

		$problem = DiscoveryFetchProblem::Unreachable;
		try {
			$xml = $this->fetch($url);
			$problem = DiscoveryFetchProblem::NotDiscovery;
			// Only WOPI discovery replaces the stored document, not e.g. a proxy's login page.
			$parsed = $this->parse($xml);
			if ($parsed->getName() !== 'wopi-discovery') {
				throw new \UnexpectedValueException('The answer is not a WOPI discovery document but <' . $parsed->getName() . '>');
			}
			// It is stored as it came, and MySQL and PostgreSQL refuse text that isn't UTF-8.
			if (!mb_check_encoding($xml, 'UTF-8')) {
				throw new \UnexpectedValueException('The WOPI discovery document is not UTF-8');
			}
		} catch (\Throwable $e) {
			$localCache->set(self::FAILURE_CACHE_KEY, true, self::FAILURE_CACHE_TTL);
			// Only an error while nothing works yet; with a stored copy the editor still opens, and
			// the background job would otherwise log an error every 15 minutes during an outage.
			$level = $this->get() === null ? LogLevel::ERROR : LogLevel::WARNING;
			$this->logger->log($level, 'Failed to fetch WOPI discovery: ' . $e->getMessage(), ['exception' => $e]);
			$this->fetchLog->recordFailure($url, $problem, $e);
			return false;
		}

		$localCache->remove(self::FAILURE_CACHE_KEY);
		// Another process may have saved a new address while this was read: then this is the
		// previous editor's answer. The config cache would not show that save.
		$this->appConfig->clearCache();
		if (!$this->isCurrentEditorUrl($url)) {
			$this->logger->info('Discarded the WOPI discovery of an editor server address that is no longer configured');
			return false;
		}
		// Losing the proof keys would switch off the checks of who calls the WOPI endpoints.
		if (!$acceptUnsigned && $this->proofKeysIn($parsed) === null && $this->hasKnownProofKeys()) {
			$this->logger->warning('The WOPI discovery of the editor server has no proof keys any more, the stored one is kept. Save the Nextcloud Office admin settings, or run occ office:setup --accept-unsigned-discovery, to accept it.');
			$this->fetchLog->recordFailure($url, DiscoveryFetchProblem::ProofKeysDropped);
			return false;
		}

		// Both are written every time, so a run cut off between them is completed by the next
		// one; app config skips a write that doesn't change the value.
		$this->appConfig->setValueArray(Application::APP_ID, self::MIMES_CONFIG, [
			'url' => $url,
			'mimes' => $this->parseMimeTypes($parsed),
			'editable' => $this->parseEditableExtensions($parsed),
		]);
		if ($this->appConfig->setValueString(Application::APP_ID, self::DISCOVERY_CONFIG, $url . "\n" . $xml, lazy: true)) {
			// The keys of the new document are in force right away.
			$this->storeProofKeysFrom($xml);
		}
		$this->fetchLog->recordSuccess($url);
		return true;
	}

	/**
	 * @throws \Exception if the request fails or the answer is too large
	 */
	private function fetch(string $editorUrl): string {
		return $this->editorServerClient->fetch($editorUrl, '/hosting/discovery', self::MAX_DOCUMENT_SIZE);
	}

	/**
	 * Forget everything learned from the previous editor server, after its URL changed.
	 */
	public function resetCache(): void {
		$this->appConfig->deleteKey(Application::APP_ID, self::DISCOVERY_CONFIG);
		$this->appConfig->deleteKey(Application::APP_ID, self::MIMES_CONFIG);
		// Only clears this node; other nodes retry once their marker expires.
		$this->cacheFactory->createLocal('office')->remove(self::FAILURE_CACHE_KEY);
		// A different editor server has different keys.
		$this->appConfig->deleteKey(Application::APP_ID, self::PROOF_KEYS_CONFIG);
		$this->appConfig->deleteKey(Application::APP_ID, self::PROOF_KEYS_CHECKED_AT_CONFIG);
	}

	/**
	 * Whether a discovery document is stored. Never fetches.
	 */
	public function isAvailable(): bool {
		return $this->get() !== null;
	}

	/**
	 * For an explicit editor open: whether discovery can be read, fetching it once when nothing
	 * is stored yet (fresh install, before the background job ran), so callers can tell an
	 * unreachable or unconfigured editor server apart from a file type it doesn't handle.
	 */
	public function ensureAvailable(): bool {
		return $this->isAvailable() || $this->refresh();
	}

	/**
	 * Every action discovery has for the extension, each with the first urlsrc it lists for it,
	 * from one read of discovery.
	 *
	 * @param string $extension e.g. 'docx'
	 * @return array<string, string> urlsrc template by action name; empty if there is none
	 */
	public function getUrlSrcs(string $extension): array {
		// Allowlist: file extensions are plain ASCII alnum — reject anything else to prevent XPath injection.
		if (!preg_match('/^[a-zA-Z0-9]{1,20}$/', $extension)) {
			return [];
		}

		$xml = $this->get();
		if ($xml === null) {
			return [];
		}

		try {
			$parsed = $this->parse($xml);
		} catch (\Exception $e) {
			$this->logger->error('Failed to parse WOPI discovery XML: ' . $e->getMessage());
			return [];
		}

		// A file's extension may be in any case (REPORT.DOCX), so both sides are compared in lower case.
		$actions = $parsed->xpath(sprintf(
			'//app/action[translate(@ext, "ABCDEFGHIJKLMNOPQRSTUVWXYZ", "abcdefghijklmnopqrstuvwxyz")="%s"]',
			strtolower($extension),
		));
		if (!is_array($actions)) {
			return [];
		}

		$urlsrcs = [];
		foreach ($actions as $action) {
			$name = (string)$action['name'];
			if ($name !== '' && !isset($urlsrcs[$name])) {
				$urlsrcs[$name] = (string)$action['urlsrc'];
			}
		}
		return $urlsrcs;
	}

	/**
	 * The MIME types files can be opened as: the stored discovery's, or FALLBACK_MIMES while
	 * nothing is stored for the configured editor. Empty without an editor URL. Never fetches,
	 * and doesn't load the discovery document.
	 *
	 * @return list<string>
	 */
	public function getOpenableMimeTypes(): array {
		if ($this->getEditorUrl() === '') {
			return [];
		}
		return $this->storedMimeTypes() ?? self::FALLBACK_MIMES;
	}

	/**
	 * @return list<string>|null null when no list is stored for the current editor URL
	 */
	private function storedMimeTypes(): ?array {
		$stored = $this->appConfig->getValueArray(Application::APP_ID, self::MIMES_CONFIG);
		$mimes = $stored['mimes'] ?? null;
		if (($stored['url'] ?? null) !== $this->getEditorUrl() || !is_array($mimes)) {
			return null;
		}
		return array_values(array_filter($mimes, 'is_string'));
	}

	/**
	 * The file extensions discovery has an edit action for: the stored discovery's, or
	 * FALLBACK_EDITABLE_EXTENSIONS while nothing is stored for the configured editor (also when
	 * the stored list predates this value). Empty without an editor URL. Never fetches, and
	 * doesn't load the discovery document.
	 *
	 * @return list<string>
	 */
	public function getEditableExtensions(): array {
		if ($this->getEditorUrl() === '') {
			return [];
		}
		$stored = $this->appConfig->getValueArray(Application::APP_ID, self::MIMES_CONFIG);
		$editable = $stored['editable'] ?? null;
		if (($stored['url'] ?? null) !== $this->getEditorUrl() || !is_array($editable)) {
			return self::FALLBACK_EDITABLE_EXTENSIONS;
		}
		return array_values(array_filter($editable, 'is_string'));
	}

	/**
	 * @return list<string>
	 */
	private function parseEditableExtensions(SimpleXMLElement $discovery): array {
		$extensions = $discovery->xpath('//app/action[@name="edit"]/@ext');
		$editable = [];
		foreach (is_array($extensions) ? $extensions : [] as $extension) {
			$editable[] = (string)$extension;
		}
		return array_values(array_unique($editable));
	}

	/**
	 * @return list<string>
	 */
	private function parseMimeTypes(SimpleXMLElement $discovery): array {
		$names = $discovery->xpath('//app/@name');
		$mimes = [];
		foreach (is_array($names) ? $names : [] as $name) {
			$mime = (string)$name;
			if ($mime !== '' && str_contains($mime, '/')) {
				$mimes[] = $mime;
			}
		}
		return array_values(array_unique($mimes));
	}

	/**
	 * Whether the editor takes the access token as a header (accessHeader="true" on the
	 * discovery root), so it can be kept out of WOPI request URLs.
	 */
	public function supportsAccessHeader(): bool {
		$xml = $this->get();
		if ($xml === null) {
			return false;
		}

		try {
			$parsed = new SimpleXMLElement($xml, LIBXML_NONET | LIBXML_NOCDATA);
		} catch (\Exception $e) {
			$this->logger->error('Failed to parse WOPI discovery XML: ' . $e->getMessage());
			return false;
		}

		return (string)$parsed['accessHeader'] === 'true';
	}

	/**
	 * The editor's proof keys, or null when it doesn't sign its requests.
	 *
	 * Rechecked against discovery once per PROOF_KEYS_TTL. While discovery can't be read,
	 * the last known keys stay in force.
	 */
	public function getProofKeys(): ?WopiProofKeys {
		$now = $this->timeFactory->getTime();
		if ($this->appConfig->getValueInt(Application::APP_ID, self::PROOF_KEYS_CHECKED_AT_CONFIG) > $now - self::PROOF_KEYS_TTL) {
			return $this->storedProofKeys();
		}

		return $this->storeProofKeysFrom($this->get());
	}

	/**
	 * Reread the proof keys from the editor now, at most once per PROOF_REFRESH_PERIOD;
	 * otherwise return the known keys.
	 *
	 * The known keys and the stored discovery stay in place until the new keys are stored,
	 * so requests arriving during the fetch use them rather than fetching too.
	 */
	public function refreshProofKeys(): ?WopiProofKeys {
		if (!$this->windowClaims->claim(self::PROOF_REFRESH_CLAIM, self::PROOF_REFRESH_PERIOD)) {
			return $this->getProofKeys();
		}

		// Not forced: while this web server remembers a failed fetch, the known keys stay.
		return $this->refresh() ? $this->storeProofKeysFrom($this->get()) : $this->storedProofKeys();
	}

	/**
	 * Store the proof keys read from $xml as the known keys, checked now, and return them.
	 * Without a document, or with one that can't be parsed, the known keys stay in force.
	 */
	private function storeProofKeysFrom(?string $xml): ?WopiProofKeys {
		if ($xml === null) {
			return $this->storedProofKeys();
		}

		try {
			$keys = $this->parseProofKeys($xml);
		} catch (\Exception $e) {
			$this->logger->error('Failed to parse WOPI discovery XML: ' . $e->getMessage());
			return $this->storedProofKeys();
		}

		// Four base64 values, which never contain '|'.
		$this->appConfig->setValueString(Application::APP_ID, self::PROOF_KEYS_CONFIG, $keys === null
			? ''
			: implode('|', [$keys->modulus, $keys->exponent, $keys->oldModulus, $keys->oldExponent]));
		$this->appConfig->setValueInt(Application::APP_ID, self::PROOF_KEYS_CHECKED_AT_CONFIG, $this->timeFactory->getTime());

		return $keys;
	}

	/**
	 * @throws \Exception on malformed XML
	 */
	private function parseProofKeys(string $xml): ?WopiProofKeys {
		return $this->proofKeysIn($this->parse($xml));
	}

	/**
	 * @throws \Exception on malformed XML, without a PHP warning per libxml error: the
	 *                    background job would log them on every run while the editor answers
	 *                    with something else
	 */
	private function parse(string $xml): SimpleXMLElement {
		$previous = libxml_use_internal_errors(true);
		try {
			// LIBXML_NONET prevents libxml from making network requests while parsing (e.g. external DTD subsets).
			return new SimpleXMLElement($xml, LIBXML_NONET | LIBXML_NOCDATA);
		} finally {
			libxml_clear_errors();
			libxml_use_internal_errors($previous);
		}
	}

	/**
	 * Whether the editor has been seen signing: the stored document has keys, or keys are
	 * remembered without one (stored before discovery was kept in app config).
	 */
	private function hasKnownProofKeys(): bool {
		if ($this->storedProofKeys() !== null) {
			return true;
		}
		$stored = $this->get();
		try {
			return $stored !== null && $this->parseProofKeys($stored) !== null;
		} catch (\Exception) {
			return false;
		}
	}

	private function proofKeysIn(SimpleXMLElement $discovery): ?WopiProofKeys {
		$elements = $discovery->xpath('//proof-key');
		if (!is_array($elements) || $elements === []) {
			return null;
		}

		$attributes = $elements[0]->attributes();
		$modulus = (string)($attributes['modulus'] ?? '');
		$exponent = (string)($attributes['exponent'] ?? '');
		if ($modulus === '' || $exponent === '') {
			return null;
		}

		$oldModulus = (string)($attributes['oldmodulus'] ?? '');
		$oldExponent = (string)($attributes['oldexponent'] ?? '');

		return new WopiProofKeys(
			$modulus,
			$exponent,
			$oldModulus !== '' ? $oldModulus : $modulus,
			$oldExponent !== '' ? $oldExponent : $exponent,
		);
	}

	private function storedProofKeys(): ?WopiProofKeys {
		$parts = explode('|', $this->appConfig->getValueString(Application::APP_ID, self::PROOF_KEYS_CONFIG));
		if (count($parts) !== 4 || in_array('', $parts, true)) {
			return null;
		}

		return new WopiProofKeys($parts[0], $parts[1], $parts[2], $parts[3]);
	}

	/**
	 * Build the final editor URL: the urlsrc template without its placeholders, plus the
	 * WOPISrc and the access token.
	 *
	 * The WOPI urlsrc is a template like:
	 *   http://editor/hosting/wopi/word/edit?<wopisrc=WOPI_SOURCE&>&
	 * or, as Collabora sends it, a plain URL without placeholders:
	 *   http://editor/browser/1a2b3c/cool.html?
	 *
	 * @param string $urlsrc Raw urlsrc from discovery XML
	 * @param string $wopiSrc The WOPI host URL (our CheckFileInfo endpoint)
	 * @param string $token WOPI access token
	 * @param ?EditorLaunchSettings $settings filled into the urlsrc placeholders the editor offers for them
	 */
	public function buildEditorUrl(
		string $urlsrc,
		string $wopiSrc,
		#[\SensitiveParameter]
		string $token,
		?EditorLaunchSettings $settings = null,
	): string {
		// Rewrite the internal wopi_url origin to the public_wopi_url origin so browsers can reach the editor.
		// NC server fetches discovery via the internal Docker hostname (wopi_url); the browser must use the
		// public hostname (public_wopi_url).  Mirrors the eurooffice DocumentServerInternalUrl/DocumentServerUrl split.
		// Without white space a hand-set value may carry, as the stored discovery is found.
		$internalUrl = EditorSettingsWriter::normalise($this->getEditorUrl());
		$publicUrl = rtrim($this->appConfig->getValueString('office', 'public_wopi_url', ''), '/');
		if ($publicUrl !== '' && $internalUrl !== '' && str_starts_with($urlsrc, $internalUrl)) {
			$urlsrc = $publicUrl . substr($urlsrc, strlen($internalUrl));
		}

		$wopiSrc = $this->editorReachableUrl($wopiSrc);

		// Editors read the parameter case-sensitively: Euro-Office names it in its WOPI_SOURCE
		// placeholder (wopisrc), Collabora has no placeholders and only reads WOPISrc.
		$wopiSrcName = preg_match('/<([A-Za-z]+)=WOPI_SOURCE&>/', $urlsrc, $matches) === 1 ? $matches[1] : 'WOPISrc';
		// Placeholders belong in the query. Where no ? comes before the first one, start the query
		// there, so a filled value can't run on from the path.
		$firstPlaceholder = strpos($urlsrc, '<');
		if ($firstPlaceholder !== false && !str_contains(substr($urlsrc, 0, $firstPlaceholder), '?')) {
			$urlsrc = substr_replace($urlsrc, '?', $firstPlaceholder, 0);
		}
		// Fill the placeholders there is a value for, as the WOPI spec describes (<ui=UI_LLCC&> becomes
		// ui=de-DE&), and drop every other one, leaving bare ? and & separators.
		$values = $settings?->placeholderValues() ?? [];
		$filled = (string)preg_replace_callback(
			'/<([A-Za-z]+)=([A-Z_]+)&>/',
			static fn (array $match): string => isset($values[$match[2]]) ? $match[1] . '=' . rawurlencode($values[$match[2]]) . '&' : '',
			$urlsrc,
		);
		$url = rtrim((string)preg_replace('/<[^>]+>/', '', $filled), '?&');
		// Preserve the ? already in the base URL if present; otherwise start the query string.
		$separator = str_contains($url, '?') ? '&' : '?';
		$url .= $separator . $wopiSrcName . '=' . urlencode($wopiSrc) . '&access_token=' . urlencode($token);
		// An urlsrc without placeholders (Collabora's) has no slot for the language; such an editor
		// reads it from `lang` instead.
		$language = $settings?->language;
		if (!str_contains($urlsrc, '<') && $language !== null) {
			$url .= '&lang=' . rawurlencode($language);
		}
		return $url;
	}

	/**
	 * A Nextcloud URL as the editor server reaches it: the origin swapped for callback_url
	 * when one is configured. Nextcloud generates absolute URLs from the browser-facing
	 * host, which may not resolve inside the editor's network. Mirrors the eurooffice
	 * "server address for internal requests" setting.
	 */
	public function editorReachableUrl(#[\SensitiveParameter] string $url): string {
		$callbackUrl = rtrim($this->appConfig->getValueString('office', 'callback_url', ''), '/');
		if ($callbackUrl === '') {
			return $url;
		}

		$parts = parse_url($url);
		if (!is_array($parts) || !isset($parts['host'])) {
			return $url;
		}

		$origin = ($parts['scheme'] ?? 'http') . '://' . $parts['host']
			. (isset($parts['port']) ? ':' . $parts['port'] : '');
		return $callbackUrl . substr($url, strlen($origin));
	}

	private function isCurrentEditorUrl(string $url): bool {
		return EditorSettingsWriter::normalise($url) === EditorSettingsWriter::normalise($this->getEditorUrl());
	}

	private function getEditorUrl(): string {
		return rtrim($this->appConfig->getValueString('office', 'wopi_url', ''), '/');
	}
}
