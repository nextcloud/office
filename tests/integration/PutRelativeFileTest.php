<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Tests\Integration;

use GuzzleHttp\Client;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\PromiseInterface;
use OCA\Office\Db\WopiMapper;
use OCA\Office\Service\WopiTokenIssuer;
use OCP\IConfig;
use OCP\Server;

/**
 * PutRelativeFile (Save As, export, convert) on a real server: the names the copies get, where they go,
 * and the session the answer hands the editor.
 */
final class PutRelativeFileTest extends ScenarioTestCase {
	private const USER = 0;
	private const READ = 1;

	/** @return array<string, mixed> */
	private static function json(\Psr\Http\Message\ResponseInterface $response): array {
		$data = json_decode((string)$response->getBody(), true);
		self::assertIsArray($data);
		return $data;
	}

	public function testSaveAsTwiceUnderOneNameMakesTwoFilesAndLeavesTheDocumentAlone(): void {
		$file = $this->upload($this->u1, 'template.odt', '/report.odt');
		$before = $this->davContent($this->u1, '/report.odt');
		$editor = $this->open($this->u1, $file, EditorProfile::euroOffice());

		$first = $editor->putRelative('first copy', 'Copy.odt');
		$second = $editor->putRelative('second copy', 'Copy.odt');

		$this->assertStatus(200, $first, 'first Save As');
		$this->assertStatus(200, $second, 'second Save As');
		$this->assertSame('Copy.odt', self::json($first)['Name']);
		$this->assertSame('Copy (2).odt', self::json($second)['Name']);
		$this->assertSame('first copy', $this->davContent($this->u1, '/Copy.odt'));
		$this->assertSame('second copy', $this->davContent($this->u1, '/Copy (2).odt'));
		$this->assertSame($before, $this->davContent($this->u1, '/report.odt'));
	}

	/** Beside another Save As of the user's: both put their file into the user's own folder. */
	public function testACopyOfASharedFileWaitsForTheUsersOwnFolder(): void {
		$this->newFolder($this->u1, '/theirs');
		$file = $this->upload($this->u1, 'template.odt', '/theirs/report.odt');
		$this->share($this->u1, ['path' => '/theirs/report.odt', 'shareType' => self::USER, 'shareWith' => $this->u2, 'permissions' => self::READ]);
		$editor = $this->open($this->u2, $file, EditorProfile::euroOffice());

		[$copied] = $this->whileFolderHeld($this->userFolder($this->u2), [static fn (Client $client): PromiseInterface => $editor->through($client)->putRelativeAsync('my copy', 'Copy.odt')], function (): void {
			$this->userFolder($this->u2)->newFile('/Copy.odt', 'put there meanwhile');
		});

		$this->assertStatus(200, $copied, 'Save As');
		$this->assertSame('Copy (2).odt', self::json($copied)['Name']);
		$this->assertSame('put there meanwhile', $this->davContent($this->u2, '/Copy.odt'));
	}

	/** A target that is only an extension, as Euro-Office's convert-and-edit sends. */
	public function testAnExtensionTakesTheDocumentsName(): void {
		$file = $this->upload($this->u1, 'template.odt', '/report.odt');
		$editor = $this->open($this->u1, $file, EditorProfile::euroOffice());

		$response = $editor->putRelative('pdf bytes', '.pdf');

		$this->assertStatus(200, $response, 'export');
		$this->assertSame('report.pdf', self::json($response)['Name']);
		$this->assertNotNull($this->davFileId($this->u1, '/report.pdf'));
	}

	/** A folder shared read-only takes no new files: the copy is the recipient's, in their own folder. */
	public function testACopyFromAReadOnlyFolderGoesToTheEditorsOwnFolder(): void {
		$this->newFolder($this->u1, '/read-only');
		$file = $this->upload($this->u1, 'template.odt', '/read-only/doc.odt');
		$this->share($this->u1, ['path' => '/read-only', 'shareType' => self::USER, 'shareWith' => $this->u2, 'permissions' => self::READ]);
		$editor = $this->open($this->u2, $file, EditorProfile::euroOffice());

		$response = $editor->putRelative('a copy', 'Mine.odt');

		$this->assertStatus(200, $response, 'Save As');
		$this->assertNotNull($this->davFileId($this->u2, '/Mine.odt'), 'in the recipient\'s own folder');
		$this->assertNull($this->davFileId($this->u1, '/read-only/Mine.odt'), 'not in the owner\'s folder');
	}

	/**
	 * The answer's Url opens the copy for the same editor with their rights on it: a read-only
	 * recipient's copy is theirs, so they can edit it. HostEditUrl opens it from Files.
	 */
	public function testTheAnswerOpensTheCopyForTheEditorWithTheirRightsOnIt(): void {
		$file = $this->upload($this->u1, 'template.odt', '/shared.odt');
		$this->share($this->u1, ['path' => '/shared.odt', 'shareType' => self::USER, 'shareWith' => $this->u2, 'permissions' => self::READ]);
		$editor = $this->open($this->u2, $file, EditorProfile::euroOffice());

		$data = self::json($editor->putRelative('a copy', 'Mine.odt'));
		$copy = WopiSession::fromWopiUrl(static::$http, EditorProfile::euroOffice(), (string)$data['Url']);
		$copyId = $this->davFileId($this->u2, '/Mine.odt');

		$this->assertSame($this->wopiFileId((int)$copyId), $copy->fileId());
		$this->assertCheckFileInfo($copy, ['BaseFileName' => 'Mine.odt', 'UserCanWrite' => '1', 'UserCanNotWriteRelative' => '']);
		$this->assertStringEndsWith('/apps/office/open?fileId=' . $copyId, (string)$data['HostEditUrl']);
		$this->assertCheckFileInfo($this->open($this->u2, (int)$copyId, EditorProfile::euroOffice()), ['UserCanWrite' => '1']);
	}

	/**
	 * The editor server may reach Nextcloud by another address than the user's browser (callback_url).
	 * The page that opens the copy, and the copy's own session, are on the address the document was opened from.
	 */
	public function testTheCopyOpensOnTheAddressTheDocumentWasOpenedFrom(): void {
		$file = $this->upload($this->u1, 'template.odt', '/report.odt');
		$issued = Server::get(WopiMapper::class)->generateFileToken(
			fileId: $file->getId(),
			ownerUid: $this->u1,
			editorUid: $this->u1,
			version: '1',
			ceiling: WopiTokenIssuer::ceiling(canWrite: true, hideDownload: false, throughLink: false),
			serverHost: 'https://browser-facing.example/nc/',
		);
		$editor = WopiSession::fromWopiUrl(static::$http, EditorProfile::euroOffice(), $this->wopiFilesUrl($file->getId(), $issued->token()));

		$data = self::json($editor->putRelative('a copy', 'Copy.odt'));
		$copyId = $this->davFileId($this->u1, '/Copy.odt');

		$page = 'https://browser-facing.example/nc/index.php/apps/office/open?fileId=' . $copyId;
		$this->assertSame($page, $data['HostEditUrl']);
		$this->assertSame($page, $data['HostViewUrl']);
		$this->assertStringStartsWith(self::baseUrl() . '/', (string)$data['Url'], 'the editor server keeps its own way in');
		$copy = WopiSession::fromWopiUrl(static::$http, EditorProfile::euroOffice(), (string)$data['Url']);
		$this->assertCheckFileInfo($copy, ['PostMessageOrigin' => 'https://browser-facing.example']);
	}

	public function testAPathInTheTargetIsRefused(): void {
		$file = $this->upload($this->u1, 'template.odt', '/report.odt');
		$editor = $this->open($this->u1, $file, EditorProfile::euroOffice());

		$this->assertStatus(400, $editor->putRelative('escape', '../escape.odt'), 'Save As with a path');
		$this->assertStatus(400, $editor->putRelative('escape', '..'), 'Save As as the parent folder');
		$this->assertNull($this->davFileId($this->u1, '/escape.odt'));
	}

	/** @return array<string, array{string, string}> the target as sent, in UTF-7, and the name the copy gets */
	public static function namesThatAreRepaired(): array {
		return [
			'a control character' => ['Re+AAE-port.odt', 'Report.odt'],
			'an ending Nextcloud keeps for itself' => ['Copy.odt.part', 'Copy.odt'],
			'two such endings' => ['Copy.odt.filepart.part', 'Copy.odt'],
			'too long' => [str_repeat('n', 300) . '.odt', str_repeat('n', 246) . '.odt'],
			'too long in bytes only' => [mb_convert_encoding(str_repeat('日', 100) . '.odt', 'UTF-7', 'UTF-8'), str_repeat('日', 82) . '.odt'],
		];
	}

	/** As the spec: a suggested name that isn't allowed is changed into one that is, never refused. */
	#[\PHPUnit\Framework\Attributes\DataProvider('namesThatAreRepaired')]
	public function testASuggestedNameThatIsNotAllowedIsRepaired(string $target, string $name): void {
		$this->deleteIfExists($this->u1, '/' . $name);
		$file = $this->upload($this->u1, 'template.odt', '/original.odt');
		$editor = $this->open($this->u1, $file, EditorProfile::euroOffice());

		$response = $editor->putRelative('a copy', $target);

		$this->assertStatus(200, $response, 'Save As');
		$this->assertSame($name, self::json($response)['Name']);
		$this->assertSame('a copy', $this->davContent($this->u1, '/' . rawurlencode($name)));
	}

	public function testACharacterTheAdminForbidsIsReplaced(): void {
		$config = Server::get(IConfig::class);
		$before = $config->getSystemValue('forbidden_filename_characters', null);
		$file = $this->upload($this->u1, 'template.odt', '/original.odt');
		$editor = $this->open($this->u1, $file, EditorProfile::euroOffice());
		$config->setSystemValue('forbidden_filename_characters', [':']);
		try {
			self::waitForWebServerConfig();
			$response = $editor->putRelative('a copy', 'Minutes 10:30.odt');
		} finally {
			$before === null ? $config->deleteSystemValue('forbidden_filename_characters') : $config->setSystemValue('forbidden_filename_characters', $before);
			self::waitForWebServerConfig();
		}

		$this->assertStatus(200, $response, 'Save As');
		$this->assertSame('Minutes 10_30.odt', self::json($response)['Name']);
	}

	/** The " (2)" of the next free name can break a rule the wanted name keeps. */
	public function testAFreeNameTheAdminForbidsIsRefused(): void {
		$file = $this->upload($this->u1, 'template.odt', '/original.odt');
		$this->upload($this->u1, 'template.odt', '/taken-by-another.odt');
		$editor = $this->open($this->u1, $file, EditorProfile::euroOffice());
		$config = Server::get(IConfig::class);
		$before = $config->getSystemValue('forbidden_filename_characters', null);
		$config->setSystemValue('forbidden_filename_characters', ['(']);
		try {
			self::waitForWebServerConfig();
			$response = $editor->putRelative('a copy', 'taken-by-another.odt');
		} finally {
			$before === null ? $config->deleteSystemValue('forbidden_filename_characters') : $config->setSystemValue('forbidden_filename_characters', $before);
			self::waitForWebServerConfig();
		}

		$this->assertStatus(400, $response, 'Save As');
	}

	/** Core counts up the last number in brackets before the last period, and never finishes with one this long. */
	public function testANumberTooLongToCountUpGetsOneOfItsOwn(): void {
		$file = $this->upload($this->u1, 'template.odt', '/original.odt');
		foreach (['y (99999999999999999999).(5)', 'y (1.0E+20).(5)'] as $name) {
			$this->userFolder($this->u1)->newFile($name, 'the other file');
		}
		$editor = $this->open($this->u1, $file, EditorProfile::euroOffice());
		$stack = HandlerStack::create();
		$stack->push(static::$editor->signingMiddleware());

		$response = $editor->through(new Client(['base_uri' => self::baseUrl(), 'http_errors' => false, 'timeout' => 20, 'handler' => $stack]))->putRelative('a copy', 'y (99999999999999999999).(5)');

		$this->assertStatus(200, $response, 'Save As');
		$this->assertSame('y (99999999999999999999) (2).(5)', self::json($response)['Name']);
	}

	/** Taking out a control character must not turn a target into a path or nothing, nor a repair change its type. */
	public function testATargetWithoutANameOrItsTypeOnceRepairedIsRefused(): void {
		$file = $this->upload($this->u1, 'template.odt', '/original.odt');
		$editor = $this->open($this->u1, $file, EditorProfile::euroOffice());

		$this->assertStatus(400, $editor->putRelative('escape', '+AAE-..'), 'the parent folder');
		$this->assertStatus(400, $editor->putRelative('escape', '+AAE-'), 'nothing left');
		$this->assertStatus(400, $editor->putRelative('a copy', 'n.' . str_repeat('x', 300)), 'a type that does not fit');
	}

	/** @return array<string, array{string, string, string}> target, document, the copy's name */
	public static function takenNamesAtTheLengthLimit(): array {
		$atLimit = str_repeat('a', 245) . '.docx';
		$oneShort = str_repeat('b', 242) . '.docx';
		return [
			'a taken name at the limit' => [$atLimit, $atLimit, str_repeat('a', 241) . '.docx'],
			'an extension giving a taken name at the limit' => ['.docx', $atLimit, str_repeat('a', 241) . '.docx'],
			'a taken name that " (2)" takes one over' => [$oneShort, $oneShort, str_repeat('b', 241) . '.docx'],
		];
	}

	/** A free name is the requested one plus " (2)": where that passes the 250-byte limit, the name is shortened. */
	#[\PHPUnit\Framework\Attributes\DataProvider('takenNamesAtTheLengthLimit')]
	public function testAFreeNameOverTheLengthLimitIsShortened(string $target, string $document, string $freeName): void {
		$this->deleteIfExists($this->u1, '/' . $freeName);
		$file = $this->upload($this->u1, 'template.odt', '/' . $document);
		$before = $this->davContent($this->u1, '/' . $document);
		$editor = $this->open($this->u1, $file, EditorProfile::euroOffice());

		$response = $editor->putRelative('copy', $target);

		$this->assertStatus(200, $response, 'Save As');
		$this->assertSame($freeName, self::json($response)['Name']);
		$this->assertSame('copy', $this->davContent($this->u1, '/' . $freeName));
		$this->assertSame($before, $this->davContent($this->u1, '/' . $document), 'the document is untouched');
	}
}
