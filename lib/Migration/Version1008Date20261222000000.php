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
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/** How often each file opened in office has been written, for the Version editors compare. */
final class Version1008Date20261222000000 extends SimpleMigrationStep {
	#[\Override]
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		$schema = $schemaClosure();
		if ($schema->hasTable('office_write_counts')) {
			return null;
		}

		$table = $schema->createTable('office_write_counts');
		$table->addColumn('file_id', Types::BIGINT, ['notnull' => true]);
		$table->addColumn('writes', Types::BIGINT, ['notnull' => true]);
		$table->setPrimaryKey(['file_id'], 'office_write_counts_pk');

		return $schema;
	}
}
