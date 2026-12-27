/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { describe, expect, it } from 'vitest'
import { withMode, withoutEditMode } from './openingMode.ts'

const share = 'https://nc.example/sub/index.php/apps/office/open/share/aBc123?fileId=82&guestName=Ada+L&path=%2Fa+b'

describe('withMode', () => {
	it('adds the answer and keeps the rest of the address', () => {
		expect(withMode('https://nc.example/apps/office/open?fileId=82#frag', 'view'))
			.toBe('https://nc.example/apps/office/open?fileId=82&mode=view#frag')
	})

	it('replaces an answer that is already there', () => {
		expect(withMode('https://nc.example/apps/office/open?mode=other&fileId=82', 'edit'))
			.toBe('https://nc.example/apps/office/open?mode=edit&fileId=82')
	})
})

describe('withoutEditMode', () => {
	it('takes only mode=edit out: share token, parameters and hash stay', () => {
		const result = new URL(withoutEditMode(`${share}&mode=edit#page=2`))

		expect(result.pathname).toBe('/sub/index.php/apps/office/open/share/aBc123')
		expect([...result.searchParams]).toEqual([['fileId', '82'], ['guestName', 'Ada L'], ['path', '/a b']])
		expect(result.hash).toBe('#page=2')
	})

	// The server reads the last of a repeated parameter
	it('takes an edit answer out wherever it is repeated', () => {
		expect(withoutEditMode('https://nc.example/apps/office/open?fileId=82&mode=view&mode=edit'))
			.toBe('https://nc.example/apps/office/open?fileId=82')
	})

	it.each([
		`${share}&mode=view`,
		`${share}#mode=edit`,
		share,
	])('leaves %s exactly as it is', (href) => {
		expect(withoutEditMode(href)).toBe(href)
	})
})
