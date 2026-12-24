/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { describe, expect, it } from 'vitest'
import { hasOpenableExtension } from './openableName.ts'

const extensions = ['docx', 'docm', 'txt', 'vsdx', 'fodt']

describe('hasOpenableExtension', () => {
	it.each(['report.docx', 'REPORT.DOCX', 'macro.docm', 'plan.vsdx', 'flat.fodt', 'archive.2026.txt', '.docx'])('takes %s', (name) => {
		expect(hasOpenableExtension(name, extensions)).toBe(true)
	})

	it.each(['nginx.conf', 'notes.markdown', 'README', 'docx', 'trailing.', 'report.docx.bak', ''])('leaves out "%s"', (name) => {
		expect(hasOpenableExtension(name, extensions)).toBe(false)
	})
})
