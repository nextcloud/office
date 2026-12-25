/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { Page } from '@playwright/test'

import { expect, test } from '../support/fixtures.ts'
import { readZipEntry } from '../support/zip.ts'

// Starting the editor and converting the document takes a while on CI.
const LOADED = { timeout: 60_000 }

/**
 * The editor page names the tab after the file once Euro-Office reports Document_Loaded.
 *
 * @param page The editor page
 * @param fileName The opened file's name
 */
async function expectDocumentLoaded(page: Page, fileName: string) {
	await expect(page).toHaveURL(/\/apps\/office\/open/)
	await expect(page).toHaveTitle(fileName, LOADED)
}

function editor(page: Page) {
	return page.frameLocator('iframe[name="office-editor-frame"]').frameLocator('iframe[name="frameEditor"]')
}

async function openFromFiles(page: Page, fileName: string) {
	await page.goto('apps/files/')
	await page.locator(`[data-cy-files-list-row-name="${fileName}"]`).getByRole('button', { name: fileName.replace(/\.[^.]+$/, '') }).first().click()
}

for (const fileName of ['report.docx', 'spreadsheet.xlsx', 'presentation.pptx']) {
	test(`opens ${fileName} from Files in Euro-Office`, async ({ page, upload }) => {
		await upload(fileName)
		await openFromFiles(page, fileName)
		await expectDocumentLoaded(page, fileName)
	})
}

test('asks before editing a macro-enabled template, at every opening', async ({ page, upload }) => {
	// Two page loads, one of them the editor.
	test.slow()
	// The extension alone decides whether the page asks.
	await upload('report.docx', 'template.dotm')
	await openFromFiles(page, 'template.dotm')
	const question = page.getByRole('heading', { name: 'Saving may change this file' })
	await expect(question).toBeVisible(LOADED)
	await page.getByRole('button', { name: 'Edit anyway' }).click()

	// Not the tab's title: the warning page carries the file's name too.
	await expect(editor(page).locator('#id_viewer_overlay')).toBeVisible(LOADED)
	const fileInfo = await page.frameLocator('iframe[name="office-editor-frame"]').locator('#fileInfoJsonData').getAttribute('data-json')
	expect(JSON.parse(fileInfo ?? 'null')).toMatchObject({ UserCanWrite: true })
	await expect(page).not.toHaveURL(/mode=/)

	await page.reload()
	await expect(question).toBeVisible(LOADED)
})

test('saves an edit back to Nextcloud', async ({ page, upload, account }) => {
	// Loading, saving and the write-back each get their own wait below.
	test.slow()
	await upload('report.docx')
	await openFromFiles(page, 'report.docx')
	await expectDocumentLoaded(page, 'report.docx')

	// The document canvas sits under an overlay canvas that takes the pointer events.
	await editor(page).locator('#id_viewer_overlay').click({ position: { x: 300, y: 90 } })
	await page.keyboard.press('End')
	await page.keyboard.type(' Saved by e2e')
	// Once the change reached Euro-Office, it writes the document back (PutFile)
	// after its last editor leaves.
	await expect(editor(page).getByText('All changes saved')).toBeVisible(LOADED)
	await page.goto('apps/files/')

	await expect.poll(async () => {
		const response = await page.request.get(`../remote.php/dav/files/${account.userId}/report.docx`)
		return response.ok() ? readZipEntry(await response.body(), 'word/document.xml') ?? '' : ''
	}, LOADED).toContain('Saved by e2e')
})

test('opens a document from a public share link as a guest', async ({ page, upload, browser, baseURL }) => {
	await upload('report.docx')
	const response = await page.request.post('../ocs/v2.php/apps/files_sharing/api/v1/shares', {
		headers: { 'OCS-APIRequest': 'true', Accept: 'application/json' },
		data: { path: '/report.docx', shareType: 3, permissions: 1 },
		failOnStatusCode: true,
	})
	const { token } = (await response.json()).ocs.data

	const guest = await browser.newPage({ storageState: undefined, baseURL })
	// A single-file share page opens the file with its default action.
	await guest.goto(`s/${token}`)
	await expect(guest).toHaveURL(/\/apps\/office\/open\/share\//, LOADED)
	await expect(guest).toHaveTitle('report.docx', LOADED)
	// Euro-Office's WOPI page keeps the CheckFileInfo answer it builds the editor from, and
	// gives edit rights only when UserCanWrite is true; the share above is read-only.
	const fileInfo = await guest.frameLocator('iframe[name="office-editor-frame"]').locator('#fileInfoJsonData').getAttribute('data-json')
	expect(JSON.parse(fileInfo ?? 'null')).toMatchObject({ UserCanWrite: false })
	await guest.close()
})
