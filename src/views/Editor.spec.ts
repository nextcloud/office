import { mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { loadState } from '@nextcloud/initial-state'
import Editor from './Editor.vue'

function setEditorData(data: Record<string, unknown>) {
	vi.mocked(loadState).mockImplementation((app: string, key: string) => {
		if (app !== 'office' || key !== 'editor') {
			throw new Error(`Unexpected initial state ${app}/${key}`)
		}
		return data
	})
}

describe('Editor', () => {
	beforeEach(() => {
		document.body.innerHTML = ''
	})

	it('submits a hidden POST form instead of a GET iframe src, and keeps wopisrc in the URL while moving access_token to a form field', () => {
		// EO's WOPI editor route only registers a POST handler, so an
		// `<iframe src>` (always GET) 404s. EO also reads wopisrc from
		// req.query but access_token from req.body only, so the split here
		// isn't arbitrary - getting it backwards breaks EO's own routing.
		setEditorData({
			editorUrl: 'http://eo/hosting/wopi/word/edit?wopisrc=http%3A%2F%2Fnc%2Fwopi%2Ffiles%2F76&access_token=secret-token',
			fileName: 'test.docx',
		})

		const submit = vi.spyOn(HTMLFormElement.prototype, 'submit').mockImplementation(() => {})
		const wrapper = mount(Editor)

		const form = wrapper.get('form')
		const actionUrl = new URL(form.attributes('action')!)

		expect(actionUrl.searchParams.get('wopisrc')).toBe('http://nc/wopi/files/76')
		expect(actionUrl.searchParams.has('access_token')).toBe(false)

		const tokenInput = wrapper.get('input[name="access_token"]')
		expect(tokenInput.attributes('value')).toBe('secret-token')
		expect(wrapper.find('input[name="access_header"]').exists()).toBe(false)

		expect(form.attributes('method')).toBe('post')
		expect(form.attributes('target')).toBe(wrapper.get('iframe').attributes('name'))
		expect(submit).toHaveBeenCalledOnce()

		wrapper.unmount()
	})

	it('posts the token expiry as access_token_ttl so the editor can warn before saves start failing', () => {
		setEditorData({
			editorUrl: 'http://eo/hosting/wopi/word/edit?wopisrc=x&access_token=secret-token',
			accessTokenTtl: 1700036000000,
			fileName: 'test.docx',
		})
		vi.spyOn(HTMLFormElement.prototype, 'submit').mockImplementation(() => {})

		const wrapper = mount(Editor)

		expect(wrapper.get('input[name="access_token_ttl"]').attributes('value')).toBe('1700036000000')

		wrapper.unmount()
	})

	it('posts the token as access_header, in the header the editor initial state names, when the editor supports it', () => {
		setEditorData({
			editorUrl: 'http://eo/hosting/wopi/word/edit?wopisrc=x&access_token=secret-token',
			accessTokenTtl: 1700036000000,
			accessTokenHeader: 'X-Test-Access-Token',
			fileName: 'test.docx',
		})
		vi.spyOn(HTMLFormElement.prototype, 'submit').mockImplementation(() => {})

		const wrapper = mount(Editor)

		expect(wrapper.get('input[name="access_header"]').attributes('value')).toBe('X-Test-Access-Token: secret-token')
		expect(wrapper.find('input[name="access_token"]').exists()).toBe(false)
		expect(wrapper.get('input[name="access_token_ttl"]').attributes('value')).toBe('1700036000000')
		expect(new URL(wrapper.get('form').attributes('action')!).searchParams.has('access_token')).toBe(false)

		wrapper.unmount()
	})

	describe('messages from the editor', () => {
		const loaded = JSON.stringify({ MessageId: 'App_LoadingStatus', Values: { Status: 'Document_Loaded' } })

		function receive(data: string, origin: string, source: MessageEventSource | null) {
			window.dispatchEvent(new MessageEvent('message', { data, origin, source }))
		}

		function editorFrame(wrapper: ReturnType<typeof mount>): Window {
			return (wrapper.get('iframe').element as HTMLIFrameElement).contentWindow!
		}

		beforeEach(() => {
			document.title = 'Nextcloud'
			setEditorData({
				editorUrl: 'http://eo/hosting/wopi/word/edit?wopisrc=x&access_token=secret-token',
				fileName: 'test.docx',
			})
			vi.spyOn(HTMLFormElement.prototype, 'submit').mockImplementation(() => {})
		})

		it('titles the page with the file name once the editor frame reports the document loaded', () => {
			const wrapper = mount(Editor, { attachTo: document.body })
			const frame = editorFrame(wrapper)

			receive(loaded, 'http://nc', frame)
			expect(document.title).toBe('Nextcloud')

			receive(loaded, 'http://eo', window)
			expect(document.title).toBe('Nextcloud')

			receive(loaded, 'http://eo', frame)
			expect(document.title).toBe('test.docx')

			wrapper.unmount()
		})

		it('answers the editor frame with Host_PostmessageReady, to the editor\'s origin', () => {
			const wrapper = mount(Editor, { attachTo: document.body })
			const frame = editorFrame(wrapper)
			const postMessage = vi.spyOn(frame, 'postMessage').mockImplementation(() => {})

			receive(loaded, 'http://eo', frame)

			expect(postMessage).toHaveBeenCalledOnce()
			const [data, target] = postMessage.mock.calls[0] as unknown as [string, string]
			expect(JSON.parse(data).MessageId).toBe('Host_PostmessageReady')
			expect(target).toBe('http://eo')

			wrapper.unmount()
		})
	})

	afterEach(() => {
		vi.restoreAllMocks()
	})
})
