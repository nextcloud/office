/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { IFileAction, INode } from '@nextcloud/files'

import { FileType, Permission } from '@nextcloud/files'
import { beforeAll, describe, expect, it, vi } from 'vitest'

const actions = vi.hoisted((): IFileAction[] => [])

vi.mock('@nextcloud/files', async (original) => ({
	...await original<typeof import('@nextcloud/files')>(),
	registerFileAction: (action: IFileAction) => actions.push(action),
}))

vi.mock('@nextcloud/initial-state', () => ({
	loadState: (app: string, key: string, fallback: unknown) =>
		app === 'office' && key === 'supported-extensions' ? ['docx', 'docm', 'txt', 'vsdx', 'fodt'] : fallback,
}))

/**
 * @param displayname the file's name as Files shows it
 * @param mime what the server calls the file
 * @param basename the last part of the node's address, where it differs
 */
function node(displayname: string, mime = 'application/octet-stream', basename = displayname): INode {
	return { displayname, basename, mime, permissions: Permission.READ, type: FileType.File, root: '/files/alice' } as unknown as INode
}

function offers(file: INode): boolean {
	return actions[0]!.enabled!({ nodes: [file] } as never)
}

describe('the "Open in Nextcloud Office" file action', () => {
	beforeAll(async () => {
		await import('./file-actions.ts')
	})

	it('offers a file by its extension, whatever the server calls its type', () => {
		expect(offers(node('macro.docm'))).toBe(true)
	})

	it('does not offer a file that would not open, although its type is one that others open with', () => {
		expect(offers(node('nginx.conf', 'text/plain'))).toBe(false)
	})

	it('goes by the file name on a link to a single file, whose node is named after the link', () => {
		expect(offers(node('report.docx', 'application/octet-stream', 'aB3dEf9hIj2kL5m'))).toBe(true)
	})

	it('does not offer a folder that is named like a file', () => {
		expect(offers({ ...node('notes.docx'), type: FileType.Folder } as INode)).toBe(false)
	})

	it('does not offer, and does not fail on, a node without a root or a name', () => {
		expect(offers({ ...node('report.docx'), root: null } as unknown as INode)).toBe(false)
		expect(offers({ ...node('report.docx'), displayname: undefined } as unknown as INode)).toBe(false)
	})

	it('does not offer a deleted file, which keeps its name in the trash', () => {
		expect(offers({ ...node('report.docx'), root: '/trashbin/alice/trash' } as INode)).toBe(false)
	})

	it('does not offer a file the person cannot read', () => {
		expect(offers({ ...node('report.docx'), permissions: Permission.NONE } as INode)).toBe(false)
	})

	it('does not offer a selection of files', () => {
		expect(actions[0]!.enabled!({ nodes: [node('a.docx'), node('b.docx')] } as never)).toBe(false)
	})
})
