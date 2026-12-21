/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { defineConfig, devices } from '@playwright/test'

// Each editor has its own suite and server setup, see start-nextcloud-server.mjs.
const testDirs: Record<string, string> = {
	'euro-office': './playwright/e2e-euro-office',
	'office-collabora': './playwright/e2e-office-collabora',
}

export default defineConfig({
	testDir: testDirs[process.env.OFFICE_E2E_EDITOR ?? ''] ?? './playwright/e2e',
	forbidOnly: !!process.env.CI,
	retries: process.env.CI ? 1 : 0,
	// One shared SQLite-backed server: parallel user creation races on it.
	workers: 1,
	timeout: 60_000,
	reporter: process.env.CI ? [['github'], ['list'], ['html', { open: 'never' }]] : 'list',
	use: {
		baseURL: process.env.baseURL ?? `http://localhost:${process.env.NEXTCLOUD_PORT ?? 8089}/index.php/`,
		trace: 'retain-on-failure',
		screenshot: 'only-on-failure',
	},
	projects: [
		{ name: 'chromium', use: { ...devices['Desktop Chrome'] } },
	],
	webServer: {
		command: 'node playwright/start-nextcloud-server.mjs',
		// Pulling and configuring Nextcloud and the editor takes a while.
		timeout: 10 * 60 * 1000,
		stdout: 'pipe',
		stderr: 'pipe',
		wait: { stdout: /Office e2e environment is ready/ },
		gracefulShutdown: { signal: 'SIGTERM', timeout: 10_000 },
	},
})
