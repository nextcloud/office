/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { expect, test } from '../support/fixtures.ts'
import { fileId, LOADED, lockExpiry, openFromFiles } from '../support/collabora.ts'

declare global {
	interface Window {
		hostMessages?: string[]
	}
}

test('sends Host_PostmessageReady before any other host message', async ({ page, upload }) => {
	test.skip(true, 'the host posts nothing until #235 5.1')
	// Collabora ignores every host message until Host_PostmessageReady. Record, inside
	// Collabora's frame, the MessageId of each message its parent (the host page) posts.
	await page.addInitScript(() => {
		if (window.parent === window) {
			return
		}
		const ids: string[] = []
		window.hostMessages = ids
		window.addEventListener('message', (event) => {
			if (event.source !== window.parent) {
				return
			}
			try {
				ids.push((typeof event.data === 'string' ? JSON.parse(event.data) : event.data)?.MessageId ?? '<none>')
			} catch {
				ids.push('<unparsable>')
			}
		})
	})
	await upload('document.odt')
	await openFromFiles(page, 'document.odt')

	const editorFrame = page.frame({ name: 'office-editor-frame' })
	expect(editorFrame).not.toBeNull()
	await expect.poll(async () => await editorFrame!.evaluate(() => window.hostMessages ?? []), LOADED)
		.toContain('Host_PostmessageReady')
	expect((await editorFrame!.evaluate(() => window.hostMessages ?? []))[0]).toBe('Host_PostmessageReady')
})

test('refreshes the WOPI lock while the document is open', async ({ page, upload, account }) => {
	test.slow()
	await upload('document.odt')
	const id = await fileId(page, account, 'document.odt')
	await openFromFiles(page, 'document.odt')

	// Collabora locks the file on load and, as configured here, re-acquires the lock every
	// 5 seconds with another LOCK, not REFRESH_LOCK; each one moves the expiry the host holds.
	await expect.poll(() => lockExpiry(id), LOADED).not.toBeNull()
	const locked = (await lockExpiry(id))!
	await expect.poll(() => lockExpiry(id), { timeout: 30_000 }).toBeGreaterThan(locked)
})
