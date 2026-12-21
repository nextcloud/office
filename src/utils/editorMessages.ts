/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/**
 * What the editor page acts on, whichever editor sent it. Each WOPI message
 * id the page handles maps to one of these, so code above this module never
 * needs to know which editor it has.
 */
export type EditorEvent =
	| { type: 'documentLoaded' }
	| { type: 'close' }
	/** The editor's answer to Get_User_State: seconds since the user last did something in it. */
	| { type: 'userState', elapsedSeconds: number }

export interface EditorMessage {
	/** The message's `MessageId`, kept so a dropped message can be named in a log. */
	id: string
	/** What the page does with it; null for a message the page doesn't handle. */
	event: EditorEvent | null
}

/**
 * Reads a WOPI postMessage from an editor: a `{MessageId, Values}` object,
 * as a JSON string (what Euro-Office and Collabora send) or already parsed.
 *
 * @param data the `data` of the message event
 * @return the message and its event, or null when `data` isn't a WOPI message
 */
export function parseEditorMessage(data: unknown): EditorMessage | null {
	let message: unknown = data
	if (typeof data === 'string') {
		try {
			message = JSON.parse(data)
		} catch {
			return null
		}
	}
	if (!isRecord(message) || typeof message.MessageId !== 'string') {
		return null
	}
	const values = isRecord(message.Values) ? message.Values : {}
	return { id: message.MessageId, event: toEvent(message.MessageId, values) }
}

function toEvent(id: string, values: Record<string, unknown>): EditorEvent | null {
	switch (id) {
	case 'App_LoadingStatus':
		// Collabora also sends Frame_Ready, Initialized and Failed under this id
		return values.Status === 'Document_Loaded' ? { type: 'documentLoaded' } : null
	case 'UI_Close':
		return { type: 'close' }
	case 'Get_User_State_Resp':
		return isSeconds(values.Elapsed) ? { type: 'userState', elapsedSeconds: values.Elapsed } : null
	default:
		return null
	}
}

function isSeconds(value: unknown): value is number {
	return typeof value === 'number' && Number.isFinite(value) && value >= 0
}

function isRecord(value: unknown): value is Record<string, unknown> {
	return typeof value === 'object' && value !== null
}

/**
 * Builds a host→editor WOPI postMessage. Both editors read only strings:
 * Euro-Office drops anything else, and Collabora JSON-parses the data.
 *
 * @param id the message's `MessageId`
 * @param values the message's `Values`
 * @return the message as a JSON string
 */
export function hostMessage(id: string, values: Record<string, unknown> = {}): string {
	return JSON.stringify({ MessageId: id, SendTime: Date.now(), Values: values })
}
