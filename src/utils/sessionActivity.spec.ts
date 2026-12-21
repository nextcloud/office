/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { describe, expect, it, vi } from 'vitest'
import { needsEditorActivity, reportActivity } from './sessionActivity.ts'

function fakeWindow(storage: Partial<Storage> = {}) {
	const target = new EventTarget()
	const events: StorageEvent[] = []
	target.addEventListener('storage', (event) => events.push(event as StorageEvent))
	const items = new Map<string, string>()
	const localStorage = {
		getItem: (key: string) => items.get(key) ?? null,
		setItem: (key: string, value: string) => { items.set(key, value) },
		...storage,
	} as Storage
	return { hostWindow: Object.assign(target, { localStorage }), events, items }
}

describe('needsEditorActivity', () => {
	it.each([
		[true, true],
		// occ config:system:set without --type stores a string, and core treats any truthy value as on
		['true', true],
		[1, true],
		[false, false],
		[undefined, false],
		[null, false],
		['', false],
	])('for a logged-in user with auto_logout %o is %s', (autoLogout, expected) => {
		expect(needsEditorActivity({ loggedIn: true, autoLogout })).toBe(expected)
	})

	it('is false without a logged-in user, whatever auto_logout is', () => {
		expect(needsEditorActivity({ loggedIn: false, autoLogout: true })).toBe(false)
	})

	it('is false when the page says nothing about the session', () => {
		expect(needsEditorActivity({})).toBe(false)
	})
})

describe('reportActivity', () => {
	it('stores lastActive as a number core can JSON-parse and dispatches a storage event for it', () => {
		const { hostWindow, events, items } = fakeWindow()
		items.set('lastActive', '1000')

		reportActivity(hostWindow, 1700000000123)

		expect(items.get('lastActive')).toBe('1700000000123')
		expect(events).toHaveLength(1)
		expect(events[0].key).toBe('lastActive')
		expect(events[0].oldValue).toBe('1000')
		// core's session heartbeat reads the activity time as JSON.parse(event.newValue)
		expect(JSON.parse(events[0].newValue!)).toBe(1700000000123)
	})

	it('still dispatches the storage event when local storage refuses the write', () => {
		const { hostWindow, events } = fakeWindow({ setItem: vi.fn(() => { throw new DOMException('quota', 'QuotaExceededError') }) })

		expect(() => reportActivity(hostWindow, 42)).not.toThrow()

		expect(events).toHaveLength(1)
		expect(events[0].newValue).toBe('42')
	})

	it('still dispatches the storage event when local storage can\'t be reached at all', () => {
		const target = new EventTarget()
		const events: Event[] = []
		target.addEventListener('storage', (event) => events.push(event))
		const hostWindow = Object.defineProperty(target, 'localStorage', { get: () => { throw new DOMException('denied', 'SecurityError') } }) as unknown as Window

		expect(() => reportActivity(hostWindow, 42)).not.toThrow()

		expect(events).toHaveLength(1)
	})
})
