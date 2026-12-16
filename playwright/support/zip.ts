/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { inflateRawSync } from 'node:zlib'

/**
 * One entry of a zip archive (an Office Open XML file) as text, read through
 * the central directory so archives written with data descriptors work too.
 *
 * @param zip The archive
 * @param name The entry's path inside the archive
 */
export function readZipEntry(zip: Buffer, name: string): string | undefined {
	const end = zip.lastIndexOf(Buffer.from([0x50, 0x4b, 0x05, 0x06]))
	if (end < 0) {
		return undefined
	}
	let offset = zip.readUInt32LE(end + 16)
	for (let i = zip.readUInt16LE(end + 10); i > 0; i--) {
		const method = zip.readUInt16LE(offset + 10)
		const size = zip.readUInt32LE(offset + 20)
		const nameLength = zip.readUInt16LE(offset + 28)
		const entryName = zip.toString('utf8', offset + 46, offset + 46 + nameLength)
		if (entryName === name) {
			const local = zip.readUInt32LE(offset + 42)
			const start = local + 30 + zip.readUInt16LE(local + 26) + zip.readUInt16LE(local + 28)
			const data = zip.subarray(start, start + size)
			return (method === 0 ? data : inflateRawSync(data)).toString('utf8')
		}
		offset += 46 + nameLength + zip.readUInt16LE(offset + 30) + zip.readUInt16LE(offset + 32)
	}
	return undefined
}
