/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/**
 * What the editor page's own initial state says about the session. The page's
 * base layout puts no user in its head, so core can't tell the page whether
 * anyone is logged in.
 */
export interface EditorSession {
	/** Whether a user is logged in. */
	loggedIn?: boolean
	/** core's `auto_logout` system value as stored; core treats any truthy value as on. */
	autoLogout?: unknown
}

export type ActivityWindow = Pick<Window, 'localStorage' | 'dispatchEvent'>

/**
 * Whether the page should report activity inside the editor to core: when
 * core logs idle users out and a user is logged in.
 *
 * @param session the page's own state about the session
 */
export function needsEditorActivity(session: EditorSession): boolean {
	return session.loggedIn === true && Boolean(session.autoLogout)
}

/**
 * Tells core the user is active, the way core's session heartbeat expects
 * an embedded editor to: `lastActive` in local storage, which the user's
 * other tabs read, and a `storage` event on this window for a page where
 * core's own check runs.
 *
 * @param hostWindow the page's window
 * @param now the time of the activity, in milliseconds
 */
export function reportActivity(hostWindow: ActivityWindow, now: number = Date.now()): void {
	const newValue = JSON.stringify(now)
	let oldValue: string | null = null
	try {
		oldValue = hostWindow.localStorage.getItem('lastActive')
		hostWindow.localStorage.setItem('lastActive', newValue)
	} catch (error) {
		// This tab reads the event below; only other tabs miss the activity
		console.debug('[office] Could not store the last activity', error)
	}
	hostWindow.dispatchEvent(new StorageEvent('storage', { key: 'lastActive', oldValue, newValue }))
}
