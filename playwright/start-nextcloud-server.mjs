/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/* global process */

import {
	configureNextcloud,
	docker,
	getContainer,
	getContainerName,
	runOcc,
	setSystemConfig,
	startNextcloud,
	stopNextcloud,
	waitOnNextcloud,
} from '@nextcloud/e2e-test-server/docker'
import { readFileSync } from 'node:fs'
import { resolve } from 'node:path'

// The editor containers are named after the Nextcloud one, which is named after the
// checkout. The names and ports can be changed to run a second stack beside this one.
const NEXTCLOUD_PORT = Number(process.env.NEXTCLOUD_PORT ?? 8089)
// collabora: richdocuments with Collabora CODE. euro-office and office-collabora:
// this app's own WOPI host with Euro-Office or Collabora CODE as the editor.
const EDITOR = process.env.OFFICE_E2E_EDITOR ?? 'collabora'
// Each Collabora mode has its own default port, so neither reuses the other's server.
const COLLABORA_PORT = Number(process.env.COLLABORA_PORT ?? (EDITOR === 'office-collabora' ? 9982 : 9980))
const COLLABORA_IMAGE = readFileSync(new URL('./collabora/Dockerfile', import.meta.url), 'utf8').match(/^FROM (\S+)/m)[1]
const COLLABORA_CONTAINER = process.env.COLLABORA_CONTAINER ?? `${getContainerName()}-collabora`
const EURO_OFFICE_PORT = Number(process.env.EURO_OFFICE_PORT ?? 9981)
const EURO_OFFICE_IMAGE = readFileSync(new URL('./euro-office/Dockerfile', import.meta.url), 'utf8').match(/^FROM (\S+)/m)[1]
const EURO_OFFICE_CONTAINER = process.env.EURO_OFFICE_CONTAINER ?? `${getContainerName()}-euro-office`
const EDITOR_DISCOVERY = EDITOR === 'euro-office'
	? `http://127.0.0.1:${EURO_OFFICE_PORT}/hosting/discovery`
	: `http://127.0.0.1:${COLLABORA_PORT}/hosting/discovery`
// Set to a local checkout (with built js/ and vendor/) to test against it
// instead of the app store release or the Text main branch.
const RICHDOCUMENTS_PATH = process.env.RICHDOCUMENTS_PATH
const TEXT_PATH = process.env.TEXT_PATH

async function isUp(url) {
	try {
		return (await fetch(url)).ok
	} catch {
		return false
	}
}

// Both containers only run together after a completed setup: a failed or
// interrupted one removes them again.
async function isServerRunning() {
	return await isUp(`http://127.0.0.1:${NEXTCLOUD_PORT}/status.php`)
		&& await isUp(EDITOR_DISCOVERY)
}

async function bridgeIp(container) {
	const { NetworkSettings } = await container.inspect()
	return NetworkSettings.Networks.bridge.IPAddress
}

async function pull(image) {
	const stream = await docker.pull(image)
	await new Promise((resolve, reject) => docker.modem.followProgress(stream, (err) => err ? reject(err) : resolve()))
}

// The editor container this run created, the only one it removes again.
let editorContainer = null

async function createEditor(options) {
	// A container of the same name is this stack's leftover from an interrupted run.
	await docker.getContainer(options.name).remove({ force: true }).catch(() => {})
	editorContainer = await docker.createContainer(options)
	await editorContainer.start()
	return editorContainer
}

async function removeEditor() {
	await editorContainer?.remove({ force: true }).catch(() => {})
}

async function waitForDiscovery(container, name) {
	for (let tries = 0; tries < 90; tries++) {
		if (await isUp(EDITOR_DISCOVERY)) {
			console.log(`└─ ${name} is ready`)
			return bridgeIp(container)
		}
		await new Promise((resolve) => setTimeout(resolve, 2000))
	}
	throw new Error(`${name} did not become ready`)
}

// Collabora calls back into Nextcloud for WOPI and Nextcloud fetches its
// discovery, so both talk over the docker bridge; the browser reaches Collabora
// through the published port.
async function startCollabora(nextcloudIp, extraParams = []) {
	console.log('Starting Collabora container… 🚀')
	await pull(COLLABORA_IMAGE)
	const container = await createEditor({
		Image: COLLABORA_IMAGE,
		name: COLLABORA_CONTAINER,
		Env: [
			`aliasgroup1=http://${nextcloudIp}`,
			// The URL Collabora advertises in its discovery, which the browser loads.
			`server_name=localhost:${COLLABORA_PORT}`,
			['extra_params=--o:ssl.enable=false --o:home_mode.enable=true', ...extraParams].join(' '),
		],
		HostConfig: {
			// Loopback only: the browser and this script are its only outside clients, and
			// this setup turns the editor's own protections off.
			PortBindings: { '9980/tcp': [{ HostIp: '127.0.0.1', HostPort: String(COLLABORA_PORT) }] },
		},
	})
	return waitForDiscovery(container, 'Collabora')
}

// Nextcloud fetches discovery and Euro-Office calls back for WOPI over the
// docker bridge, so Euro-Office has to accept private addresses; the browser
// loads the editor through the published port (public_wopi_url).
async function startEuroOffice() {
	console.log('Starting Euro-Office container… 🚀')
	await pull(EURO_OFFICE_IMAGE)
	const container = await createEditor({
		Image: EURO_OFFICE_IMAGE,
		name: EURO_OFFICE_CONTAINER,
		Env: [
			'WOPI_ENABLED=true',
			'JWT_ENABLED=false',
			'ALLOW_PRIVATE_IP_ADDRESS=true',
		],
		HostConfig: {
			// Loopback only: the browser and this script are its only outside clients, and
			// this setup turns the editor's own protections off.
			PortBindings: { '80/tcp': [{ HostIp: '127.0.0.1', HostPort: String(EURO_OFFICE_PORT) }] },
		},
	})
	return waitForDiscovery(container, 'Euro-Office')
}

// wopiUrl: the editor's origin as Nextcloud reaches it over the bridge.
async function configureOffice(nextcloudIp, editorIp, wopiUrl, publicPort) {
	await setSystemConfig('allow_local_remote_servers', 'true')
	await runOcc(['config:system:set', 'trusted_domains', '1', `--value=${nextcloudIp}`])
	await runOcc(['config:app:set', 'office', 'wopi_url', `--value=${wopiUrl}`])
	await runOcc(['config:app:set', 'office', 'public_wopi_url', `--value=http://localhost:${publicPort}`])
	await runOcc(['config:app:set', 'office', 'callback_url', `--value=http://${nextcloudIp}`])
	await runOcc(['config:app:set', 'office', 'wopi_allowlist', `--value=${editorIp}`])
	// Editing stays off until the switch; this server has no other office app to disable.
	await runOcc(['office:switch', '--confirm'], { verbose: true })
}

async function configureRichdocuments(nextcloudIp, collaboraIp) {
	if (!RICHDOCUMENTS_PATH) {
		// No release targets the server's development branch yet, hence --force.
		await runOcc(['app:install', '--allow-unstable', '--force', 'richdocuments'], { verbose: true })
	}
	await runOcc(['app:enable', '--force', 'richdocuments'], { verbose: true })

	await setSystemConfig('allow_local_remote_servers', 'true')
	await runOcc(['config:system:set', 'trusted_domains', '1', `--value=${nextcloudIp}`])
	await runOcc(['config:app:set', 'richdocuments', 'wopi_allowlist', `--value=${collaboraIp}`])
	await runOcc([
		'richdocuments:activate-config',
		`--wopi-url=http://${collaboraIp}:9980`,
		`--callback-url=http://${nextcloudIp}/`,
	], { verbose: true })
}

async function start() {
	const mounts = {
		...(RICHDOCUMENTS_PATH && { 'apps-writable/richdocuments': resolve(RICHDOCUMENTS_PATH) }),
		...(TEXT_PATH && { 'apps-writable/text': resolve(TEXT_PATH) }),
	}
	// Never reuse a leftover Nextcloud container: it may be half configured.
	const ip = await startNextcloud('master', true, { exposePort: NEXTCLOUD_PORT, mounts, forceRecreate: true })
	await waitOnNextcloud(ip)
	await configureNextcloud(['text', 'office'])

	const nextcloudIp = await bridgeIp(getContainer())
	if (EDITOR === 'euro-office') {
		const euroOfficeIp = await startEuroOffice()
		await configureOffice(nextcloudIp, euroOfficeIp, `http://${euroOfficeIp}`, EURO_OFFICE_PORT)
	} else if (EDITOR === 'office-collabora') {
		const collaboraIp = await startCollabora(nextcloudIp, [
			// Only an explicit save writes, so a test sees which save reached Nextcloud.
			'--o:per_document.idlesave_duration_secs=0',
			'--o:per_document.autosave_duration_secs=0',
			// Refresh the WOPI lock every few seconds instead of every 15 minutes.
			'--o:storage.wopi.locking.refresh=5',
		])
		await configureOffice(nextcloudIp, collaboraIp, `http://${collaboraIp}:9980`, COLLABORA_PORT)
	} else {
		await configureRichdocuments(nextcloudIp, await startCollabora(nextcloudIp))
	}
	console.log('└─ Office e2e environment is ready')
}

// Only tear down what this process started, so an already running server
// survives a test run that merely reused it.
let started = false

async function stop(exitCode = 0) {
	if (started) {
		process.stderr.write('Stopping Nextcloud server…\n')
		await removeEditor()
		await stopNextcloud()
	}
	process.exit(exitCode)
}

process.on('SIGTERM', () => stop())
process.on('SIGINT', () => stop())

if (await isServerRunning()) {
	console.log('└─ Office e2e environment is ready')
} else {
	started = true
	await start().catch(async (error) => {
		console.error(error)
		await stop(1)
	})
}

// Idle to wait for shutdown
while (true) {
	await new Promise((resolve) => setTimeout(resolve, 5000))
}
