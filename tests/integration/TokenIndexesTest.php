<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Tests\Integration;

use OC\DB\Connection;
use OCP\Server;
use PHPUnit\Framework\TestCase;

/**
 * The token table has the indexes the share and user deletes look rows up by, on the real
 * database the migrations ran against.
 */
final class TokenIndexesTest extends TestCase {
	public function testTheTokenTableIsIndexedByShareTokenEditorAndOwner(): void {
		$connection = Server::get(Connection::class);
		// The schema the migrations themselves introspect. listTableIndexes() upper-cases a bare
		// table name on Oracle, where Nextcloud creates tables quoted and lower-case, so it finds none.
		$table = $connection->createSchema()->getTable($connection->getPrefix() . 'office_wopi');
		$columns = [];
		foreach ($table->getIndexes() as $name => $index) {
			// Oracle reports lower-case column names quoted ("share_token"); the others report them bare.
			$columns[$name] = $index->getUnquotedColumns();
		}

		foreach (['share_token', 'editor_uid', 'owner_uid'] as $column) {
			$this->assertContains([$column], $columns, 'an index on ' . $column . '; indexes found: ' . json_encode($columns, JSON_THROW_ON_ERROR));
		}
	}
}
