<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<template>
	<NcGuestContent class="edit-warning">
		<h2 id="edit-warning-title">
			{{ t('office', 'Saving may change this file') }}
		</h2>
		<p id="edit-warning-file" class="edit-warning__file">
			{{ fileName }}
		</p>
		<p id="edit-warning-text">
			{{ t('office', 'If you edit this file here, saving can remove parts of it, such as macros, or change its file type. Open it read-only to leave it as it is.') }}
		</p>
		<div class="edit-warning__actions">
			<!-- Focus starts on this button, so it carries the warning for a screen reader. -->
			<NcButton
				ref="readOnlyButton"
				variant="primary"
				aria-describedby="edit-warning-title edit-warning-file edit-warning-text"
				@click="open('view')">
				{{ t('office', 'Open read-only') }}
			</NcButton>
			<NcButton @click="open('edit')">
				{{ t('office', 'Edit anyway') }}
			</NcButton>
		</div>
	</NcGuestContent>
</template>

<script setup lang="ts">
import { onMounted, useTemplateRef } from 'vue'
import { translate as t } from '@nextcloud/l10n'
import { loadState } from '@nextcloud/initial-state'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcGuestContent from '@nextcloud/vue/components/NcGuestContent'
import { withMode } from '../utils/openingMode.ts'
import type { OpeningMode } from '../utils/openingMode.ts'

const { fileName } = loadState<{ fileName: string }>('office', 'edit-warning')
const readOnlyButton = useTemplateRef('readOnlyButton')

/**
 * Reopen this address with the answer. It replaces this page in the history, so
 * that closing the editor goes back to where the file was opened from.
 *
 * @param {OpeningMode} mode how to open the file
 */
function open(mode: OpeningMode) {
	window.location.replace(withMode(window.location.href, mode))
}

onMounted(() => {
	document.title = fileName
	;(readOnlyButton.value?.$el as HTMLElement).focus()
})
</script>

<style scoped>
.edit-warning {
	box-sizing: border-box;
	/* Some background stays visible on both sides on a phone */
	max-width: min(510px, calc(100% - var(--default-grid-baseline) * 8));
}

.edit-warning__file {
	/* The guest layout takes paragraphs' margins away */
	margin-block-end: calc(var(--default-grid-baseline) * 3);
	font-weight: bold;
	/* A long name without spaces must not widen the page on a phone. */
	overflow-wrap: anywhere;
}

.edit-warning__actions {
	display: flex;
	flex-wrap: wrap;
	justify-content: center;
	gap: calc(var(--default-grid-baseline) * 2);
	margin-block-start: calc(var(--default-grid-baseline) * 4);
}
</style>
