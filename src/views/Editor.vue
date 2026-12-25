<script setup lang="ts">
import { onMounted, ref } from 'vue'
import { loadState } from '@nextcloud/initial-state'
import { generateUrl } from '@nextcloud/router'
import { useEditorActivity } from '../composables/useEditorActivity.ts'
import { useEditorMessages } from '../composables/useEditorMessages.ts'
import { needsEditorActivity } from '../utils/sessionActivity.ts'
import { withoutEditMode } from '../utils/openingMode.ts'
import type { EditorSession } from '../utils/sessionActivity.ts'

interface EditorData extends EditorSession {
	editorUrl: string
	accessTokenTtl: number
	accessTokenHeader?: string | null
	fileName: string
}

const data = loadState<EditorData>('office', 'editor')

const iframeRef = ref<HTMLIFrameElement | null>(null)
const formRef = ref<HTMLFormElement | null>(null)
const iframeName = 'office-editor-frame'

// WOPI editors load via POST, not GET - EO's own /hosting/wopi/:documentType/:mode
// only registers a POST handler, so `<iframe src="...">` (always a GET) 404s.
// A hidden auto-submitting form targeting the iframe by name is the standard
// WOPI embedding pattern (also how the WOPI JS sample and richdocuments do it).
// The split is deliberate, not arbitrary: EO's handler reads `wopisrc` from
// req.query but `access_token` from req.body only (wopiClient.js - `req.query
// ['wopisrc']` vs `req.body['access_token']`) - the standard WOPI convention of
// keeping the bearer credential out of the URL (Referer/history/proxy logs)
// while wopisrc, being just a resource locator, stays part of the action URL.
const editorUrlObject = new URL(data.editorUrl)
const accessToken = editorUrlObject.searchParams.get('access_token') ?? ''
editorUrlObject.searchParams.delete('access_token')
const editorAction = editorUrlObject.toString()
// Editors that support it send the token to Nextcloud in this header rather than in
// every WOPI URL.
const accessHeader = `${data.accessTokenHeader}: ${accessToken}`

const messages = useEditorMessages({
	editorUrl: data.editorUrl,
	editorWindow: () => iframeRef.value?.contentWindow,
})
const { onDocumentLoaded, onClose } = messages

onDocumentLoaded(() => {
	document.title = data.fileName
})

onClose(() => {
	// window.close() only works for popup windows; full-page navigation
	// requires history traversal. Fall back to the office overview if there
	// is no history entry to go back to (e.g. direct URL access).
	if (window.history.length > 1) {
		window.history.back()
	} else {
		window.location.href = generateUrl('/apps/office')
	}
})

// Core can't see input inside the editor's frame, so the editor is asked
useEditorActivity(messages, {
	enabled: needsEditorActivity(data),
})

onMounted(() => {
	formRef.value?.submit()
	// The answer to the warning holds for this opening only
	window.history.replaceState(window.history.state, '', withoutEditMode(window.location.href))
})
</script>

<template>
	<div>
		<form
			ref="formRef"
			:action="editorAction"
			:target="iframeName"
			method="post"
			hidden>
			<input
				v-if="data.accessTokenHeader"
				type="hidden"
				name="access_header"
				:value="accessHeader">
			<input
				v-else
				type="hidden"
				name="access_token"
				:value="accessToken">
			<input type="hidden" name="access_token_ttl" :value="data.accessTokenTtl">
		</form>
		<iframe
			ref="iframeRef"
			:name="iframeName"
			:title="data.fileName"
			allow="clipboard-read; clipboard-write"
			allowfullscreen />
	</div>
</template>

<style scoped>
iframe {
	position: fixed;
	inset: 0;
	width: 100%;
	height: 100%;
	border: none;
}
</style>
