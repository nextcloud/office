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
	/** @var array<string, list<string>> the queries of each measured request, for the evidence file */
	private array $queries = [];

	public static function setUpBeforeClass(): void {
		parent::setUpBeforeClass();
		self::$queryLog = sys_get_temp_dir() . '/office-wopi-cost-' . bin2hex(random_bytes(4)) . '.log';
		Server::get(IConfig::class)->setSystemValues(['query_log_file' => self::$queryLog, 'query_log_file_requestid' => 'yes']);
	}

	public static function tearDownAfterClass(): void {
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
		$this->assertStatus(200, $editor->checkFileInfo(), 'CheckFileInfo');
		$this->assertStatus(200, $editor->lock(), 'LOCK');
		$at10 = $this->measure($editor, '10');

		$this->receiveFolderShares($this->u2, 10, 100);
		$at100 = $this->measure($editor, '100');

		$out = getenv('OFFICE_COST_OUT');
		if (is_string($out) && $out !== '') {
			file_put_contents($out, json_encode(['10' => $at10, '100' => $at100, 'queries' => $this->queries], JSON_PRETTY_PRINT) . "\n");
		}
		// 90 mounts are added, so a query for even one mount in twenty shows. Saving varies by two
		// queries from one save to the next (the version's file cache row is inserted or updated),
		// whatever the mounts.
		foreach ($at10 as $name => $count) {
			$this->assertLessThan(5, abs($at100[$name] - $count), $name . ': ' . $count . ' queries at 10 mounts, ' . $at100[$name] . ' at 100');
		}
	}

	/**
	 * Queries for each endpoint, each measured on its second call so first-request caching doesn't count.
	 *
	 * @return array{CheckFileInfo: int, GetFile: int, PutFile: int}
	 */
	private function measure(WopiSession $editor, string $label): array {
		$calls = [
			'CheckFileInfo' => static fn (): ResponseInterface => $editor->checkFileInfo(),
			'GetFile' => static fn (): ResponseInterface => $editor->getFile(),
			'PutFile' => static fn (): ResponseInterface => $editor->putFile(self::fixture('template.odt')),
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

	private function queriesOf(ResponseInterface $response, string $label): int {
		$requestId = $response->getHeaderLine('X-Request-Id');
		$this->assertNotSame('', $requestId, 'the server names its request');
		clearstatcache();
		$lines = file(self::$queryLog, FILE_IGNORE_NEW_LINES) ?: [];
		$this->queries[$label] = array_values(array_filter($lines, static fn (string $line): bool => str_starts_with($line, $requestId . "\t")));
		$this->assertNotEmpty($this->queries[$label], 'queries logged for request ' . $requestId);
		return count($this->queries[$label]);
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
