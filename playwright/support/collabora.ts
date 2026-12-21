/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { User } from '@nextcloud/e2e-test-server'
import type { FrameLocator, Page } from '@playwright/test'

import { runExec } from '@nextcloud/e2e-test-server/docker'
import { expect } from '@playwright/test'
import { readZipEntry } from './zip.ts'

// Starting the editor and converting the document takes a while on CI.
export const LOADED = { timeout: 60_000 }

/**
 * Collabora's page inside this app's editor page.
 *
 * @param page The editor page
 */
export function collabora(page: Page): FrameLocator {
	return page.frameLocator('iframe[name="office-editor-frame"]')
}

/**
 * Open a file from Files with this app's default action and wait until Collabora reports
 * Document_Loaded, which is when the editor page names the tab after the file.
 *
 * @param page The page of the logged-in user
 * @param fileName The file in the user's root folder
 */
export async function openFromFiles(page: Page, fileName: string): Promise<void> {
	await page.goto('apps/files/')
	await page.locator(`[data-cy-files-list-row-name="${fileName}"]`).getByRole('button', { name: fileName.replace(/\.[^.]+$/, '') }).first().click()
	await expect(page).toHaveURL(/\/apps\/office\/open/)
	await expect(page).toHaveTitle(fileName, LOADED)

	// Each test user is new to Collabora, which starts its onboarding tour on their first
	// document; the tour holds the pointer and the keyboard until it is skipped.
	const tour = collabora(page).locator('#modal-dialog-onboarding-tour')
	await tour.getByText('Skip', { exact: true }).click(LOADED)
	await expect(tour).toBeHidden()
}

/**
 * Type at the start of the document. Collabora takes keyboard input in its own text area,
 * focused by a click on the document.
 *
 * @param page The editor page
 * @param text What to type
 */
export async function typeInDocument(page: Page, text: string): Promise<void> {
	await collabora(page).locator('#document-container').click()
	await page.keyboard.press('ControlOrMeta+Home')
	await page.keyboard.type(text)
}

/**
 * Save explicitly with Collabora's Save button.
 *
 * @param page The editor page
 */
export async function saveDocument(page: Page): Promise<void> {
	await collabora(page).getByRole('button', { name: 'Save', exact: true }).click()
}

/**
 * The text of an ODF file's body, as stored in Nextcloud.
 *
 * @param page The page of the logged-in user
 * @param account The file's owner
 * @param fileName The file in the owner's root folder
 */
export async function storedOdfText(page: Page, account: User, fileName: string): Promise<string> {
	const response = await page.request.get(`../remote.php/dav/files/${account.userId}/${fileName}`)
	return response.ok() ? readZipEntry(await response.body(), 'content.xml') ?? '' : ''
}

/**
 * The file's Nextcloud id, from a WebDAV PROPFIND.
 *
 * @param page The page of the logged-in user
 * @param account The file's owner
 * @param fileName The file in the owner's root folder
 */
export async function fileId(page: Page, account: User, fileName: string): Promise<number> {
	const response = await page.request.fetch(`../remote.php/dav/files/${account.userId}/${fileName}`, {
		method: 'PROPFIND',
		headers: { Depth: '0', 'Content-Type': 'application/xml' },
		data: '<?xml version="1.0"?><d:propfind xmlns:d="DAV:" xmlns:oc="http://owncloud.org/ns"><d:prop><oc:fileid/></d:prop></d:propfind>',
		failOnStatusCode: true,
	})
	return Number((await response.text()).match(/<oc:fileid>(\d+)<\/oc:fileid>/)?.[1])
}

/**
 * The expiry the WOPI host holds for the file's lock, in seconds since the epoch, or
 * null without a lock. Read from the host's database, as no WOPI or Nextcloud API
 * exposes it.
 *
 * @param id The file's Nextcloud id
 */
export async function lockExpiry(id: number): Promise<number | null> {
	const { stdout } = await runExec([
		'php', '-r',
		'require "lib/base.php";'
		+ '$qb = \\OCP\\Server::get(\\OCP\\IDBConnection::class)->getQueryBuilder();'
		+ '$expiry = $qb->select("expiry")->from("office_wopi_locks")'
		+ '->where($qb->expr()->eq("fileid", $qb->createNamedParameter((int)$argv[1])))'
		+ '->executeQuery()->fetchOne();'
		+ 'echo json_encode($expiry === false ? null : (int)$expiry);',
		String(id),
	])
	return JSON.parse(stdout.trim().split('\n').pop() ?? 'null')
}
