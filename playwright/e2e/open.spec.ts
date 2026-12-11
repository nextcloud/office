/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { expect, test } from '../support/fixtures.ts'

test('opens an office document in Collabora', async ({ page, upload }) => {
	await upload('document.odt')
	await page.goto('apps/office/documents')

	await page.locator('.office-overview__files').getByText('document.odt').click()

	const collabora = page.frameLocator('[data-cy="coolframe"]')
	await expect(collabora.locator('#main-document-content')).toBeVisible({ timeout: 30_000 })
})

test('opens a markdown file in Text', async ({ page, upload }) => {
	await upload('note.md')
	await page.goto('apps/office/')

	await page.locator('#app-navigation-vue').getByRole('link', { name: 'Text document' }).click()
	await page.locator('.office-overview__files').getByText('note.md').click()

	await expect(page.locator('.editor').getByRole('textbox')).toContainText('Office e2e note')
})
