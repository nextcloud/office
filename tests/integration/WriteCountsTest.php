<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * Counting writes happens inside other people's uploads: it costs one query, and it never fails
 * them or spoils a transaction of theirs. On the real database.
 */

namespace OCA\Office\Tests\Integration;

use OCA\Office\BackgroundJob\ForgetRemovedFilesJob;
use OCA\Office\Db\WriteCounts;
use OCA\Office\Listener\FileWrittenListener;
use OCA\Office\Service\LogThrottle;
use OCP\BackgroundJob\IJobList;
use OCP\DB\Exception;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Files\Events\Node\NodeWrittenEvent;
use OCP\ICacheFactory;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\Server;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\LoggerInterface;

final class WriteCountsTest extends ScenarioTestCase {
	use ConnectionInterleaving;

	protected function tearDown(): void {
		$this->closeConnections();
		parent::tearDown();
	}

	public function testOnlyAFileOpenedInOfficeIsCounted(): void {
		$never = $this->upload($this->u1, 'template.odt', '/never-opened.odt');
		$this->put('/never-opened.odt');
		$this->assertFalse($this->hasRow($never->getId()));

		$opened = $this->upload($this->u1, 'template.odt', '/opened.odt');
		$before = $this->counts()->of($opened->getId());
		$this->put('/opened.odt');
		$this->assertSame($before + 1, $this->counts()->of($opened->getId()));
	}

	public function testAWriteIsCountedEvenWhenAnotherAppsListenerFails(): void {
		$file = $this->upload($this->u1, 'template.odt', '/failing-listener.odt');
		$count = $this->counts()->of($file->getId());
		$failing = static fn () => throw new \RuntimeException('another app failed');
		$dispatcher = Server::get(IEventDispatcher::class);
		// Ahead of a listener with the default priority, like that of an app loaded before office.
		$dispatcher->addListener(NodeWrittenEvent::class, $failing, 1);
		try {
			$dispatcher->dispatchTyped(new NodeWrittenEvent($file));
			$this->fail('the other listener did not run');
		} catch (\RuntimeException $e) {
			$this->assertSame('another app failed', $e->getMessage());
		} finally {
			$dispatcher->removeListener(NodeWrittenEvent::class, $failing);
		}

		$this->assertSame($count + 1, $this->counts()->of($file->getId()));
	}

	/** Otherwise a Version given out before could come round again for other content. */
	public function testACountThatIsLostStartsAtAnotherNumber(): void {
		$before = $this->counts()->of(2_000_000_005);
		$this->counts()->forget([2_000_000_005]);
		try {
			$this->assertNotSame($before, $this->counts()->of(2_000_000_005));
		} finally {
			$this->counts()->forget([2_000_000_005]);
		}
	}

	/** Two requests ask about a new file at once: whichever row is stored, both answer the same number. */
	public function testTwoRequestsStartingACountAgreeOnIt(): void {
		$second = null;
		$first = new WriteCounts($this->appConnectionThen(function () use (&$second): void {
			$second = (new WriteCounts($this->newConnection()))->of(2_000_000_001);
		}, 1));
		try {
			$this->assertSame($first->of(2_000_000_001), $second);
		} finally {
			$this->counts()->forget([2_000_000_001]);
		}
	}

	/** What a failed statement would do to the upload's own transaction, above all on PostgreSQL. */
	public function testAFailureLeavesTheUploadsOwnTransactionUsable(): void {
		$file = $this->upload($this->u1, 'template.odt', '/in-a-transaction.odt');
		$db = Server::get(IDBConnection::class);
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('error');
		// Oracle, MySQL, PostgreSQL and SQLite all refuse a table that isn't there.
		$broken = new FileWrittenListener(new WriteCounts($db, 'office_no_such_table'), $logger, $this->unthrottled());

		$db->beginTransaction();
		$this->counts()->of(2_000_000_002);
		$broken->handle(new NodeWrittenEvent($file));
		$this->counts()->of(2_000_000_003);
		$this->assertTrue($db->inTransaction());
		$db->commit();

		$this->assertTrue($this->hasRow(2_000_000_002), 'written before the failure');
		$this->assertTrue($this->hasRow(2_000_000_003), 'written after the failure');
		$this->counts()->forget([2_000_000_002, 2_000_000_003]);
	}

	/** @return array<string, array{string}> */
	public static function tables(): array {
		return ['counted' => ['office_write_counts'], 'failed' => ['office_no_such_table']];
	}

	/** On PostgreSQL they would pile up, each with a lock, in a transaction that writes many files. */
	#[DataProvider('tables')]
	public function testNoSavepointIsLeftInTheUploadsOwnTransaction(string $table): void {
		$db = Server::get(IDBConnection::class);
		if ($db->getDatabaseProvider() === IDBConnection::PLATFORM_ORACLE) {
			$this->markTestSkipped('Oracle has no RELEASE; it replaces a savepoint of the same name');
		}

		$db->beginTransaction();
		try {
			try {
				(new WriteCounts($db, $table))->increase(2_000_000_006);
				$this->assertSame('office_write_counts', $table, 'the write was counted');
			} catch (Exception) {
				$this->assertSame('office_no_such_table', $table, 'the count failed');
			}
			$this->assertSame(1, (int)$db->executeQuery('SELECT 1')->fetchOne(), 'the transaction still works');

			$this->expectException(Exception::class);
			$db->executeStatement('ROLLBACK TO SAVEPOINT office_write_count');
		} finally {
			$db->rollBack();
		}
	}

	/** PostgreSQL then refuses every further statement, the count's savepoint included. */
	public function testAWriteInATransactionThatHasAlreadyFailedLeavesTheRollbackToItsOwner(): void {
		$file = $this->upload($this->u1, 'template.odt', '/in-a-failed-transaction.odt');
		$count = $this->counts()->of($file->getId());
		$db = Server::get(IDBConnection::class);

		$db->beginTransaction();
		try {
			$db->executeStatement('UPDATE office_no_such_table SET writes = 1');
			$this->fail('the table exists');
		} catch (Exception) {
			// Swallowed, as another app might.
		}
		(new FileWrittenListener($this->counts(), $this->createMock(LoggerInterface::class), $this->unthrottled()))->handle(new NodeWrittenEvent($file));
		$db->rollBack();

		$this->assertFalse($db->inTransaction());
		$this->assertSame($count, $this->counts()->of($file->getId()), 'rolled back, and the connection still works');
	}

	public function testAWriteToAFileNeverOpenedInOfficeCostsOneQuery(): void {
		$this->upload($this->u1, 'template.odt', '/cost.odt');
		$log = sys_get_temp_dir() . '/office-write-counts-' . bin2hex(random_bytes(4)) . '.log';
		$config = Server::get(IConfig::class);
		$config->setSystemValues(['query_log_file' => $log, 'query_log_file_requestid' => 'yes']);
		try {
			static::waitForWebServerConfig();
			// A user's first request also sets up their account, files included.
			$this->put('/cost.odt');
			$response = $this->put('/cost.odt');
			$queries = array_filter(file($log, FILE_IGNORE_NEW_LINES) ?: [], static fn (string $line): bool => str_starts_with($line, $response->getHeaderLine('X-Request-Id') . "\t"));
		} finally {
			$config->deleteSystemValue('query_log_file');
			$config->deleteSystemValue('query_log_file_requestid');
			@unlink($log);
		}
		$this->assertNotEmpty($queries);
		$ours = array_values(array_filter($queries, static fn (string $line): bool => str_contains($line, 'office_')));
		$this->assertCount(1, $ours, 'office adds one query to an upload');
		$this->assertStringContainsString('office_write_counts', $ours[0]);
	}

	public function testTheJobIsRegistered(): void {
		$this->assertTrue(Server::get(IJobList::class)->has(ForgetRemovedFilesJob::class, null));
	}

	public function testTheJobForgetsRemovedFilesAndKeepsTheRest(): void {
		$kept = $this->upload($this->u1, 'template.odt', '/kept.odt')->getId();
		$count = $this->counts()->of($kept);
		$this->counts()->of(2_000_000_004);

		$job = Server::get(ForgetRemovedFilesJob::class);
		(new \ReflectionMethod($job, 'run'))->invoke($job, null);

		$this->assertSame($count, $this->counts()->of($kept));
		$this->assertFalse($this->hasRow(2_000_000_004));
	}

	/** Over WebDAV: the server reports writes made in a web request, not those of this process. */
	private function put(string $path): ResponseInterface {
		$response = static::$http->put('/remote.php/dav/files/' . $this->u1 . $path, ['auth' => [$this->u1, self::PASSWORD], 'body' => bin2hex(random_bytes(4))]);
		$this->assertStatus(204, $response, 'PUT ' . $path);
		return $response;
	}

	private function unthrottled(): LogThrottle {
		return new LogThrottle($this->createMock(ICacheFactory::class));
	}

	private function counts(): WriteCounts {
		return Server::get(WriteCounts::class);
	}

	private function hasRow(int $fileId): bool {
		return in_array($fileId, $this->counts()->fileIdsAfter($fileId - 1, 1), true);
	}
}
