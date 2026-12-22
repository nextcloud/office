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
}
