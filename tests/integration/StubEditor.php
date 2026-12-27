<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Tests\Integration;

use GuzzleHttp\Middleware;
use OCA\Office\Http\AccessTokenReader;
use Psr\Http\Message\RequestInterface;

/**
 * Stands in for the editor server: serves a discovery document with edit actions and a
 * proof key (php -S on a free local port), and signs WOPI requests with that key as an
 * editor does. Keys and signatures use ext-openssl only, so the signing side shares no
 * code with the app's verifier; tests/fixtures/wopi-proof-euro-office.json pins the
 * signed-data layout against Euro-Office's own.
 */
final class StubEditor {
	// .NET ticks (100 ns since 0001-01-01) at the Unix epoch.
	private const int EPOCH_TICKS = 621355968000000000;
	public const string PRODUCT_VERSION = '1.2.3';
	public const string DECOY_PRODUCT_VERSION = '6.6.6';

	/** @param resource $process */
	private function __construct(
		public readonly string $url,
		private \OpenSSLAsymmetricKey $key,
		private $process,
		private string $root,
	) {
	}

	public static function start(): self {
		$key = self::newKey();
		$port = self::freePort();
		$url = 'http://127.0.0.1:' . $port;

		$root = sys_get_temp_dir() . '/office-stub-editor-' . bin2hex(random_bytes(6));
		mkdir($root . '/hosting', 0700, true);
		file_put_contents($root . '/hosting/discovery', self::discovery($url, $key));
		// For EditorServerClient's tests: a redirect to ?to=, a small gzip answer that inflates to
		// 8 MiB, and a page that records being requested (php -S runs .php files in its root).
		file_put_contents($root . '/hosting/redirect.php', '<?php header("Location: " . $_GET["to"], true, 302);');
		file_put_contents($root . '/hosting/gzip-bomb.php', '<?php header("Content-Encoding: gzip"); echo gzencode(str_repeat("\0", 8 * 1024 * 1024), 9);');
		file_put_contents($root . '/hit.php', '<?php file_put_contents(__DIR__ . "/hit", "1"); echo "decoy";');
		// About 4 MiB of empty stored deflate blocks in a gzip answer: large on the wire, nothing inflated.
		file_put_contents($root . '/hosting/empty-blocks.php', '<?php header("Content-Encoding: gzip"); echo "\x1f\x8b\x08\x00\x00\x00\x00\x00\x00\x03"; $b = str_repeat("\x00\x00\x00\xff\xff", 1000); for ($i = 0; $i < 800; $i++) { echo $b; } echo "\x01\x00\x00\xff\xff\x00\x00\x00\x00\x00\x00\x00\x00";');
		// The capabilities, and a decoy where discovery's capabilities link points: the app must
		// fetch them from wopi_url, never from a link the editor server hands it.
		file_put_contents($root . '/hosting/capabilities', '{"productVersion":"' . self::PRODUCT_VERSION . '","hasTemplateSource":true}');
		mkdir($root . '/elsewhere', 0700);
		file_put_contents($root . '/elsewhere/capabilities', '{"productVersion":"' . self::DECOY_PRODUCT_VERSION . '"}');

		$process = proc_open(
			[PHP_BINARY, '-S', '127.0.0.1:' . $port, '-t', $root],
			[0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
			$pipes,
		);
		if (!is_resource($process)) {
			throw new \RuntimeException('Could not start the stub editor');
		}

		$editor = new self($url, $key, $process, $root);
		for ($attempt = 0; $attempt < 50; $attempt++) {
			$socket = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.1);
			if ($socket !== false) {
				fclose($socket);
				return $editor;
			}
			usleep(100_000);
		}

		$editor->stop();
		throw new \RuntimeException('The stub editor did not start listening on port ' . $port);
	}

	/** Whether anything requested /hit.php. */
	public function wasHit(): bool {
		return file_exists($this->root . '/hit');
	}

	public function stop(): void {
		proc_terminate($this->process);
		proc_close($this->process);
		@unlink($this->root . '/hosting/discovery');
		@unlink($this->root . '/hosting/redirect.php');
		@unlink($this->root . '/hosting/gzip-bomb.php');
		@unlink($this->root . '/hit.php');
		@unlink($this->root . '/hosting/empty-blocks.php');
		@unlink($this->root . '/hit');
		@unlink($this->root . '/hosting/capabilities');
		@unlink($this->root . '/elsewhere/capabilities');
		@rmdir($this->root . '/elsewhere');
		@rmdir($this->root . '/hosting');
		@rmdir($this->root);
	}

	public static function newKey(): \OpenSSLAsymmetricKey {
		$key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
		if ($key === false) {
			throw new \RuntimeException('Could not generate an RSA key: ' . openssl_error_string());
		}

		return $key;
	}

	/**
	 * X-WOPI-TimeStamp and X-WOPI-Proof for a request to $url, signed with this editor's
	 * key unless another is given.
	 *
	 * @return array{X-WOPI-TimeStamp: string, X-WOPI-Proof: string}
	 */
	public function proofHeaders(string $accessToken, string $url, ?int $unixTime = null, ?\OpenSSLAsymmetricKey $key = null): array {
		$ticks = ($unixTime ?? time()) * 10_000_000 + self::EPOCH_TICKS;
		if (!openssl_sign(self::proofInput($accessToken, $url, $ticks), $signature, $key ?? $this->key, OPENSSL_ALGO_SHA256)) {
			throw new \RuntimeException('Could not sign: ' . openssl_error_string());
		}

		return [
			'X-WOPI-TimeStamp' => (string)$ticks,
			'X-WOPI-Proof' => base64_encode($signature),
		];
	}

	/**
	 * Guzzle middleware that signs every request to the WOPI endpoints, as the editor does.
	 */
	public function signingMiddleware(): callable {
		return Middleware::mapRequest(function (RequestInterface $request): RequestInterface {
			if (!str_contains($request->getUri()->getPath(), '/apps/office/wopi/')) {
				return $request;
			}

			// The token the request carries, read the way the server reads it: a non-empty
			// access_token parameter, else the header (an editor using access_header signs that).
			parse_str($request->getUri()->getQuery(), $query);
			$param = $query['access_token'] ?? null;
			$accessToken = is_string($param) && $param !== '' ? $param : $request->getHeaderLine(AccessTokenReader::HEADER);
			foreach ($this->proofHeaders($accessToken, (string)$request->getUri()) as $name => $value) {
				$request = $request->withHeader($name, $value);
			}

			return $request;
		});
	}

	/**
	 * MS-WOPI proof data: length-prefixed access token, upper-cased URL and timestamp.
	 */
	public static function proofInput(string $accessToken, string $url, int $ticks): string {
		$url = strtoupper($url);

		return pack('N', strlen($accessToken)) . $accessToken
			. pack('N', strlen($url)) . $url
			. pack('N', 8) . pack('J', $ticks);
	}

	/**
	 * Answer discovery with it, or with a page that isn't discovery, as a broken editor or proxy would.
	 */
	public function serveDiscovery(bool $serve): void {
		$document = $this->root . '/hosting/discovery';
		if (!$serve) {
			rename($document, $document . '.aside');
			file_put_contents($document, '<html>Bad gateway</html>');
		} elseif (file_exists($document . '.aside')) {
			rename($document . '.aside', $document);
		}
	}

	/**
	 * Serve discovery with or without the proof key, as an editor that stopped signing would.
	 */
	public function signDiscovery(bool $sign): void {
		file_put_contents($this->root . '/hosting/discovery', self::discovery($this->url, $this->key, $sign));
	}

	private static function discovery(string $url, \OpenSSLAsymmetricKey $key, bool $sign = true): string {
		$details = openssl_pkey_get_details($key);
		if ($details === false || !isset($details['rsa']['n'], $details['rsa']['e'])) {
			throw new \RuntimeException('Could not read the RSA key');
		}
		$modulus = base64_encode($details['rsa']['n']);
		$exponent = base64_encode($details['rsa']['e']);
		$proofKey = $sign ? "<proof-key value=\"\" modulus=\"{$modulus}\" exponent=\"{$exponent}\" oldvalue=\"\" oldmodulus=\"{$modulus}\" oldexponent=\"{$exponent}\"/>" : '';
		// The placeholders Euro-Office's urlsrc carries. Its mobile actions are its edit and view
		// pages with mobile=1, which its WOPI page reads to load the mobile editor.
		$urlsrcFor = static fn (string $mode, string $mobile = ''): string => htmlspecialchars($url . '/hosting/wopi/word/' . $mode . '?' . $mobile . '<rs=DC_LLCC&><dchat=DISABLE_CHAT&><embed=EMBEDDED&><thm=THEME_ID&><ui=UI_LLCC&><wopisrc=WOPI_SOURCE&>', ENT_XML1);
		$urlsrc = $urlsrcFor('edit');
		$view = $urlsrcFor('view');
		$mobileEdit = $urlsrcFor('edit', 'mobile=1&');
		$mobileView = $urlsrcFor('view', 'mobile=1&');
		// As Collabora offers a PDF: only view_comment.
		$viewComment = $urlsrcFor('view_comment');

		return <<<XML
			<?xml version="1.0" encoding="utf-8"?>
			<wopi-discovery>
				<net-zone name="external-http">
					<app name="application/vnd.openxmlformats-officedocument.wordprocessingml.document">
						<action name="edit" ext="docx" urlsrc="{$urlsrc}"/>
						<action name="view" ext="docx" urlsrc="{$view}"/>
						<action name="mobileEdit" ext="docx" urlsrc="{$mobileEdit}"/>
						<action name="mobileView" ext="docx" urlsrc="{$mobileView}"/>
					</app>
					<app name="application/vnd.ms-word.template.macroEnabled.12">
						<action name="edit" ext="dotm" urlsrc="{$urlsrc}"/>
						<action name="view" ext="dotm" urlsrc="{$view}"/>
						<action name="mobileEdit" ext="dotm" urlsrc="{$mobileEdit}"/>
						<action name="mobileView" ext="dotm" urlsrc="{$mobileView}"/>
					</app>
					<app name="application/vnd.oasis.opendocument.text">
						<action name="edit" ext="odt" urlsrc="{$urlsrc}"/>
					</app>
					<app name="application/vnd.oasis.opendocument.spreadsheet">
						<action name="edit" ext="ods" urlsrc="{$urlsrc}"/>
					</app>
					<app name="application/pdf">
						<action name="view_comment" ext="pdf" urlsrc="{$viewComment}"/>
					</app>
					<app name="Capabilities">
						<action name="getinfo" ext="" requires="locks,update" urlsrc="{$url}/elsewhere/capabilities"/>
					</app>
				</net-zone>
				{$proofKey}
			</wopi-discovery>
			XML;
	}

	private static function freePort(): int {
		$server = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
		if ($server === false) {
			throw new \RuntimeException('No free port: ' . $errstr);
		}
		$name = (string)stream_socket_get_name($server, false);
		fclose($server);

		return (int)substr($name, strrpos($name, ':') + 1);
	}
}
