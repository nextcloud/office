<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Migration;

use Closure;
use OCA\Office\AppInfo\Application;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\IAppConfig;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * Named windows one request claims at a time (OCA\Office\Db\WindowClaims). The proof-key
 * refresh moves to one, so its app config timestamp goes.
 */
final class Version1005Date20261211000000 extends SimpleMigrationStep {
	public function __construct(
		private IAppConfig $appConfig,
	) {
	}

	#[\Override]
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		$schema = $schemaClosure();

		if ($schema->hasTable('office_claims')) {
			return null;
		}

		$table = $schema->createTable('office_claims');
		$table->addColumn('id', Types::BIGINT, [
			'autoincrement' => true,
			'unsigned' => true,
			'notnull' => true,
		]);
		$table->addColumn('name', Types::STRING, [
			'length' => 64,
			'notnull' => true,
		]);
		// Unix timestamp the claim holds until.
		$table->addColumn('expiry', Types::BIGINT, [
			'unsigned' => true,
			'notnull' => true,
		]);

		$table->setPrimaryKey(['id']);
		$table->addUniqueIndex(['name'], 'office_claims_name_idx');

		return $schema;
	}

	#[\Override]
	public function postSchemaChange(IOutput $output, Closure $schemaClosure, array $options): void {
		$this->appConfig->deleteKey(Application::APP_ID, 'proof_keys_refreshed_at');
	}
}
