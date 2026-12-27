<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Service;

/**
 * Whether opening a file asks first, because saving it in the editor can damage it, and what the
 * answer means for the session.
 */
final class EditWarning {
	/**
	 * Types that one save in an editor server can strip of content, such as macros, or turn into
	 * another type. Lower case.
	 */
	private const DAMAGED_BY_SAVING = ['dbf', 'dotm', 'epub', 'fb2', 'html', 'potm', 'ppsm', 'slk', 'xlsb', 'xltm'];

	/** The answers the warning page puts in the address: to leave the file as it is, or to edit it. */
	private const READ_ONLY = 'view';
	private const EDIT = 'edit';

	/** The answer only ever removes the right to write; it never adds one. */
	public static function asksForReadOnly(?string $mode): bool {
		return $mode === self::READ_ONLY;
	}

	/**
	 * @param array<string, string> $urlsrcs discovery's urlsrc by action, for the file's extension
	 * @param bool $mayWrite whether the session about to be issued could write
	 * @param ?string $mode the answer given, or null; anything but the two answers counts as none
	 */
	public static function isDue(string $extension, array $urlsrcs, bool $mayWrite, ?string $mode): bool {
		return $mayWrite
			&& $mode !== self::READ_ONLY
			&& $mode !== self::EDIT
			&& in_array(strtolower($extension), self::DAMAGED_BY_SAVING, true)
			&& EditorActionChooser::edits($urlsrcs);
	}
}
