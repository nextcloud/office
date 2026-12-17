<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * Deleting a share link drops its tokens by share_token, and deleting a user drops theirs by
 * editor_uid or owner_uid. Both run inside the delete request; without these indexes each is a
 * full scan of the token table.
 */
final class Version1006Date20261217000000 extends SimpleMigrationStep {
	private const array INDEXES = [
		'office_wopi_share_token_idx' => 'share_token',
		'office_wopi_editor_uid_idx' => 'editor_uid',
		'office_wopi_owner_uid_idx' => 'owner_uid',
	];

	#[\Override]
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		$schema = $schemaClosure();

		if (!$schema->hasTable('office_wopi')) {
			return null;
		}

		$table = $schema->getTable('office_wopi');
		$changed = false;
		foreach (self::INDEXES as $name => $column) {
			if (!$table->hasIndex($name)) {
				$table->addIndex([$column], $name);
				$changed = true;
			}
		}

		return $changed ? $schema : null;
	}
}
