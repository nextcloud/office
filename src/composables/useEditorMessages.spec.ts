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
	const scope = effectScope()
	const channel = scope.run(() => useEditorMessages({ editorUrl, hostWindow }))!
	const receive = (data: unknown, origin = editorOrigin) => hostWindow.dispatchEvent(new MessageEvent('message', { data, origin }))
	return { hostWindow, scope, channel, receive }
}

describe('useEditorMessages', () => {
	let stop: (() => void) | undefined

	afterEach(() => {
		stop?.()
		stop = undefined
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
})
