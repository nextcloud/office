/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { effectScope } from 'vue'
import { afterEach, describe, expect, it, vi } from 'vitest'
import { useEditorMessages } from './useEditorMessages.ts'

const editorUrl = 'https://editor.example:8443/hosting/wopi/word/edit?wopisrc=x'
const editorOrigin = 'https://editor.example:8443'

function message(id: string, values: Record<string, unknown> = {}): string {
	return JSON.stringify({ MessageId: id, SendTime: 1, Values: values })
}

const documentLoaded = message('App_LoadingStatus', { Status: 'Document_Loaded' })

function setup() {
	const hostWindow = new EventTarget()
	const editorWindow = { postMessage: vi.fn() }
	const scope = effectScope()
	const channel = scope.run(() => useEditorMessages({ editorUrl, editorWindow, hostWindow }))!
	const receive = (data: unknown, origin = editorOrigin, source: unknown = editorWindow) => hostWindow.dispatchEvent(
		new MessageEvent('message', { data, origin, source: source as MessageEventSource | null }),
	)
	// What the editor received, as [MessageId, targetOrigin, data was a string]
	const sent = () => editorWindow.postMessage.mock.calls.map(([data, target]) => [
		typeof data === 'string' ? JSON.parse(data).MessageId : data,
		target,
		typeof data === 'string',
	])
	return { hostWindow, editorWindow, scope, channel, receive, sent }
}

describe('useEditorMessages', () => {
	let stop: (() => void) | undefined

	afterEach(() => {
		stop?.()
		stop = undefined
		vi.restoreAllMocks()
	})

	it('raises documentLoaded for a Document_Loaded message from the editor\'s origin', () => {
		const { scope, channel, receive } = setup()
		stop = () => scope.stop()
		const loaded = vi.fn()
		channel.onDocumentLoaded(loaded)

		receive(documentLoaded)

		expect(loaded).toHaveBeenCalledOnce()
	})

	it('raises close for UI_Close from the editor\'s origin', () => {
		const { scope, channel, receive } = setup()
		stop = () => scope.stop()
		const close = vi.fn()
		channel.onClose(close)

		receive(message('UI_Close'))

		expect(close).toHaveBeenCalledOnce()
	})

	it.each([
		['the host page itself', 'https://cloud.example'],
		['the editor host on another port', 'https://editor.example'],
		['the editor host over another scheme', 'http://editor.example:8443'],
		['a sandboxed frame', 'null'],
		['an empty origin', ''],
	])('ignores a message from %s', (_label, origin) => {
		const { scope, channel, receive } = setup()
		stop = () => scope.stop()
		const loaded = vi.fn()
		const close = vi.fn()
		channel.onDocumentLoaded(loaded)
		channel.onClose(close)

		receive(documentLoaded, origin)
		receive(message('UI_Close'), origin)

		expect(loaded).not.toHaveBeenCalled()
		expect(close).not.toHaveBeenCalled()
	})

	it.each([
		['another window', { postMessage: vi.fn() }],
		['no window', null],
	])('ignores a message from the editor\'s origin sent by %s', (_label, source) => {
		const { scope, channel, receive, sent } = setup()
		stop = () => scope.stop()
		const loaded = vi.fn()
		const close = vi.fn()
		channel.onDocumentLoaded(loaded)
		channel.onClose(close)

		receive(documentLoaded, editorOrigin, source)
		receive(message('UI_Close'), editorOrigin, source)

		expect(loaded).not.toHaveBeenCalled()
		expect(close).not.toHaveBeenCalled()
		expect(sent()).toEqual([])
	})

	it('removes its message listener when its scope ends', () => {
		const { hostWindow, scope } = setup()
		const add = vi.spyOn(hostWindow, 'addEventListener')
		const remove = vi.spyOn(hostWindow, 'removeEventListener')

		scope.stop()

		// The listener was added during setup, before the spies; what matters is
		// that a 'message' listener is removed and none is added again.
		expect(remove.mock.calls.map(([type]) => type)).toEqual(['message'])
		expect(add).not.toHaveBeenCalled()
	})

	it('no longer reaches a handler registered outside its scope once the scope ends', () => {
		const { scope, channel, receive } = setup()
		const loaded = vi.fn()
		// Registered outside the scope, so only the removed listener can stop it.
		channel.onDocumentLoaded(loaded)

		scope.stop()
		receive(documentLoaded)

		expect(loaded).not.toHaveBeenCalled()
	})

	describe('the Host_PostmessageReady handshake', () => {
		it('tells the editor the host is ready, as a string to the editor\'s origin, once the document is loaded', () => {
			const { scope, receive, sent } = setup()
			stop = () => scope.stop()

			receive(documentLoaded)

			expect(sent()).toEqual([['Host_PostmessageReady', editorOrigin, true]])
		})

		it('sends it before the page\'s own documentLoaded handlers post anything', () => {
			const { scope, channel, receive, sent } = setup()
			stop = () => scope.stop()
			channel.onDocumentLoaded(() => channel.post('Get_User_State'))

			receive(documentLoaded)

			expect(sent().map(([id]) => id)).toEqual(['Host_PostmessageReady', 'Get_User_State'])
		})

		it('sends it again when a reloaded editor reports its document loaded again', () => {
			const { scope, receive, sent } = setup()
			stop = () => scope.stop()

			receive(documentLoaded)
			receive(documentLoaded)

			expect(sent().map(([id]) => id)).toEqual(['Host_PostmessageReady', 'Host_PostmessageReady'])
		})

		it.each(['Frame_Ready', 'Initialized'])('does not send it for Collabora\'s %s, before the document is loaded', (status) => {
			const { scope, receive, sent } = setup()
			stop = () => scope.stop()

			receive(message('App_LoadingStatus', { Status: status }))

			expect(sent()).toEqual([])
		})

		it('does not send it for a Document_Loaded from another origin', () => {
			const { scope, receive, sent } = setup()
			stop = () => scope.stop()

			receive(documentLoaded, 'https://cloud.example')

			expect(sent()).toEqual([])
		})
	})

	describe('post', () => {
		it('sends nothing before the handshake, as Collabora would ignore it', () => {
			const { scope, channel, sent } = setup()
			stop = () => scope.stop()
			const debug = vi.spyOn(console, 'debug').mockImplementation(() => {})

			channel.post('Get_User_State')

			expect(sent()).toEqual([])
			expect(debug).toHaveBeenCalledWith(expect.any(String), 'Get_User_State')
		})

		it('sends a message as a string to the editor\'s origin after the handshake', () => {
			const { scope, channel, editorWindow, receive } = setup()
			stop = () => scope.stop()
			receive(documentLoaded)

			channel.post('Get_User_State', { a: 1 })

			const [data, target] = editorWindow.postMessage.mock.calls[1]
			expect(target).toBe(editorOrigin)
			expect(JSON.parse(data)).toEqual({ MessageId: 'Get_User_State', SendTime: expect.any(Number), Values: { a: 1 } })
		})

		it('ignores messages while the page has no editor frame window, even one without a source', () => {
			const hostWindow = new EventTarget()
			const scope = effectScope()
			stop = () => scope.stop()
			const channel = scope.run(() => useEditorMessages({ editorUrl, editorWindow: () => null, hostWindow }))!
			const loaded = vi.fn()
			channel.onDocumentLoaded(loaded)

			hostWindow.dispatchEvent(new MessageEvent('message', { data: documentLoaded, origin: editorOrigin, source: null }))

			expect(loaded).not.toHaveBeenCalled()
		})
	})

	describe('messages the page does not handle', () => {
		it('drops them with a debug log naming only the id', () => {
			const { scope, receive } = setup()
			stop = () => scope.stop()
			const debug = vi.spyOn(console, 'debug').mockImplementation(() => {})

			receive(message('UI_Sharing', { wdUserSession: 'session-secret' }))

			expect(debug).toHaveBeenCalledOnce()
			expect(debug.mock.calls[0]).toContain('UI_Sharing')
			expect(JSON.stringify(debug.mock.calls)).not.toContain('session-secret')
		})

		it('logs nothing for a message from another origin', () => {
			const { scope, receive } = setup()
			stop = () => scope.stop()
			const debug = vi.spyOn(console, 'debug').mockImplementation(() => {})

			receive(message('UI_Sharing'), 'https://cloud.example')

			expect(debug).not.toHaveBeenCalled()
		})
	})
})
