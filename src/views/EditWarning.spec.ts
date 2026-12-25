/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { loadState } from '@nextcloud/initial-state'
import EditWarning from './EditWarning.vue'

const replace = vi.fn()
const realLocation = window.location

function openPage(fileName = 'letter.dotm', href = 'https://nc.example/apps/office/open?fileId=82') {
	vi.mocked(loadState).mockImplementation((app: string, key: string) => {
		if (app === 'office' && key === 'edit-warning') {
			return { fileName }
		}
		throw new Error(`Unexpected initial state ${app}/${key}`)
	})
	// jsdom doesn't navigate, and only the whole location object can be replaced
	Object.defineProperty(window, 'location', { configurable: true, value: { href, replace } })
	return mount(EditWarning, { attachTo: document.body })
}

function button(wrapper: ReturnType<typeof openPage>, name: string) {
	return wrapper.findAll('button').find((candidate) => candidate.text() === name)!
}

describe('EditWarning', () => {
	beforeEach(() => {
		document.body.innerHTML = ''
		replace.mockReset()
	})

	afterEach(() => {
		Object.defineProperty(window, 'location', { configurable: true, value: realLocation })
	})

	it('names the file and what saving can do, and opens nothing by itself', () => {
		const wrapper = openPage('quarter <b>end</b>.dotm')

		expect(wrapper.get('h2').text()).toBe('Saving may change this file')
		expect(wrapper.text()).toContain('quarter <b>end</b>.dotm')
		expect(wrapper.find('b').exists()).toBe(false)
		expect(wrapper.text()).toContain('saving can remove parts of it, such as macros, or change its file type')
		expect(replace).not.toHaveBeenCalled()
		expect(document.title).toBe('quarter <b>end</b>.dotm')

		wrapper.unmount()
	})

	it('starts on Open read-only, which is described by the warning', () => {
		const wrapper = openPage()

		const readOnly = button(wrapper, 'Open read-only')
		expect(document.activeElement).toBe(readOnly.element)
		const description = readOnly.attributes('aria-describedby')!.split(' ')
			.map((id) => document.getElementById(id)!.textContent!.trim())
			.join(' ')
		expect(description).toContain('Saving may change this file letter.dotm If you edit this file here')

		wrapper.unmount()
	})

	it.each([
		['Open read-only', 'view'],
		['Edit anyway', 'edit'],
	])('%s reopens the same address with mode=%s, in place of the warning', async (name, mode) => {
		const wrapper = openPage('letter.dotm', 'https://nc.example/apps/office/open/share/tok?fileId=82&guestName=Ada+L&mode=other')

		await button(wrapper, name).trigger('click')

		expect(replace).toHaveBeenCalledExactlyOnceWith(`https://nc.example/apps/office/open/share/tok?fileId=82&guestName=Ada+L&mode=${mode}`)

		wrapper.unmount()
	})
})
