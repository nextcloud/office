/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { createEventHook, useEventListener } from '@vueuse/core'
import { toValue } from 'vue'
import type { MaybeRefOrGetter } from 'vue'
import { hostMessage, parseEditorMessage } from '../utils/editorMessages.ts'

export interface UseEditorMessagesOptions {
	/** The URL the editor page loads; only its origin may send messages. */
	editorUrl: string
	/**
	 * The editor's window, the iframe's `contentWindow`: the page's messages go
	 * there, and only messages it sent are read.
	 */
	editorWindow: MaybeRefOrGetter<Pick<Window, 'postMessage'> | null | undefined>
	/** The window the editor's messages arrive on. Defaults to `window`. */
	hostWindow?: EventTarget
}

/**
 * The editor page's side of the WOPI postMessage exchange: takes messages
 * from the editor's frame and origin only, and raises one event per thing the
 * page acts on, whichever editor sent it. The listener goes with the calling
 * scope.
 *
 * Once the editor reports its document loaded, the page answers with
 * Host_PostmessageReady before anything else: Collabora ignores host messages
 * until it arrives, and Euro-Office ignores the message itself. Messages go
 * only to the editor's origin, as strings, which both editors require.
 *
 * @param options where the editor is and where its messages arrive
 */
export function useEditorMessages(options: UseEditorMessagesOptions) {
	const editorOrigin = new URL(options.editorUrl).origin
	const documentLoaded = createEventHook<void>()
	const close = createEventHook<void>()
	const userState = createEventHook<{ elapsedSeconds: number }>()
	let ready = false

	function send(id: string, values: Record<string, unknown>): void {
		toValue(options.editorWindow)?.postMessage(hostMessage(id, values), editorOrigin)
	}

	useEventListener(options.hostWindow ?? window, 'message', (event: MessageEvent) => {
		// The origin alone would also admit another window of the editor's site,
		// such as a second tab or a popup the editor opened
		const editorWindow = toValue(options.editorWindow)
		if (event.origin !== editorOrigin || !editorWindow || event.source !== editorWindow) {
			return
		}
		const message = parseEditorMessage(event.data)
		switch (message?.event?.type) {
		case 'documentLoaded':
			send('Host_PostmessageReady', {})
			ready = true
			documentLoaded.trigger()
			break
		case 'close':
			close.trigger()
			break
		case 'userState':
			userState.trigger({ elapsedSeconds: message.event.elapsedSeconds })
			break
		default:
			// Values can carry session ids, so only the id is logged
			console.debug('[office] Ignoring a message from the editor', message?.id ?? '(unreadable)')
		}
	})

	/**
	 * Sends a message to the editor; before the first handshake it is dropped,
	 * as Collabora would ignore it. The gate isn't closed again if the frame
	 * reloads, so a message sent between the reload and the next
	 * Document_Loaded reaches an editor that isn't ready.
	 *
	 * @param id the message's `MessageId`
	 * @param values the message's `Values`
	 */
	function post(id: string, values: Record<string, unknown> = {}): void {
		if (!ready) {
			console.debug('[office] Not sending a message before the editor has loaded the document', id)
			return
		}
		send(id, values)
	}

	return {
		onDocumentLoaded: documentLoaded.on,
		onClose: close.on,
		onUserState: userState.on,
		post,
	}
}

export type EditorMessages = ReturnType<typeof useEditorMessages>
