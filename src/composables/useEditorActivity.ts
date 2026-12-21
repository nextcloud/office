/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { useIntervalFn } from '@vueuse/core'
import type { EditorMessages } from './useEditorMessages.ts'
import { reportActivity } from '../utils/sessionActivity.ts'
import type { ActivityWindow } from '../utils/sessionActivity.ts'

/** How often the editor is asked for the user's state. */
export const USER_STATE_POLL_INTERVAL_MS = 10_000

/** An answer within this many seconds of the user's last action counts as activity. */
export const ACTIVE_WITHIN_SECONDS = 30

export interface UseEditorActivityOptions {
	/** Whether to track activity at all; see `needsEditorActivity`. */
	enabled: boolean
	/** The page's window. Defaults to `window`. */
	hostWindow?: ActivityWindow
}

/**
 * Reports the user's activity inside the editor to core, whose own listeners
 * can't see input in the editor's frame: once the document is loaded, asks the
 * editor for the user's state every 10 s and reports an answer that says the
 * user was active in the last 30 s. Only the first answer to each question
 * counts. The timer and handlers go with the calling scope.
 *
 * @param messages the page's exchange with the editor
 * @param options whether to track, and where to report
 */
export function useEditorActivity(messages: Pick<EditorMessages, 'onDocumentLoaded' | 'onUserState' | 'post'>, options: UseEditorActivityOptions): void {
	if (!options.enabled) {
		return
	}

	// One report per question at most, so an editor can't flood every tab's storage
	let awaitingAnswer = false
	const poll = useIntervalFn(() => {
		awaitingAnswer = true
		messages.post('Get_User_State')
	}, USER_STATE_POLL_INTERVAL_MS, { immediate: false })

	// Not before: Collabora ignores the question until the handshake
	messages.onDocumentLoaded(() => {
		if (!poll.isActive.value) {
			poll.resume()
		}
	})

	messages.onUserState(({ elapsedSeconds }) => {
		if (!awaitingAnswer) {
			return
		}
		awaitingAnswer = false
		if (elapsedSeconds < ACTIVE_WITHIN_SECONDS) {
			reportActivity(options.hostWindow ?? window)
		}
	})
}
