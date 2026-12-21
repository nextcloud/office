/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { Page } from '@playwright/test'

import { runOcc } from '@nextcloud/e2e-test-server/docker'
import { expect, test } from '../support/fixtures.ts'
import { fileId, LOADED, lockExpiry, openFromFiles } from '../support/collabora.ts'

declare global {
	interface Window {
		hostMessages?: string[]
	}
}

/**
 * Record, inside Collabora's frame, the MessageId of each message its parent (the host
 * page) posts, in `window.hostMessages`.
 *
 * @param page The page, before it navigates to the editor
 */
async function recordHostMessages(page: Page): Promise<void> {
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
}

test('sends Host_PostmessageReady before any other host message', async ({ page, upload }) => {
	// Collabora ignores every host message until Host_PostmessageReady.
	await recordHostMessages(page)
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

test('asks Collabora for the user\'s state and stores its answer as activity when idle users are logged out', async ({ page, upload }) => {
	test.slow()
	// Without --type, as occ stores it by default: a string, which core counts as on.
	await runOcc(['config:system:set', 'auto_logout', '--value=true'])
	try {
		await recordHostMessages(page)
		await upload('document.odt')
		await openFromFiles(page, 'document.odt')
		const loadedAt = Date.now()

		const editorFrame = page.frame({ name: 'office-editor-frame' })
		expect(editorFrame).not.toBeNull()
		// The page asks every 10 s once the document is loaded.
		await expect.poll(async () => await editorFrame!.evaluate(() => window.hostMessages ?? []), { timeout: 20_000 })
			.toContain('Get_User_State')
		// Collabora answers with the time since the last input, here the load; Files may have
		// stored an earlier lastActive before the editor opened.
		await expect.poll(async () => Number(await page.evaluate(() => localStorage.getItem('lastActive'))), { timeout: 20_000 })
			.toBeGreaterThan(loadedAt)
	} finally {
		await runOcc(['config:system:delete', 'auto_logout'])
	}
})
