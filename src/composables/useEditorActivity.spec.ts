/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { effectScope } from 'vue'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { useEditorActivity } from './useEditorActivity.ts'
import { useEditorMessages } from './useEditorMessages.ts'

const editorUrl = 'https://editor.example/hosting/wopi/word/edit?wopisrc=x'
const editorOrigin = 'https://editor.example'

function message(id: string, values: Record<string, unknown> = {}): string {
	return JSON.stringify({ MessageId: id, SendTime: 1, Values: values })
}

const documentLoaded = message('App_LoadingStatus', { Status: 'Document_Loaded' })

function setup(enabled: boolean) {
	const hostWindow = new EventTarget()
	const editorWindow = { postMessage: vi.fn() }
	const items = new Map<string, string>()
	const activityWindow = Object.assign(new EventTarget(), {
		localStorage: {
			getItem: (key: string) => items.get(key) ?? null,
			setItem: (key: string, value: string) => { items.set(key, value) },
		} as Storage,
	})
	const reports: StorageEvent[] = []
	activityWindow.addEventListener('storage', (event) => reports.push(event as StorageEvent))

	const scope = effectScope()
	scope.run(() => {
		const messages = useEditorMessages({ editorUrl, editorWindow, hostWindow })
		useEditorActivity(messages, { enabled, hostWindow: activityWindow })
	})

	const receive = (data: string, origin = editorOrigin) => hostWindow.dispatchEvent(
		new MessageEvent('message', { data, origin, source: editorWindow as unknown as MessageEventSource }),
	)
	const sent = () => editorWindow.postMessage.mock.calls.map(([data]) => JSON.parse(data).MessageId)
	const polls = () => sent().filter((id) => id === 'Get_User_State').length
	return { scope, receive, sent, polls, reports, items }
}

describe('useEditorActivity', () => {
	let stop: (() => void) | undefined

	beforeEach(() => {
		vi.useFakeTimers()
		vi.setSystemTime(1700000000000)
	})

	afterEach(() => {
		stop?.()
		stop = undefined
		vi.useRealTimers()
		vi.restoreAllMocks()
	})

	describe('polling', () => {
		it('asks nothing, and runs no timer, before the editor reports its document loaded', () => {
			const { scope, sent } = setup(true)
			stop = () => scope.stop()

			expect(vi.getTimerCount()).toBe(0)
			vi.advanceTimersByTime(60_000)

			expect(sent()).toEqual([])
		})

		it('asks for the user\'s state every 10 s once the document is loaded, after Host_PostmessageReady', () => {
			const { scope, receive, sent, polls } = setup(true)
			stop = () => scope.stop()
			receive(documentLoaded)

			vi.advanceTimersByTime(9_999)
			expect(polls()).toBe(0)

			vi.advanceTimersByTime(1)
			expect(sent()).toEqual(['Host_PostmessageReady', 'Get_User_State'])

			vi.advanceTimersByTime(10_000)
			expect(polls()).toBe(2)
		})

		it('keeps one poll when the document is reported loaded again', () => {
			const { scope, receive, polls } = setup(true)
			stop = () => scope.stop()
			receive(documentLoaded)
			vi.advanceTimersByTime(5_000)
			receive(documentLoaded)

			vi.advanceTimersByTime(25_000)

			expect(polls()).toBe(3)
		})

		it('does not poll when activity tracking is off', () => {
			const { scope, receive, sent } = setup(false)
			stop = () => scope.stop()
			receive(documentLoaded)

			vi.advanceTimersByTime(60_000)

			expect(sent()).toEqual(['Host_PostmessageReady'])
		})

		it('stops polling when its scope ends', () => {
			const { scope, receive, polls } = setup(true)
			receive(documentLoaded)
			vi.advanceTimersByTime(10_000)
			expect(polls()).toBe(1)

			scope.stop()
			vi.advanceTimersByTime(60_000)

			expect(polls()).toBe(1)
			expect(vi.getTimerCount()).toBe(0)
		})
	})

	describe('answers', () => {
		function loadedAndPolled(enabled = true) {
			const context = setup(enabled)
			stop = () => context.scope.stop()
			context.receive(documentLoaded)
			vi.advanceTimersByTime(10_000)
			return context
		}

		it('reports activity for an answer under 30 s', () => {
			const { receive, reports, items } = loadedAndPolled()

			receive(message('Get_User_State_Resp', { State: 'active', Elapsed: 29.9 }))

			expect(reports).toHaveLength(1)
			expect(reports[0].key).toBe('lastActive')
			expect(JSON.parse(reports[0].newValue!)).toBe(Date.now())
			expect(items.get('lastActive')).toBe(String(Date.now()))
		})

		it.each([30, 30.5, 120])('reports nothing for an answer of %s s', (elapsed) => {
			const { receive, reports, items } = loadedAndPolled()

			receive(message('Get_User_State_Resp', { State: 'idle', Elapsed: elapsed }))

			expect(reports).toHaveLength(0)
			expect(items.has('lastActive')).toBe(false)
		})

		it('reports nothing for an answer from another origin', () => {
			const { receive, reports } = loadedAndPolled()

			receive(message('Get_User_State_Resp', { State: 'active', Elapsed: 1 }), 'https://cloud.example')

			expect(reports).toHaveLength(0)
		})

		it('reports nothing when activity tracking is off', () => {
			const { receive, reports } = loadedAndPolled(false)

			receive(message('Get_User_State_Resp', { State: 'active', Elapsed: 1 }))

			expect(reports).toHaveLength(0)
		})

		it('reports nothing for an answer nobody asked for', () => {
			const { scope, receive, reports } = setup(true)
			stop = () => scope.stop()
			receive(documentLoaded)

			receive(message('Get_User_State_Resp', { State: 'active', Elapsed: 1 }))

			expect(reports).toHaveLength(0)
		})

		it('reports at most once per question', () => {
			const { receive, reports } = loadedAndPolled()

			for (let i = 0; i < 5; i++) {
				receive(message('Get_User_State_Resp', { State: 'active', Elapsed: 1 }))
			}
			expect(reports).toHaveLength(1)

			vi.advanceTimersByTime(10_000)
			receive(message('Get_User_State_Resp', { State: 'active', Elapsed: 1 }))
			expect(reports).toHaveLength(2)
		})

		it('reports nothing once its scope ends', () => {
			const { scope, receive, reports } = loadedAndPolled()
			scope.stop()

			receive(message('Get_User_State_Resp', { State: 'active', Elapsed: 1 }))

			expect(reports).toHaveLength(0)
		})
	})
})
