<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Tests\Integration;

use GuzzleHttp\Client;
use GuzzleHttp\Promise\PromiseInterface;
use OCA\Office\Db\WopiLockMapper;
use OCA\Office\Service\SaveLock;
use OCP\Server;
use PHPUnit\Framework\Attributes\DataProvider;

/** What another editor's LOCK gets over HTTP while office saves an empty file under a lock of its own. */
final class LockDuringSaveTest extends ScenarioTestCase {
	/** With the ID, an editor could save or unlock as if the lock were its own. */
	public function testNoAnswerNamesOfficesLock(): void {
		$file = $this->userFolder($this->u1)->newFile('/empty.odt', '')->getId();
		$editor = $this->open($this->u1, $file, EditorProfile::euroOffice());
		$this->assertNotNull(Server::get(SaveLock::class)->take($file));

		foreach (['GET_LOCK' => [200, $editor->getLock()], 'UNLOCK' => [409, $editor->unlockWith('another-lock')]] as $operation => [$status, $response]) {
			$this->assertStatus($status, $response, $operation);
			$this->assertSame([''], $response->getHeader('X-WOPI-Lock'), $operation);
		}
	}

	/** @return array<string, array{?array<string, int>, int}> what becomes of the share during the wait (null: removed), and the answer */
	public static function changesOfTheShare(): array {
		return [
			'none' => [['permissions' => 19], 200],
			'made read-only' => [['permissions' => 1], 403],
			'removed' => [null, 404],
		];
	}

	/** @param ?array<string, int> $change */
	#[DataProvider('changesOfTheShare')]
	public function testALockThatWaitedGoesByTheAccessTheEditorHasAfterwards(?array $change, int $status): void {
		$file = $this->userFolder($this->u1)->newFile('/empty.odt', '')->getId();
		$share = $this->share($this->u1, ['path' => '/empty.odt', 'shareType' => 0, 'shareWith' => $this->u2, 'permissions' => 19]);
		$editor = $this->open($this->u2, $file, EditorProfile::euroOffice());
		$saves = Server::get(SaveLock::class);
		$save = $saves->take($file);
		$this->assertNotNull($save);

		[$lock] = $this->sendUntilTheyWait([static fn (Client $client): PromiseInterface => $editor->through($client)->lockAsync()], 1);
		$change === null ? $this->unshare($this->u1, $share['id']) : $this->updateShare($this->u1, $share['id'], $change);
		$saves->release($file, $save);

		$this->assertStatus($status, $lock->wait(), 'LOCK');
		$held = Server::get(WopiLockMapper::class)->findByFileId($file);
		$this->assertSame($status === 200, $held !== null && !$held->isExpired(), 'a session that lost its access keeps nobody else out');
	}

	/** Two sessions of a document may use the same lock ID: the lock is then as much the other one's. */
	public function testARefusedLockLeavesTheLockOfASessionWithTheSameId(): void {
		$file = $this->userFolder($this->u1)->newFile('/empty.odt', '')->getId();
		$share = $this->share($this->u1, ['path' => '/empty.odt', 'shareType' => 0, 'shareWith' => $this->u2, 'permissions' => 19]);
		$editor = $this->open($this->u2, $file, EditorProfile::euroOffice());
		$saves = Server::get(SaveLock::class);
		$locks = Server::get(WopiLockMapper::class);
		$save = $saves->take($file);
		$this->assertNotNull($save);

		$waiting = $editor;
		[$lock] = $this->sendUntilTheyWait([static function (Client $client) use ($editor, &$waiting): PromiseInterface {
			$waiting = $editor->through($client);
			return $waiting->lockAsync();
		}], 1);
		$this->unshare($this->u1, $share['id']);
		$saves->release($file, $save);
		$this->assertNotNull($waiting->lockId());
		$this->assertNull($locks->lock($file, $waiting->lockId()), 'the other session has the lock');

		$this->assertStatus(404, $lock->wait(), 'LOCK');
		$this->assertFalse($locks->findByFileId($file)?->isExpired() ?? true, 'the other session still has it');
	}
}
