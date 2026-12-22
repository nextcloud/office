<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Tests\Unit\SetupCheck;

use OCA\Office\Service\WopiAllowlist;
use OCA\Office\SetupCheck\EditorCallbackSetupCheck;
use OCA\Office\Tests\Unit\Support\AppConfigFake;
use OCA\Office\Tests\Unit\Support\SetupCheckFakes;
use OCP\IConfig;
use OCP\Security\Ip\IFactory;
use OCP\Security\Ip\IRange;
use OCP\Security\ITrustedDomainHelper;
use OCP\SetupCheck\SetupResult;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class EditorCallbackSetupCheckTest extends TestCase {
	use AppConfigFake;
	use SetupCheckFakes;

	/** @var list<string> */
	private array $trustedHosts = ['nc.example.com'];
	/** @var array<string, mixed> config.php, as a fresh install behind one name has it */
	private array $systemConfig = ['trusted_domains' => ['localhost', 'nc.example.com']];
	private EditorCallbackSetupCheck $check;

	protected function setUp(): void {
		$trusted = $this->createMock(ITrustedDomainHelper::class);
		$trusted->method('isTrustedUrl')->willReturnCallback(fn (string $url): bool => in_array(parse_url($url, PHP_URL_HOST), $this->trustedHosts, true));
		// Stands in for Nextcloud's parser: IPv4 addresses and ranges only.
		$ipFactory = $this->createMock(IFactory::class);
		$ipFactory->method('rangeFromString')->willReturnCallback(function (string $range): IRange {
			if (preg_match('#^\d{1,3}(\.\d{1,3}){3}(/\d{1,2})?$#', $range) !== 1) {
				throw new \InvalidArgumentException('not a range');
			}
			return $this->createMock(IRange::class);
		});
		$config = $this->createMock(IConfig::class);
		$config->method('getSystemValue')->willReturnCallback(fn (string $key, mixed $default = '') => $this->systemConfig[$key] ?? $default);
		$config->method('getSystemValueString')->willReturnCallback(fn (string $key, string $default = ''): string => $this->systemConfig[$key] ?? $default);
		$this->check = new EditorCallbackSetupCheck($this->fakeAppConfig(), $config, $trusted, new WopiAllowlist($ipFactory), $this->fakeL10n());
		$this->appConfigValues['wopi_url'] = 'http://eo';
	}

	public function testPassesWithoutACallbackUrlAndSaysWhatIsNotTestedOrRecorded(): void {
		$result = $this->check->run();

		$this->assertSame(SetupResult::SUCCESS, $result->getSeverity());
		$this->assertStringContainsString('Whether the editor server reaches the address users open Nextcloud at, and whether its address is in the WOPI allowlist, is not tested from here', (string)$result->getDescription());
		$this->assertStringContainsString('Requests the WOPI allowlist turns away are only in the Nextcloud log.', (string)$result->getDescription());
		$this->assertStringNotContainsString('Saves from the Nextcloud Office editor server', (string)$result->getDescription(), 'that check can\'t see them');
	}

	public function testPassesWithATrustedCallbackUrl(): void {
		$this->appConfigValues['callback_url'] = 'https://nc.example.com';

		$result = $this->check->run();

		$this->assertSame(SetupResult::SUCCESS, $result->getSeverity());
		$this->assertStringContainsString('reaches https://nc.example.com,', (string)$result->getDescription());
	}

	/** @return array<string, array{string}> */
	public static function unusableCallbackUrls(): array {
		return [
			'another scheme' => ['ftp://nc.example.com'],
			'no scheme' => ['nc.example.com'],
			'credentials' => ['https://admin:secret@nc.example.com'],
			'a user name' => ['https://admin@nc.example.com'],
			'no host' => ['https://'],
			// The editor is given the value as stored.
			'a trailing space' => ['https://nc.example.com '],
			'a trailing line break' => ["https://nc.example.com\n"],
			'a space inside' => ['https://nc.example.com/a b'],
			'a non-breaking space' => ["https://nc.example.com/\u{00A0}"],
			'a C1 control character' => ["https://nc.example.com/\u{009B}"],
			'not UTF-8' => ["https://nc.example.com/\xff"],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('unusableCallbackUrls')]
	public function testFailsForACallbackUrlTheEditorCantUse(string $callbackUrl): void {
		// Set with occ, which skips the admin settings' own check.
		$this->appConfigValues['callback_url'] = $callbackUrl;

		$result = $this->check->run();

		$this->assertSame(SetupResult::ERROR, $result->getSeverity());
		$this->assertStringContainsString('is not an http or https URL without a user name or password', (string)$result->getDescription());
	}

	/** @return array<string, array{string}> */
	public static function callbackUrlsWithCredentials(): array {
		return [
			'with a scheme' => ['https://admin:s3cret@nc.example.com/path'],
			'without a scheme' => ['admin:s3cret@nc.example.com/path'],
			'a slash in the password' => ['https://admin:s3/cret@nc.example.com/path'],
		];
	}

	/** occ can store any string; a refused one isn't quoted, since where its user info ends can't be told. */
	#[\PHPUnit\Framework\Attributes\DataProvider('callbackUrlsWithCredentials')]
	public function testDoesNotQuoteACallbackUrlItRefuses(string $callbackUrl): void {
		$this->appConfigValues['callback_url'] = $callbackUrl;

		$result = $this->check->run();

		$this->assertSame(SetupResult::ERROR, $result->getSeverity());
		$this->assertStringStartsWith('The callback URL is not an http or https URL without a user name or password.', (string)$result->getDescription());
		$this->assertStringNotContainsString('s3', (string)$result->getDescription());
		$this->assertStringNotContainsString('nc.example.com', (string)$result->getDescription());
	}

	public function testWarnsWhenTheCallbackHostIsNotATrustedDomain(): void {
		$this->appConfigValues['callback_url'] = 'http://nextcloud-internal:8080';

		$result = $this->check->run();

		$this->assertSame(SetupResult::WARNING, $result->getSeverity());
		$this->assertStringContainsString('The host of the callback URL http://nextcloud-internal:8080 is not one of Nextcloud\'s trusted domains', (string)$result->getDescription());
	}

	public function testWarnsAboutAllowlistEntriesTheAllowlistIgnores(): void {
		$this->appConfigValues['wopi_allowlist'] = '10.0.0.0/8, eo.example.com;192.168.1.5 | 10.0.0.300x';

		$result = $this->check->run();

		$this->assertSame(SetupResult::WARNING, $result->getSeverity());
		$this->assertSame('These entries of the WOPI allowlist are not IP addresses or ranges and are ignored: eo.example.com, 10.0.0.300x.', $result->getDescription());
	}

	public function testReportsAnUntrustedHostAndIgnoredEntriesTogether(): void {
		$this->appConfigValues['callback_url'] = 'http://nextcloud-internal';
		$this->appConfigValues['wopi_allowlist'] = '10.0.0.0/8, eo';

		$result = $this->check->run();

		$this->assertSame(SetupResult::WARNING, $result->getSeverity());
		$this->assertStringContainsString('trusted domains', (string)$result->getDescription());
		$this->assertStringContainsString('are ignored: eo.', (string)$result->getDescription());
	}

	/** WopiAllowlistMiddleware treats any non-blank value as a list, and finds nobody in this one. */
	public function testFailsForAnAllowlistOfSeparatorsOnly(): void {
		$this->appConfigValues['wopi_allowlist'] = ' , ; ';

		$result = $this->check->run();

		$this->assertSame(SetupResult::ERROR, $result->getSeverity());
		$this->assertSame('The WOPI allowlist has no IP address or range, so Nextcloud refuses every request from the editor server and no document can be opened or saved. Correct it, or empty it to allow any address.', $result->getDescription());
	}

	/** The allowlist middleware refuses every request when no entry is an address or range. */
	public function testFailsWhenNoAllowlistEntryIsAnAddressOrRange(): void {
		$this->appConfigValues['wopi_allowlist'] = 'eo.example.com, 10.0.0.300x';

		$result = $this->check->run();

		$this->assertSame(SetupResult::ERROR, $result->getSeverity());
		$this->assertSame('No entry of the WOPI allowlist is an IP address or range (eo.example.com, 10.0.0.300x), so Nextcloud refuses every request from the editor server and no document can be opened or saved. Correct it, or empty it to allow any address.', $result->getDescription());
	}

	/**
	 * With an "@" or "://" anywhere in the list, no entry is quoted: the list is split on commas and
	 * spaces, so the parts of one mistyped value can land in entries without it.
	 *
	 * @return array<string, array{string}>
	 */
	public static function allowlistsThatAreNotQuoted(): array {
		return [
			'no usable entry' => ['admin:s3 cret@editor'],
			'some usable entries' => ['10.0.0.1, admin:s3,cret@editor'],
			'a URL with a secret in its query' => ['http://editor/?admin=s3cret, 10.0.0.1'],
			'the only entry a URL' => ['http://editor/?admin=s3cret'],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('allowlistsThatAreNotQuoted')]
	public function testDoesNotQuoteAnAllowlistThatMayHoldASecret(string $allowlist): void {
		$this->appConfigValues['wopi_allowlist'] = $allowlist;

		$description = (string)$this->check->run()->getDescription();

		$this->assertStringContainsString('…', $description);
		$this->assertStringNotContainsString('admin', $description);
		$this->assertStringNotContainsString('cret', $description);
	}

	/** @return array<string, array{array<string, mixed>}> */
	public static function severalAddresses(): array {
		return [
			'two domains' => [['trusted_domains' => ['localhost', 'nc.example.com', 'cloud.example.com']]],
			'a name and an address' => [['trusted_domains' => [0 => 'nc.example.com', 2 => '10.0.0.5']]],
			'two ports of one host' => [['trusted_domains' => ['nc.example.com', 'nc.example.com:8443']]],
			'a wildcard' => [['trusted_domains' => ['localhost', '*.example.com']]],
			// The host is only overwritten for requests from that proxy.
			'overwritehost for one proxy' => [['trusted_domains' => ['nc.example.com', 'cloud.example.com'], 'overwritehost' => 'nc.example.com', 'overwritecondaddr' => '^10\\.0\\.0\\.1$']],
		];
	}

	/** @param array<string, mixed> $system */
	#[DataProvider('severalAddresses')]
	public function testWarnsWithoutACallbackUrlWhenOneDocumentCanGetSeveralAddresses(array $system): void {
		$this->systemConfig = $system;

		$result = $this->check->run();

		$this->assertSame(SetupResult::WARNING, $result->getSeverity());
		$this->assertSame('Nextcloud has more than one trusted domain, but no callback URL is set. People who open the same document under different domains can\'t edit it together. Set the callback URL in the Nextcloud Office admin settings, or with "occ office:setup --callback-url=<URL>".', (string)$result->getDescription());
	}

	/** @return array<string, array{array<string, mixed>}> */
	public static function oneAddress(): array {
		return [
			'one domain' => [['trusted_domains' => ['nc.example.com']]],
			// Only the server itself opens Nextcloud under these.
			'loopback names beside one domain' => [['trusted_domains' => ['localhost', 'localhost:8080', '127.0.0.1', '::1', '[::1]:8080', 'nc.example.com']]],
			'the same domain twice' => [['trusted_domains' => ['nc.example.com', 'NC.example.com']]],
			'none' => [[]],
			'overwritehost' => [['trusted_domains' => ['nc.example.com', 'cloud.example.com'], 'overwritehost' => 'nc.example.com']],
		];
	}

	/** @param array<string, mixed> $system */
	#[DataProvider('oneAddress')]
	public function testDoesNotWarnWhenEveryoneGetsTheSameAddress(array $system): void {
		$this->systemConfig = $system;

		$this->assertSame(SetupResult::SUCCESS, $this->check->run()->getSeverity());
	}

	public function testACallbackUrlGivesOneAddressUnderAnyNumberOfDomains(): void {
		$this->systemConfig = ['trusted_domains' => ['nc.example.com', 'cloud.example.com']];
		$this->appConfigValues['callback_url'] = 'https://nc.example.com';

		$this->assertSame(SetupResult::SUCCESS, $this->check->run()->getSeverity());
	}

	public function testHasNothingToCheckWithoutAnEditorServer(): void {
		unset($this->appConfigValues['wopi_url']);
		$this->appConfigValues['callback_url'] = 'ftp://x';

		$this->assertSame(SetupResult::SUCCESS, $this->check->run()->getSeverity());
	}
}
