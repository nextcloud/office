<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\IDBConnection;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;
use Override;

/**
 * Store WOPI access tokens hashed, with what each session may do as an allow-list.
 *
 * Every open session and lock is ended: their tokens are stored in plain text and can't be
 * carried over without keeping them. Open editors get one 401 and reopen the file.
 */
final class Version1007Date20261220000000 extends SimpleMigrationStep {
	public function __construct(
		private IDBConnection $db,
	) {
	}

	#[Override]
	public function preSchemaChange(IOutput $output, Closure $schemaClosure, array $options): void {
		$schema = $schemaClosure();
		foreach (['office_wopi_locks', 'office_wopi'] as $table) {
			if ($schema->hasTable($table)) {
				$this->db->getQueryBuilder()->delete($table)->executeStatement();
			}
		}
	}

	#[Override]
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		$schema = $schemaClosure();
		if (!$schema->hasTable('office_wopi')) {
			return null;
		}
		$table = $schema->getTable('office_wopi');
		if ($table->hasColumn('token_hash')) {
			return null;
		}

		if ($table->hasIndex('office_wopi_token_idx')) {
			$table->dropIndex('office_wopi_token_idx');
		}
		foreach (['token', 'canwrite', 'hide_download'] as $column) {
			if ($table->hasColumn($column)) {
				$table->dropColumn($column);
			}
		}

		// NOT NULL without a default only because preSchemaChange emptied the table.
		// Lowercase hex SHA-256 of the access token; the token itself is never stored.
		$table->addColumn('token_hash', Types::STRING, [
			'notnull' => true,
			'length' => 64,
		]);
		// 'user' or 'link'. Nullable because Oracle stores '' as NULL; the app refuses a null.
		$table->addColumn('principal', Types::STRING, [
			'notnull' => false,
			'length' => 16,
		]);
		// The rights the session was issued with, comma-separated WopiRight names: an allow-list.
		$table->addColumn('rights_ceiling', Types::STRING, [
			'notnull' => false,
			'length' => 255,
		]);
		$table->addColumn('connection_id', Types::STRING, [
			'notnull' => true,
			'length' => 64,
			'default' => 'default',
		]);
		// SHA-256 of a share link's stored password hash when the session was opened.
		$table->addColumn('link_password_fp', Types::STRING, [
			'notnull' => false,
			'length' => 64,
		]);
		$table->addUniqueIndex(['token_hash'], 'office_wopi_token_hash_idx');

		return $schema;
	}
}
