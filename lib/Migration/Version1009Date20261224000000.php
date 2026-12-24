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

/** The Version of the file after the last save under each WOPI lock, for SessionVersions. */
final class Version1009Date20261224000000 extends SimpleMigrationStep {
	#[\Override]
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		$schema = $schemaClosure();
		$table = $schema->getTable('office_wopi_locks');
		if ($table->hasColumn('last_save')) {
			return null;
		}

		// Three numbers of up to 20 characters and two hyphens (FileVersion).
		$table->addColumn('last_save', Types::STRING, ['notnull' => false, 'length' => 64]);

		return $schema;
	}
}
