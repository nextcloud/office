/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { Page } from '@playwright/test'

import { expect, test } from '../support/fixtures.ts'
import { readZipEntry } from '../support/zip.ts'

// Starting the editor and converting the document takes a while on CI.
const LOADED = { timeout: 60_000 }

function editor(page: Page) {
	return page.frameLocator('iframe[name="office-editor-frame"]').frameLocator('iframe[name="frameEditor"]')
}

async function createFromFilesNewMenu(page: Page, entry: string, fileName: string) {
	await page.goto('apps/files/')
	await page.getByRole('button', { name: 'New' }).click()
	await page.getByRole('menuitem', { name: entry, exact: true }).click()
	const dialog = page.getByRole('dialog')
	await dialog.getByRole('textbox', { name: 'Filename' }).fill(fileName)
	await dialog.getByRole('button', { name: 'Create' }).click()
}

for (const [entry, fileName] of [['Document', 'New document.docx'], ['Spreadsheet', 'New spreadsheet.xlsx'], ['Presentation', 'New presentation.pptx']]) {
	test(`creates a ${entry.toLowerCase()} from Files' New menu and opens it in Euro-Office`, async ({ page }) => {
		await createFromFilesNewMenu(page, entry, fileName)

		await expect(page).toHaveURL(/\/apps\/office\/open/, LOADED)
		await expect(page).toHaveTitle(fileName, LOADED)
	})
}

test('saves an edit to a document created from Files\' New menu', async ({ page, account }) => {
	test.slow()
	await createFromFilesNewMenu(page, 'Document', 'Saved.docx')
	await expect(page).toHaveTitle('Saved.docx', LOADED)

	await editor(page).locator('#id_viewer_overlay').click({ position: { x: 300, y: 90 } })
	await page.keyboard.type('Typed into a new document')
	await expect(editor(page).getByText('All changes saved')).toBeVisible(LOADED)
	await page.goto('apps/files/')

	await expect.poll(async () => {
		const response = await page.request.get(`../remote.php/dav/files/${account.userId}/Saved.docx`)
		return response.ok() ? readZipEntry(await response.body(), 'word/document.xml') ?? '' : ''
	}, LOADED).toContain('Typed into a new document')
})
