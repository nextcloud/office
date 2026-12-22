<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * Turns editing on, and creates the empty .wopitest file the WOPI validator works on and a
 * write token for it. Prints "<fileId> <token>". Run as the web server user, from the app
 * directory.
 */

use OCA\Office\AppInfo\Application;
use OCA\Office\Db\WopiMapper;
use OCA\Office\Service\DiscoveryService;
use OCA\Office\Service\EditingAvailability;
use OCA\Office\Service\WopiTokenIssuer;
use OCP\Files\IRootFolder;
use OCP\IAppConfig;
use OCP\IConfig;
use OCP\IUserManager;
use OCP\Security\ISecureRandom;
use OCP\Server;

require_once (getenv('NEXTCLOUD_ROOT') ?: '/var/www/html') . '/lib/base.php';
\OC_App::loadApp(Application::APP_ID);

$appConfig = Server::get(IAppConfig::class);

// The validator neither signs requests nor calls from a fixed address.
if (Server::get(DiscoveryService::class)->getProofKeys() !== null
	|| $appConfig->getValueString(Application::APP_ID, 'wopi_allowlist') !== '') {
	fwrite(STDERR, "The editor server publishes proof keys or wopi_allowlist is set, so the validator would be rejected. Use an instance without an editor server.\n");
	exit(1);
}

// While editing is off, sessions have no write rights and every lock and save gets 403.
// `occ office:switch --confirm` would need an editor server that answers, so this records what
// it records. Nothing listens on the placeholder's port, so a discovery fetch fails at once.
$availability = Server::get(EditingAvailability::class);
$legacyApps = $availability->allowsAlongsideLegacyApps() ? [] : $availability->enabledLegacyApps();
if ($legacyApps !== []) {
	fwrite(STDERR, 'Editing stays off while another office app is enabled, disable it first: ' . implode(', ', $legacyApps) . "\n");
	exit(1);
}
if (!$availability->isConnectionConfigured()) {
	$appConfig->setValueString(Application::APP_ID, 'wopi_url', 'http://127.0.0.1:9');
}
$appConfig->setValueString(Application::APP_ID, EditingAvailability::ACTIVATED, 'yes');
// The web server caches app config for up to 3 seconds (OC\AppConfig::LOCAL_CACHE_TTL).
if (Server::get(IConfig::class)->getSystemValueString('memcache.local') !== '') {
	sleep(4);
}

$uid = 'wopi_validator';
$userManager = Server::get(IUserManager::class);
$user = $userManager->get($uid)
	?? $userManager->createUser($uid, Server::get(ISecureRandom::class)->generate(32));
if ($user === false) {
	fwrite(STDERR, "Could not create user $uid\n");
	exit(1);
}

$folder = Server::get(IRootFolder::class)->getUserFolder($uid);
if ($folder->nodeExists('validator.wopitest')) {
	$folder->get('validator.wopitest')->delete();
}
$file = $folder->newFile('validator.wopitest', '');

$issued = Server::get(WopiMapper::class)->generateFileToken(
	fileId: $file->getId(),
	ownerUid: $uid,
	editorUid: $uid,
	version: (string)$file->getMTime(),
	ceiling: WopiTokenIssuer::ceiling(canWrite: true, hideDownload: false, throughLink: false),
	serverHost: getenv('OFFICE_TEST_BASE_URL') ?: 'http://localhost',
);

echo $file->getId() . ' ' . $issued->token() . "\n";
