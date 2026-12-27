/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { flushPromises } from '@vue/test-utils'
import { readFileSync } from 'node:fs'
import { expect, it, vi } from 'vitest'

vi.mock('@nextcloud/initial-state', () => ({ loadState: () => ({ fileName: 'letter.dotm' }) }))

// A wrong id on either side gives a blank page, which no component test notices.
it('mounts into the element the page template renders', async () => {
	const template = readFileSync('templates/edit-warning.php', 'utf8')
	document.body.innerHTML = template.match(/<div id="[^"]+"><\/div>/)![0]

	await import('./edit-warning.ts')
	await flushPromises()

	expect(document.body.textContent).toContain('letter.dotm')
})
