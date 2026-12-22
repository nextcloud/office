<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Tests\Integration;

use OCA\Office\Db\WopiMapper;
use OCA\Office\Service\WopiTokenIssuer;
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

		$this->assertSame((string)$copyId, $copy->fileId());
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

	/** @return array<string, array{string, string, string}> target, document, the name " (2)" would give */
	public static function freeNamesOverTheLengthLimit(): array {
		$atLimit = str_repeat('a', 245) . '.docx';
		$oneShort = str_repeat('b', 242) . '.docx';
		return [
			'a taken name at the limit' => [$atLimit, $atLimit, str_repeat('a', 245) . ' (2).docx'],
			'an extension giving a taken name at the limit' => ['.docx', $atLimit, str_repeat('a', 245) . ' (2).docx'],
			'a taken name that " (2)" takes one over' => [$oneShort, $oneShort, str_repeat('b', 242) . ' (2).docx'],
		];
	}

	/** A free name is the requested one plus " (2)": past the 250-byte limit, the target is refused and nothing is created. */
	#[\PHPUnit\Framework\Attributes\DataProvider('freeNamesOverTheLengthLimit')]
	public function testAFreeNameOverTheLengthLimitIsRefused(string $target, string $document, string $freeName): void {
		$file = $this->upload($this->u1, 'template.odt', '/' . $document);
		$editor = $this->open($this->u1, $file, EditorProfile::euroOffice());

		$this->assertStatus(400, $editor->putRelative('copy', $target), 'Save As');
		$this->assertNull($this->davFileId($this->u1, '/' . $freeName));
	}
}
