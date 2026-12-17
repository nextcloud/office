/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { expect, test } from '../support/fixtures.ts'
import { collabora, LOADED, openFromFiles, saveDocument, storedOdfText, typeInDocument } from '../support/collabora.ts'

// Collabora runs here without auto-save or idle save (start-nextcloud-server.mjs), so
// only an explicit save, or the last editor leaving, writes the document back.

test('saves an edit back to Nextcloud on an explicit save', async ({ page, upload, account }) => {
	test.slow()
	await upload('document.odt')
	await openFromFiles(page, 'document.odt')

	await typeInDocument(page, 'Saved by e2e ')
	await saveDocument(page)

	// Read while the editor is still open: a save on close would hide a broken explicit save.
	await expect.poll(() => storedOdfText(page, account, 'document.odt'), LOADED).toContain('Saved by e2e')

	await page.goto('apps/files/')
	expect(await storedOdfText(page, account, 'document.odt')).toContain('Saved by e2e')
})

test('shows the document-changed dialog when the file changed in storage during a session', async ({ page, upload, account }) => {
	test.slow()
	await upload('document.odt')
	await openFromFiles(page, 'document.odt')
	await typeInDocument(page, 'Unsaved session edit ')

	// Another client writes the file. The host compares whole seconds, so the new
	// modification time is set well clear of the one the editor holds.
	const external = await page.request.get(`../remote.php/dav/files/${account.userId}/document.odt`, { failOnStatusCode: true })
	await page.request.put(`../remote.php/dav/files/${account.userId}/document.odt`, {
		data: await external.body(),
		headers: { 'X-OC-Mtime': String(Math.floor(Date.now() / 1000) + 3600) },
		failOnStatusCode: true,
	})

	// Collabora sends the modification time it loaded as X-COOL-WOPI-Timestamp; the host
	// compares it with the file's and refuses the save with a 409.
	await saveDocument(page)
	await expect(collabora(page).getByText('Document has been changed in storage')).toBeVisible(LOADED)
	const stored = await storedOdfText(page, account, 'document.odt')
	expect(stored).toContain('Office e2e document')
	expect(stored).not.toContain('Unsaved session edit')
})

test('answers a save of a file changed in storage with COOLStatusCode 1010', () => {
	// Covered at the host by WopiProtocolTest::testPutFileWithStaleTimestampReturns409
	// (integration) and WopiControllerLockTest::testPutFileRejectsStaleCollaboraTimestamp (unit).
	test.skip(true, 'not observable in the browser: Collabora shows the same dialog for a 409 without it')
})

// Collabora sends these with every save, but office doesn't act on them, so nothing at the
// host shows whether they arrived. X-COOL-WOPI-Timestamp is covered by the dialog test above.
for (const header of ['X-COOL-WOPI-IsModifiedByUser', 'X-COOL-WOPI-IsAutosave', 'X-COOL-WOPI-IsExitSave']) {
	test(`${header} reaches the host`, () => {
		test.skip(true, `no host-side effect exists to observe: office ignores ${header}`)
	})
}
