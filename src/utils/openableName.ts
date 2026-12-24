/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/**
 * Whether the editor opens a file of this name. The server goes by the extension, so this
 * does too: a type can have extensions that open and others that don't.
 *
 * @param name the file's name, not the last part of its address: for a link to a single
 *             file that is the link's token
 * @param extensions the extensions the editor opens, in lower case
 */
export function hasOpenableExtension(name: string, extensions: string[]): boolean {
	const dot = name.lastIndexOf('.')
	return dot !== -1 && extensions.includes(name.slice(dot + 1).toLowerCase())
}
