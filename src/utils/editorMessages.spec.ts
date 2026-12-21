/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { describe, expect, it } from 'vitest'
import { hostMessage, parseEditorMessage } from './editorMessages.ts'

// Shapes as each editor's WOPI page sends them: a JSON string with MessageId,
// SendTime and Values. Euro-Office adds ui-language and wdUserSession to every
// message's Values (web-apps apps/api/wopi/editor-wopi.ejs, _postMessage);
// Collabora sends the bare Values (browser/src/map/handler/Map.WOPI.js, _postMessage).
function euroOffice(id: string, values: Record<string, unknown> = {}): string {
	return JSON.stringify({ MessageId: id, SendTime: 1, Values: { ...values, 'ui-language': 'en-US', wdUserSession: 'session' } })
}

function collabora(id: string, values: Record<string, unknown> = {}): string {
	return JSON.stringify({ MessageId: id, SendTime: 1, Values: values })
}

describe('parseEditorMessage', () => {
	it('maps Euro-Office\'s Document_Loaded loading status to documentLoaded', () => {
		const message = euroOffice('App_LoadingStatus', { DocumentLoadedTime: 812, Status: 'Document_Loaded' })

		expect(parseEditorMessage(message)).toEqual({ id: 'App_LoadingStatus', event: { type: 'documentLoaded' } })
	})

	it('maps Collabora\'s Document_Loaded loading status to documentLoaded', () => {
		const message = collabora('App_LoadingStatus', { Status: 'Document_Loaded', DocumentLoadedTime: 812 })

		expect(parseEditorMessage(message)).toEqual({ id: 'App_LoadingStatus', event: { type: 'documentLoaded' } })
	})

	it.each(['Frame_Ready', 'Initialized', 'Failed'])('gives no event for Collabora\'s %s loading status, which comes before the document is loaded', (status) => {
		const message = collabora('App_LoadingStatus', { Status: status })

		expect(parseEditorMessage(message)).toEqual({ id: 'App_LoadingStatus', event: null })
	})

	it('gives no event for a loading status without Values', () => {
		expect(parseEditorMessage(JSON.stringify({ MessageId: 'App_LoadingStatus' }))).toEqual({ id: 'App_LoadingStatus', event: null })
	})

	it('maps UI_Close from either editor to close', () => {
		expect(parseEditorMessage(euroOffice('UI_Close'))).toEqual({ id: 'UI_Close', event: { type: 'close' } })
		expect(parseEditorMessage(collabora('UI_Close'))).toEqual({ id: 'UI_Close', event: { type: 'close' } })
	})

	it('maps Collabora\'s Get_User_State_Resp to userState with the seconds since the user\'s last action', () => {
		// Collabora sends fractional seconds (Control.IdleHandler.ts, getElapsedFromActivity)
		const message = collabora('Get_User_State_Resp', { State: 'active', Elapsed: 4.25 })

		expect(parseEditorMessage(message)).toEqual({ id: 'Get_User_State_Resp', event: { type: 'userState', elapsedSeconds: 4.25 } })
	})

	it('maps a Get_User_State_Resp with Euro-Office\'s extra Values to userState', () => {
		const message = euroOffice('Get_User_State_Resp', { State: 'idle', Elapsed: 120 })

		expect(parseEditorMessage(message)).toEqual({ id: 'Get_User_State_Resp', event: { type: 'userState', elapsedSeconds: 120 } })
	})

	it.each([
		['no Elapsed', {}],
		['Elapsed as a string', { Elapsed: '4' }],
		['Elapsed null', { Elapsed: null }],
		['a negative Elapsed', { Elapsed: -1 }],
	])('gives no event for a Get_User_State_Resp with %s', (_label, values) => {
		expect(parseEditorMessage(collabora('Get_User_State_Resp', values))).toEqual({ id: 'Get_User_State_Resp', event: null })
	})

	it('gives no event for an already-parsed Get_User_State_Resp with an infinite Elapsed', () => {
		expect(parseEditorMessage({ MessageId: 'Get_User_State_Resp', Values: { Elapsed: Infinity } })).toEqual({ id: 'Get_User_State_Resp', event: null })
	})

	it('reads a message that arrives already parsed', () => {
		const message = { MessageId: 'App_LoadingStatus', Values: { Status: 'Document_Loaded' } }

		expect(parseEditorMessage(message)).toEqual({ id: 'App_LoadingStatus', event: { type: 'documentLoaded' } })
	})

	it('keeps the id of a message the page does not handle, with no event', () => {
		expect(parseEditorMessage(euroOffice('UI_Sharing'))).toEqual({ id: 'UI_Sharing', event: null })
		expect(parseEditorMessage(collabora('Doc_ModifiedStatus', { Modified: true }))).toEqual({ id: 'Doc_ModifiedStatus', event: null })
	})

	it.each([
		['a string that is not JSON', 'not json'],
		['JSON that is not an object', '42'],
		['JSON null', 'null'],
		['an object without MessageId', JSON.stringify({ Values: {} })],
		['a MessageId that is not a string', JSON.stringify({ MessageId: 7 })],
		['undefined', undefined],
		['a number', 42],
	])('returns null for %s', (_label, data) => {
		expect(parseEditorMessage(data)).toBeNull()
	})
})

describe('hostMessage', () => {
	it('builds a JSON string with the id and values, which both editors can read', () => {
		const message = hostMessage('Host_PostmessageReady', { a: 1 })

		expect(typeof message).toBe('string')
		expect(JSON.parse(message)).toEqual({ MessageId: 'Host_PostmessageReady', SendTime: expect.any(Number), Values: { a: 1 } })
	})

	it('sends empty values when none are given', () => {
		expect(JSON.parse(hostMessage('Get_User_State')).Values).toEqual({})
	})
})
