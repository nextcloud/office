/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/**
 * The `mode` parameter of the address that opens a file: the answer to the
 * page asking how to open a file that saving can damage.
 */
export type OpeningMode = 'view' | 'edit'

/**
 * The same address with the answer in it.
 *
 * @param href the address that was asked about
 * @param mode how to open the file
 */
export function withMode(href: string, mode: OpeningMode): string {
	const url = new URL(href)
	url.searchParams.set('mode', mode)
	return url.toString()
}

/**
 * The same address without an answer to edit, so that reloading it or passing
 * it on asks again. An answer to open read-only stays, as it only takes rights
 * away.
 *
 * @param href the address the file was opened with
 */
export function withoutEditMode(href: string): string {
	const url = new URL(href)
	if (!url.searchParams.getAll('mode').includes('edit')) {
		return href
	}
	url.searchParams.delete('mode')
	return url.toString()
}
