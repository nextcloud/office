<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * Working out rights on every request must not cost a query per mount: the editor's requests run
 * about as many queries with 100 shares received as with 10. Counted from the server's own query
 * log, by request id.
 */

namespace OCA\Office\Tests\Integration;

use OCP\Constants;
use OCP\IConfig;
use OCP\Server;
use OCP\Share\IManager as IShareManager;
use OCP\Share\IShare;
use Psr\Http\Message\ResponseInterface;

final class WopiCostTest extends ScenarioTestCase {
	private static string $queryLog = '';
	/** @var array<string, mixed> counts and queries of each measured request, for the evidence file */
	private static array $evidence = [];

	public static function setUpBeforeClass(): void {
		parent::setUpBeforeClass();
		self::$queryLog = sys_get_temp_dir() . '/office-wopi-cost-' . bin2hex(random_bytes(4)) . '.log';
		Server::get(IConfig::class)->setSystemValues(['query_log_file' => self::$queryLog, 'query_log_file_requestid' => 'yes']);
	}

	public static function tearDownAfterClass(): void {
		$out = getenv('OFFICE_COST_OUT');
		if (is_string($out) && $out !== '') {
			file_put_contents($out, json_encode(self::$evidence, JSON_PRETTY_PRINT) . "\n");
		}
		$config = Server::get(IConfig::class);
		$config->deleteSystemValue('query_log_file');
		$config->deleteSystemValue('query_log_file_requestid');
		@unlink(self::$queryLog);
		parent::tearDownAfterClass();
	}

	public function testTheEditorsRequestsDoNotCostAQueryPerMount(): void {
		$file = $this->upload($this->u1, 'template.odt', '/cost.odt');
		$this->share($this->u1, ['path' => '/cost.odt', 'shareType' => 0, 'shareWith' => $this->u2, 'permissions' => 19]);
		$this->receiveFolderShares($this->u2, 0, 10);
		$editor = $this->open($this->u2, $file, EditorProfile::euroOffice());

		$this->assertNoCostPerMount('user', $editor, $this->u2);
	}

	/** A file inside a shared folder isn't its mount's root, so working out Rename reads its folder too. */
	public function testAnEditorInASharedFolderDoesNotCostAQueryPerMount(): void {
		$this->newFolder($this->u1, '/cost-folder');
		$file = $this->upload($this->u1, 'template.odt', '/cost-folder/cost.odt');
		$this->share($this->u1, ['path' => '/cost-folder', 'shareType' => 0, 'shareWith' => $this->u2, 'permissions' => 31]);
		$this->receiveFolderShares($this->u2, 0, 10);
		$editor = $this->open($this->u2, $file, EditorProfile::euroOffice());
		// Rename is worked out through the folder, not refused at the mount root.
		$this->assertCheckFileInfo($editor, ['UserCanWrite' => '1', 'UserCanRename' => '1']);

		$this->assertNoCostPerMount('user in a shared folder', $editor, $this->u2);
	}

	/** A link session reaches the file through the sharer's files: the sharer's mounts are the ones that count. */
	public function testALinkSessionsRequestsDoNotCostAQueryPerMount(): void {
		$this->upload($this->u1, 'template.odt', '/cost-link.odt');
		$link = $this->share($this->u1, ['path' => '/cost-link.odt', 'shareType' => 3, 'permissions' => 3]);
		$this->receiveFolderShares($this->u1, 0, 10);
		$editor = $this->openShare((string)$link['token'], EditorProfile::euroOffice());

		$this->assertNoCostPerMount('link', $editor, $this->u1);
	}

	/**
	 * Measure at 10 mounts of $mountsOf, give them 90 more, measure again. The counts are the same at
	 * 10 and 100 mounts, save for at most two queries of slack for whatever else a CI server runs; a
	 * query per mount adds about 90.
	 */
	private function assertNoCostPerMount(string $scenario, WopiSession $editor, string $mountsOf): void {
		$this->assertStatus(200, $editor->checkFileInfo(), 'CheckFileInfo');
		$this->assertStatus(200, $editor->lock(), 'LOCK');
		$at10 = $this->measure($editor, $scenario . ' 10');
		$this->receiveFolderShares($mountsOf, 10, 100);
		$at100 = $this->measure($editor, $scenario . ' 100');
		self::$evidence[$scenario] = ['10' => $at10, '100' => $at100];

		foreach ($at10 as $name => $count) {
			$this->assertLessThanOrEqual(2, abs($at100[$name] - $count), $scenario . ' ' . $name . ': ' . $count . ' queries at 10 mounts, ' . $at100[$name] . ' at 100');
		}
	}

	/**
	 * Queries for each endpoint, each measured on its second call so first-request caching doesn't count.
	 *
	 * @return array<string, int>
	 */
	private function measure(WopiSession $editor, string $label): array {
		$calls = [
			'CheckFileInfo' => static fn (): ResponseInterface => $editor->checkFileInfo(),
			'GetFile' => static fn (): ResponseInterface => $editor->getFile(),
			// The second one replaces the session's own last save, which needs no version.
			'PutFile' => static fn (): ResponseInterface => self::saveInANewSecond($editor),
			// Always keeps what it replaces as a version.
			'PutFile on closing' => static fn (): ResponseInterface => self::saveInANewSecond($editor, SaveKind::Closing),
		];
		$counts = [];
		foreach ($calls as $name => $call) {
			$this->assertStatus(200, $call(), $name . ', warm-up');
			$response = $call();
			$this->assertStatus(200, $response, $name);
			$counts[$name] = $this->queriesOf($response, $label . ' ' . $name);
		}
		return $counts;
	}

	/**
	 * A version is named after the mtime of its content, in seconds. In a new second each time it is always
	 * a new file cache row, never an update of one stored a moment before, so it costs the same every time.
	 */
	private static function saveInANewSecond(WopiSession $editor, SaveKind $kind = SaveKind::Timed): ResponseInterface {
		time_sleep_until(floor(microtime(true)) + 1.1);
		return $editor->putFile(self::fixture('template.odt'), kind: $kind);
	}

	private function queriesOf(ResponseInterface $response, string $label): int {
		$requestId = $response->getHeaderLine('X-Request-Id');
		$this->assertNotSame('', $requestId, 'the server names its request');
		clearstatcache();
		$lines = file(self::$queryLog, FILE_IGNORE_NEW_LINES) ?: [];
		$queries = array_values(array_filter($lines, static fn (string $line): bool => str_starts_with($line, $requestId . "\t")));
		$this->assertNotEmpty($queries, 'queries logged for request ' . $requestId);
		self::$evidence['queries'][$label] = $queries;
		return count($queries);
	}

	/** Folders of u3's, shared with $uid: each is one more mount in $uid's files. */
	private function receiveFolderShares(string $uid, int $from, int $to): void {
		$shareManager = Server::get(IShareManager::class);
		$folder = $this->userFolder($this->u3);
		for ($n = $from; $n < $to; $n++) {
			$share = $shareManager->newShare();
			$share->setNode($folder->newFolder('mount-' . $n))
				->setShareType(IShare::TYPE_USER)
				->setSharedWith($uid)
				->setSharedBy($this->u3)
				->setPermissions(Constants::PERMISSION_READ);
			$shareManager->createShare($share);
		}
	}
}
