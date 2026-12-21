/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { createEventHook, useEventListener } from '@vueuse/core'
import { parseEditorMessage } from '../utils/editorMessages.ts'

export interface UseEditorMessagesOptions {
	/** The URL the editor page loads; only its origin may send messages. */
	editorUrl: string
	/** The window the editor's messages arrive on. Defaults to `window`. */
	hostWindow?: EventTarget
}

/**
 * The editor page's side of the WOPI postMessage exchange: takes messages
 * from the editor's origin only and raises one event per thing the page acts
 * on, whichever editor sent it. The listener goes with the calling scope.
 *
 * @param options where the editor is and where its messages arrive
 */
export function useEditorMessages(options: UseEditorMessagesOptions) {
	const editorOrigin = new URL(options.editorUrl).origin
	const documentLoaded = createEventHook<void>()
	const close = createEventHook<void>()

	useEventListener(options.hostWindow ?? window, 'message', (event: MessageEvent) => {
		if (event.origin !== editorOrigin) {
			return
		}
		const message = parseEditorMessage(event.data)
		switch (message?.event?.type) {
		case 'documentLoaded':
			documentLoaded.trigger()
			break
		case 'close':
			close.trigger()
			break
		}
	})

	return {
		onDocumentLoaded: documentLoaded.on,
		onClose: close.on,
	}
}
