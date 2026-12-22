<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Tests\Unit\Service;

use OCA\Office\Exception\EditorDiscoveryFailedException;
use OCA\Office\Exception\InvalidEditorSettingException;
use OCA\Office\Service\DiscoveryService;
use OCA\Office\Service\EditorCapabilitiesRefresher;
use OCA\Office\Service\EditorCapabilitiesStore;
use OCA\Office\Service\EditorServerClient;
use OCA\Office\Service\EditorSettingsWriter;
use OCA\Office\Service\WopiAllowlist;
use OCP\Http\Client\IClient;
use OCP\Http\Client\IClientService;
use OCP\Http\Client\IResponse;
use OCP\IAppConfig;
use OCP\Security\Ip\IFactory;
use OCP\Security\Ip\IRange;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

final class EditorSettingsWriterTest extends TestCase {
	private const array STORED = [
		'wopi_url' => 'https://eo.example.com',
		'public_wopi_url' => '',
		'callback_url' => '',
		'disable_certificate_verification' => 'no',
		'wopi_allowlist' => '10.0.0.1',
	];

	/** @var array<string, string> */
	private array $config = self::STORED;
	/** @var list<string> */
	private array $fetches = [];
	private int $resets = 0;

	private ?\Throwable $refreshThrows = null;
	private ?\Throwable $resetThrows = null;

	private function writer(bool $editorAnswers = true): EditorSettingsWriter {
		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('getValueString')->willReturnCallback(fn (string $app, string $key, string $default = ''): string => $this->config[$key] ?? $default);
		$appConfig->method('setValueString')->willReturnCallback(function (string $app, string $key, string $value): bool {
			$this->config[$key] = $value;
			return true;
		});
		$discovery = $this->createMock(DiscoveryService::class);
		$discovery->method('resetCache')->willReturnCallback(function (): void {
			$this->resets++;
			if ($this->resetThrows !== null) {
				throw $this->resetThrows;
			}
		});
		$discovery->method('refresh')->willReturnCallback(function (bool $force = false, bool $acceptUnsigned = false) use ($editorAnswers): bool {
			$this->fetches[] = 'discovery' . ($acceptUnsigned ? ':unsigned' : '');
			if ($this->refreshThrows !== null) {
				throw $this->refreshThrows;
			}
			return $editorAnswers;
		});
		$client = $this->createMock(IClient::class);
		$client->method('get')->willReturnCallback(function (): IResponse {
			$this->fetches[] = 'capabilities';
			$body = fopen('php://memory', 'r+');
			fwrite($body, '{"productVersion":"9.3.8"}');
			rewind($body);
			$response = $this->createMock(IResponse::class);
			$response->method('getBody')->willReturn($body);
			return $response;
		});
		$clientService = $this->createMock(IClientService::class);
		$clientService->method('newClient')->willReturn($client);
		$logger = $this->createMock(LoggerInterface::class);
		$capabilities = new EditorCapabilitiesRefresher(
			new EditorServerClient($clientService, $appConfig, $logger),
			new EditorCapabilitiesStore($appConfig),
			$appConfig,
			$logger,
		);
		// Addresses and "/24" ranges only, enough to tell valid entries from invalid ones.
		$ipFactory = $this->createMock(IFactory::class);
		$ipFactory->method('rangeFromString')->willReturnCallback(function (string $range): IRange {
			if (!str_ends_with($range, '/24') && filter_var($range, FILTER_VALIDATE_IP) === false) {
				throw new \InvalidArgumentException();
			}
			return $this->createMock(IRange::class);
		});
		return new EditorSettingsWriter($appConfig, $discovery, $capabilities, new WopiAllowlist($ipFactory));
	}

	public function testSavesTheAllowlistWithTheOtherSettings(): void {
		$this->assertTrue($this->writer()->save('https://eo.example.com', '', '', false, " 10.0.0.2, 10.0.1.0/24\n"));

		$this->assertSame('10.0.0.2, 10.0.1.0/24', $this->config['wopi_allowlist']);
		$this->assertSame(['discovery', 'capabilities'], $this->fetches);
	}

	public function testStoresTheAllowlistWithOneSeparator(): void {
		$this->writer()->save('https://eo.example.com', '', '', false, "10.0.0.2;10.0.1.0/24 |\t::1");

		$this->assertSame('10.0.0.2, 10.0.1.0/24, ::1', $this->config['wopi_allowlist']);
	}

	/** Tabs and line breaks separate entries: a list kept one per line is not a control character problem. */
	public function testAnAllowlistSeparatedByTabsAndLineBreaksIsSaved(): void {
		$this->writer()->save('https://eo.example.com', '', '', false, "10.0.0.2\t10.0.1.0/24\r\n::1\n");

		$this->assertSame('10.0.0.2, 10.0.1.0/24, ::1', $this->config['wopi_allowlist']);
	}

	public function testNoAllowlistKeepsTheSavedOne(): void {
		$this->writer()->save('https://eo.example.com', '', '', false);

		$this->assertSame('10.0.0.1', $this->config['wopi_allowlist']);
	}

	public function testAnEmptyAllowlistLetsAnyCallerIn(): void {
		$this->writer()->save('https://eo.example.com', '', '', false, '');

		$this->assertSame('', $this->config['wopi_allowlist']);
	}

	/** White space alone is an empty list, not a list of no addresses. */
	public function testAWhiteSpaceOnlyAllowlistIsStoredEmpty(): void {
		$this->writer()->save('https://eo.example.com', '', '', false, " \n\t ");

		$this->assertSame('', $this->config['wopi_allowlist']);
	}

	/** @return array<string, array{string, string, ?string, string}> */
	public static function refused(): array {
		return [
			'an allowlist entry that is no address' => ['https://new-eo.example.com', '', '10.0.0.2 eo.example.com', 'eo.example.com'],
			// The caller check would refuse every editor request.
			'an allowlist of separators only' => ['https://new-eo.example.com', '', ' , ; ', 'wopi_allowlist has no IP addresses or ranges'],
			'an editor URL that is not http' => ['file:///etc/passwd', '', '10.0.0.2', 'wopi_url must use the http or https scheme'],
			'a callback URL with credentials' => ['https://new-eo.example.com', 'https://user:secret@nc.example.com', '10.0.0.2', 'callback_url must not contain credentials'],
			// MySQL and PostgreSQL refuse to store it.
			'an editor URL that is not UTF-8' => ["https://new-eo.example.com/\xff", '', '10.0.0.2', 'wopi_url is not valid UTF-8'],
			'a callback URL that is not UTF-8' => ['https://new-eo.example.com', "https://nc.example.com/\xfe", '10.0.0.2', 'callback_url is not valid UTF-8'],
			'an editor URL with a line break in it' => ["https://new-eo.\nexample.com", '', '10.0.0.2', 'wopi_url must not contain spaces or control characters'],
			'a callback URL with an escape character' => ['https://new-eo.example.com', "https://nc.example.com/\x1b", '10.0.0.2', 'callback_url must not contain spaces or control characters'],
			'an editor URL with a C1 control character' => ["https://new-eo.example.com/\u{009B}31m", '', '10.0.0.2', 'wopi_url must not contain spaces or control characters'],
			'an editor URL with a space in it' => ['https://new-eo.example.com/office suite', '', '10.0.0.2', 'wopi_url must not contain spaces or control characters'],
			'a callback URL ending in a pasted non-breaking space' => ['https://new-eo.example.com', "https://nc.example.com\u{00A0}", '10.0.0.2', 'callback_url must not contain spaces or control characters'],
			// A badly filled script variable, not a wish to clear the setting.
			'an editor URL of a space only' => [' ', '', '10.0.0.2', 'wopi_url must not contain spaces or control characters'],
			'a callback URL of a line break only' => ['https://new-eo.example.com', "\n", '10.0.0.2', 'callback_url must not contain spaces or control characters'],
			'an editor URL of a slash only' => ['/', '', '10.0.0.2', 'wopi_url must use the http or https scheme'],
			'an allowlist entry with a control character' => ['https://new-eo.example.com', '', "10.0.0.2\n10.0.0.3\x1b", 'entries that are not IP addresses or ranges'],
		];
	}

	/** A refused value saves nothing, the other values included, and fetches nothing. */
	#[DataProvider('refused')]
	public function testARefusedValueSavesNothing(string $wopiUrl, string $callbackUrl, ?string $allowlist, string $message): void {
		try {
			$this->writer()->save($wopiUrl, '', $callbackUrl, true, $allowlist);
			$this->fail('expected the value to be refused');
		} catch (InvalidEditorSettingException $e) {
			$this->assertStringContainsString($message, $e->getMessage());
		}

		$this->assertSame(self::STORED, $this->config);
		$this->assertSame([], $this->fetches);
	}

	/** The public URL goes through the same checks as the others. */
	public function testAPublicUrlThatIsNotUtf8SavesNothing(): void {
		try {
			$this->writer()->save('https://new-eo.example.com', "https://office.example.com/\xff", '', false);
			$this->fail('expected the public URL to be refused');
		} catch (InvalidEditorSettingException $e) {
			$this->assertStringContainsString('public_wopi_url is not valid UTF-8', $e->getMessage());
		}

		$this->assertSame(self::STORED, $this->config);
	}

	public function testAPublicUrlWithAControlCharacterSavesNothing(): void {
		try {
			$this->writer()->save('https://new-eo.example.com', "https://office.example.com/\x7f", '', false);
			$this->fail('expected the public URL to be refused');
		} catch (InvalidEditorSettingException $e) {
			$this->assertSame('public_wopi_url must not contain spaces or control characters', $e->getMessage());
		}

		$this->assertSame(self::STORED, $this->config);
	}

	/** @return array<string, array{string, string, string, string}> */
	public static function urlsWithoutAHost(): array {
		$rows = [];
		// What a script makes of an empty host name.
		foreach (['http://', 'https:///', 'http:'] as $url) {
			$rows["editor URL $url"] = [$url, '', '', 'wopi_url'];
			$rows["public URL $url"] = ['https://new-eo.example.com', $url, '', 'public_wopi_url'];
			$rows["callback URL $url"] = ['https://new-eo.example.com', '', $url, 'callback_url'];
		}
		return $rows;
	}

	#[DataProvider('urlsWithoutAHost')]
	public function testAUrlWithoutAHostSavesNothing(string $wopiUrl, string $publicWopiUrl, string $callbackUrl, string $field): void {
		try {
			$this->writer()->save($wopiUrl, $publicWopiUrl, $callbackUrl, true);
			$this->fail('expected the URL to be refused');
		} catch (InvalidEditorSettingException $e) {
			$this->assertSame("$field must have a host name", $e->getMessage());
		}

		$this->assertSame(self::STORED, $this->config);
		$this->assertSame(0, $this->resets, 'the proof keys stay');
		$this->assertSame([], $this->fetches);
	}

	/** A failure after the settings are written says so: they are in force, the discovery isn't. */
	public function testAFailureAfterSavingSaysTheSettingsWereSaved(): void {
		$this->refreshThrows = new \RuntimeException('database gone');

		try {
			$this->writer()->save('https://new-eo.example.com', '', '', false, '10.0.0.2');
			$this->fail('expected the failure to come through');
		} catch (EditorDiscoveryFailedException $e) {
			$this->assertSame('database gone', $e->getPrevious()?->getMessage());
		}

		$this->assertSame('https://new-eo.example.com', $this->config['wopi_url']);
		$this->assertSame('10.0.0.2', $this->config['wopi_allowlist']);
	}

	/** Forgetting the previous editor's discovery comes after the save too. */
	public function testAFailureForgettingThePreviousEditorSaysTheSettingsWereSaved(): void {
		$this->resetThrows = new \RuntimeException('cache gone');

		try {
			$this->writer()->save('https://new-eo.example.com', '', '', false);
			$this->fail('expected the failure to come through');
		} catch (EditorDiscoveryFailedException $e) {
			$this->assertSame('cache gone', $e->getPrevious()?->getMessage());
		}

		$this->assertSame('https://new-eo.example.com', $this->config['wopi_url']);
		$this->assertSame([], $this->fetches);
	}

	public function testReportsAnEditorThatDoesNotAnswerAfterSaving(): void {
		$this->assertFalse($this->writer(editorAnswers: false)->save('https://new-eo.example.com', '', '', false, '10.0.0.2'));

		$this->assertSame('https://new-eo.example.com', $this->config['wopi_url']);
		$this->assertSame('10.0.0.2', $this->config['wopi_allowlist']);
		// A new editor, so a discovery without proof keys would be accepted.
		$this->assertSame(['discovery:unsigned'], $this->fetches, 'an editor that did not answer discovery costs no second timeout');
	}

	/**
	 * A discovery without proof keys replaces one with them only when the editor changed or the
	 * caller accepts it: a scripted rerun must not switch the proof checks off.
	 */
	public function testAcceptsAnUnsignedDiscoveryOnlyForANewEditorOrWhenTold(): void {
		$this->writer()->save('https://eo.example.com', '', '', false);
		$this->writer()->save('https://new-eo.example.com', '', '', false);
		$this->config['wopi_url'] = 'https://eo.example.com';
		$this->writer()->save('https://eo.example.com', '', '', false, acceptUnsigned: true);

		$this->assertSame(['discovery', 'capabilities', 'discovery:unsigned', 'capabilities', 'discovery:unsigned', 'capabilities'], $this->fetches);
	}

	/**
	 * A URL stored with a trailing slash, as some setups write it by hand, names the same editor:
	 * a rerun must neither forget its proof keys nor accept a discovery without them.
	 */
	public function testAStoredUrlWithATrailingSlashIsTheSameEditor(): void {
		$this->config['wopi_url'] = 'https://eo.example.com/';

		$this->writer()->save('https://eo.example.com/', '', '', false);

		$this->assertSame(0, $this->resets);
		$this->assertSame(['discovery', 'capabilities'], $this->fetches);
	}

	public function testTrimsWhiteSpaceAroundTheUrls(): void {
		$this->writer()->save(' https://eo.example.com/ ', "https://office.example.com \n", "\thttps://nc.example.com ", false);

		$this->assertSame('https://eo.example.com', $this->config['wopi_url']);
		$this->assertSame('https://office.example.com', $this->config['public_wopi_url']);
		$this->assertSame('https://nc.example.com', $this->config['callback_url']);
		$this->assertSame(0, $this->resets, 'the same editor');
	}

	/** As with a trailing slash: a rerun must not count it as a new editor. */
	public function testAStoredUrlWithWhiteSpaceAroundItIsTheSameEditor(): void {
		$this->config['wopi_url'] = 'https://eo.example.com/ ';

		$this->writer()->save('https://eo.example.com/ ', '', '', false);

		$this->assertSame(0, $this->resets);
		$this->assertSame(['discovery', 'capabilities'], $this->fetches);
	}

	/** A script repeats such a URL: it must not count as a new editor, which forgets the proof keys. */
	public function testARepeatedUrlWithWhiteSpaceBeforeItsSlashIsTheSameEditor(): void {
		$writer = $this->writer(editorAnswers: false);

		$writer->save('https://eo.example.com /', 'https://office.example.com / ', 'https://nc.example.com //', false);
		$writer->save('https://eo.example.com /', 'https://office.example.com / ', 'https://nc.example.com //', false);

		$this->assertSame(0, $this->resets);
		$this->assertSame(['discovery', 'discovery'], $this->fetches, 'an unsigned discovery is not accepted');
		$this->assertSame('https://eo.example.com', $this->config['wopi_url']);
		$this->assertSame('https://office.example.com', $this->config['public_wopi_url']);
		$this->assertSame('https://nc.example.com', $this->config['callback_url']);
	}

	public function testAStoredUrlWithWhiteSpaceBeforeItsSlashIsTheSameEditor(): void {
		$this->config['wopi_url'] = 'https://eo.example.com /';

		$this->writer()->save('https://eo.example.com', '', '', false);

		$this->assertSame(0, $this->resets);
	}

	public function testNoEditorFetchesNothing(): void {
		$this->assertTrue($this->writer()->save('', '', '', false));

		$this->assertSame([], $this->fetches);
	}
}
