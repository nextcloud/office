<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Exception;

/**
 * An editor setting refused before anything was saved. The message names the setting and is
 * shown to the admin.
 */
final class InvalidEditorSettingException extends \Exception {
}
