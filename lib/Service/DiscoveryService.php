<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Service;

use OCA\Office\AppInfo\Application;
use OCA\Office\Db\WindowClaims;
use OCP\Files\IMimeTypeDetector;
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
	// The extensions the Files page offers to open, their mimetypes for the capabilities, and the
	// extensions with an edit action the "New" menu needs, parsed when the document is stored and
	// kept next to it with the same editor URL, so pages read a small value instead of the document.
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
	private const array FALLBACK_EXTENSIONS = ['docx', 'xlsx', 'pptx', 'odt', 'ods', 'odp'];
	// Lossy to edit, which discovery doesn't say. Not offered where the editor would edit them, so
	// that nobody is taken into such an edit by clicking the file.
	private const array LOSSY_TO_EDIT_EXTENSIONS = ['fb2'];
	// Nextcloud's type for any file it can't tell: listing it would offer everything.
	private const string UNKNOWN_MIME = 'application/octet-stream';
	private const string EXTENSION_PATTERN = '/^[a-zA-Z0-9]{1,20}$/';
	// A failed fetch is not retried by this web server for a minute, so opening files while the
	// editor server is down doesn't wait on it each time. Per node (memcache.local): whether the
	// editor is reachable is per web server. The background job ignores it.
	private const string FAILURE_CACHE_KEY = 'discovery_failed';
	private const int FAILURE_CACHE_TTL = 60;
	// Real documents are below 100 KiB; a larger answer is something else, and receiving it
	// whole would cost memory or disk on every node and end up in app config.
	private const int MAX_DOCUMENT_SIZE = 1024 * 1024;
	// Which editor the known proof keys are from, and whether it signs: "<editor URL>\n<keys>", the
	// keys being NO_PROOF_KEYS for an editor that publishes none. One value, so a request never
	// pairs one address with another's keys, however old the config it holds is. Every successful
	// fetch writes it; a failed one leaves it, so an outage doesn't switch the checks off. Not
	// lazy: every WOPI request reads it.
	private const string PROOF_KEYS_CONFIG = 'proof_keys';
	private const string NO_PROOF_KEYS = 'none';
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
		private WindowClaims $windowClaims,
		private DiscoveryFetchLog $fetchLog,
		private IMimeTypeDetector $mimeTypeDetector,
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
	 * @param bool $acceptUnsigned also take an answer without proof keys from an address that has
	 *                             had them; only for the admin's save or `occ office:setup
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
		$keys = $this->proofKeysIn($parsed);
		// Losing the proof keys would switch off the checks of who calls the WOPI endpoints.
		if (!$acceptUnsigned && $keys === null && $this->needsAcceptanceWithoutProofKeys()) {
			$this->logger->warning('The WOPI discovery of the editor server has no proof keys any more, the stored one is kept. Save the Nextcloud Office admin settings, or run occ office:setup --accept-unsigned-discovery, to accept it.');
			$this->fetchLog->recordFailure($url, DiscoveryFetchProblem::ProofKeysDropped);
			return false;
		}

		// All are written every time, so a run cut off between them is completed by the next one;
		// app config skips a write that doesn't change the value. The keys first: they let the
		// editor's requests in, and keep an accepted unsigned editor accepted if the run stops.
		// Four base64 values, which never contain '|'.
		$this->appConfig->setValueString(Application::APP_ID, self::PROOF_KEYS_CONFIG, $url . "\n" . ($keys === null
			? self::NO_PROOF_KEYS
			: implode('|', [$keys->modulus, $keys->exponent, $keys->oldModulus, $keys->oldExponent])));
		$this->appConfig->setValueArray(Application::APP_ID, self::MIMES_CONFIG, $this->typesOf($url, $parsed));
		$this->appConfig->setValueString(Application::APP_ID, self::DISCOVERY_CONFIG, $url . "\n" . $xml, lazy: true);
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
		// Keys stored with another address already count for nothing; this also forgets keys
		// stored without one, and those of an address the admin goes back to. Emptied, not
		// deleted: app config loses another process's next write to a deleted row.
		$this->appConfig->setValueString(Application::APP_ID, self::PROOF_KEYS_CONFIG, '');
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
		if (!preg_match(self::EXTENSION_PATTERN, $extension)) {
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
	 * The extensions of the files offered to open, in lower case: the stored discovery's, or
	 * FALLBACK_EXTENSIONS while nothing is stored for the configured editor. Empty without an
	 * editor URL. Never fetches.
	 *
	 * @return list<string>
	 */
	public function getOpenableExtensions(): array {
		return $this->storedList('openable', self::FALLBACK_EXTENSIONS);
	}

	/**
	 * The MIME types of those files, as this server names them: the stored discovery's, or
	 * FALLBACK_MIMES while nothing is stored for the configured editor. Empty without an editor
	 * URL. Never fetches.
	 *
	 * A type is listed if any offered extension has it, so not every file of a listed type
	 * opens: the extension decides that.
	 *
	 * @return list<string>
	 */
	public function getOpenableMimeTypes(): array {
		return $this->storedList('mimes', self::FALLBACK_MIMES);
	}

	/**
	 * @param list<string> $fallback
	 * @return list<string>
	 */
	private function storedList(string $key, array $fallback): array {
		$url = $this->getEditorUrl();
		if ($url === '') {
			return [];
		}
		$stored = $this->appConfig->getValueArray(Application::APP_ID, self::MIMES_CONFIG);
		if (($stored['url'] ?? null) !== $url) {
			return $fallback;
		}
		// Stored by a version that didn't keep the extensions: read them from the stored
		// document once, rather than offering less until the next fetch.
		if (!isset($stored['openable'])) {
			$stored = $this->storeTypesOfStoredDocument($url) ?? [];
		}
		/** @var mixed $list */
		$list = $stored[$key] ?? null;
		return is_array($list) ? array_values(array_filter($list, 'is_string')) : $fallback;
	}

	/**
	 * The fallback types for a document that can't be read, so that it is read and reported once.
	 * Null if no document is stored for the editor, or the address changed meanwhile.
	 *
	 * @return array<array-key, mixed>|null as stored under MIMES_CONFIG
	 */
	private function storeTypesOfStoredDocument(string $url): ?array {
		$xml = $this->get();
		if ($xml === null) {
			return null;
		}

		try {
			$types = $this->typesOf($url, $this->parse($xml));
		} catch (\Exception $e) {
			$this->logger->error('Failed to parse WOPI discovery XML: ' . $e->getMessage());
			$types = null;
		}
		// As in refresh(): another process may have saved a new address meanwhile.
		$this->appConfig->clearCache();
		if (!$this->isCurrentEditorUrl($url)) {
			return null;
		}
		$current = $this->appConfig->getValueArray(Application::APP_ID, self::MIMES_CONFIG);
		if (($current['url'] ?? null) !== $url) {
			$current = [];
		}
		// A fetch may have stored them while the document was read: its answer is newer.
		if (isset($current['openable'])) {
			return $current;
		}
		$types ??= [
			'url' => $url,
			'mimes' => self::FALLBACK_MIMES,
			// The version before may have stored it, from a document it could read.
			'editable' => $current['editable'] ?? self::FALLBACK_EXTENSIONS,
			'openable' => self::FALLBACK_EXTENSIONS,
		];
		try {
			$this->appConfig->setValueArray(Application::APP_ID, self::MIMES_CONFIG, $types);
		} catch (\Exception $e) {
			// Read from the document again next time: a page must not fail for this.
			$this->logger->warning('Could not store the editor\'s file types', ['exception' => $e]);
		}
		return $types;
	}

	/**
	 * @return array{url: string, mimes: list<string>, editable: list<string>, openable: list<string>}
	 */
	private function typesOf(string $url, SimpleXMLElement $discovery): array {
		$openable = $this->parseOpenableExtensions($discovery);
		return [
			'url' => $url,
			'mimes' => $this->mimeTypesOf($openable),
			'editable' => $this->parseEditableExtensions($discovery),
			'openable' => $openable,
		];
	}

	/**
	 * The file extensions discovery has an edit action for: the stored discovery's, or
	 * FALLBACK_EXTENSIONS while nothing is stored for the configured editor (also when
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
			return self::FALLBACK_EXTENSIONS;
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
	 * The extensions for which getUrlSrcs() gives an action the editor opens a file with.
	 *
	 * @return list<string>
	 */
	private function parseOpenableExtensions(SimpleXMLElement $discovery): array {
		$nodes = $discovery->xpath('//app/action');
		$actions = [];
		foreach (is_array($nodes) ? $nodes : [] as $action) {
			$extension = strtolower((string)$action['ext']);
			$name = (string)$action['name'];
			if ($name !== '' && preg_match(self::EXTENSION_PATTERN, $extension)) {
				$actions[$extension][$name] = (string)$action['urlsrc'];
			}
		}

		$openable = [];
		foreach ($actions as $key => $urlsrcs) {
			/** @var array-key $key PHP makes a key of digits an int. */
			$extension = (string)$key;
			// A phone with write access takes mobileEdit.
			$lossyEdit = (isset($urlsrcs['edit']) || isset($urlsrcs['mobileEdit'])) && in_array($extension, self::LOSSY_TO_EDIT_EXTENSIONS, true);
			if (EditorActionChooser::opens($urlsrcs) && !$lossyEdit) {
				$openable[] = $extension;
			}
		}
		return $openable;
	}

	/**
	 * @param list<string> $extensions
	 * @return list<string> without the ones this server has no type for
	 */
	private function mimeTypesOf(array $extensions): array {
		$mappings = $this->mimeTypeDetector->getAllMappings();
		$mimes = [];
		foreach ($extensions as $extension) {
			$mime = $mappings[$extension][0] ?? self::UNKNOWN_MIME;
			if ($mime !== self::UNKNOWN_MIME) {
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
	 * The configured editor server and its proof keys, from what is stored: null while nothing
	 * stored is about that address, so that it isn't known whether it signs. Never fetches.
	 */
	public function knownEditor(): ?KnownEditor {
		[$address, $keys] = $this->storedKeys();
		if ($address !== null && $this->isCurrentEditorUrl($address)) {
			if ($keys === self::NO_PROOF_KEYS) {
				return new KnownEditor(null);
			}
			$proofKeys = self::readKeys($keys);
			if ($proofKeys !== null) {
				return new KnownEditor($proofKeys);
			}
		}

		// Nothing usable for this address, as after an upgrade: the stored discovery says.
		$xml = $this->get();
		if ($xml === null) {
			return null;
		}
		try {
			return new KnownEditor($this->proofKeysIn($this->parse($xml)));
		} catch (\Exception $e) {
			$this->logger->error('Failed to parse WOPI discovery XML: ' . $e->getMessage());
			return null;
		}
	}

	/**
	 * The editor's proof keys, or null when it doesn't sign its requests or isn't known;
	 * knownEditor() tells those apart.
	 */
	public function getProofKeys(): ?WopiProofKeys {
		return $this->knownEditor()?->proofKeys;
	}

	/**
	 * Read discovery from the editor now, at most once per PROOF_REFRESH_PERIOD, and return
	 * knownEditor().
	 *
	 * What is known stays in place until the new keys are stored, so requests arriving during
	 * the fetch use it rather than fetching too.
	 */
	public function refreshKnownEditor(): ?KnownEditor {
		if ($this->windowClaims->claim(self::PROOF_REFRESH_CLAIM, self::PROOF_REFRESH_PERIOD)) {
			// Not forced: while this web server remembers a failed fetch, nothing is fetched.
			$this->refresh();
		}

		return $this->knownEditor();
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
	 * Whether discovery without proof keys needs the admin's acceptance. A known editor says it
	 * itself. While nothing is known about this address, only keys stored without one, by an
	 * earlier version, count: they may be this editor's. Keys of another address are another
	 * editor's.
	 */
	private function needsAcceptanceWithoutProofKeys(): bool {
		$editor = $this->knownEditor();
		if ($editor !== null) {
			return $editor->proofKeys !== null;
		}

		[$address, $keys] = $this->storedKeys();
		return $address === null && self::readKeys($keys) !== null;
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

	/**
	 * @return array{string|null, string} the address the stored keys are from, null for a value
	 *                                    without one, and the keys
	 */
	private function storedKeys(): array {
		$parts = explode("\n", $this->appConfig->getValueString(Application::APP_ID, self::PROOF_KEYS_CONFIG), 2);

		return count($parts) === 2 ? [$parts[0], $parts[1]] : [null, $parts[0]];
	}

	private static function readKeys(string $keys): ?WopiProofKeys {
		$parts = explode('|', $keys);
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
		$internalUrl = $this->getEditorUrl();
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
		return EditorSettingsWriter::normalise($url) === $this->getEditorUrl();
	}

	/** As the settings page saves it: a value set by hand may have slashes or white space around it. */
	private function getEditorUrl(): string {
		return EditorSettingsWriter::normalise($this->appConfig->getValueString('office', 'wopi_url', ''));
	}
}
