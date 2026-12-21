<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * Creates the empty .wopitest file the WOPI validator works on and a write token for it.
 * Prints "<fileId> <token>". Run as the web server user, from the app directory.
 */

use OCA\Office\AppInfo\Application;
use OCA\Office\Db\WopiMapper;
use OCA\Office\Service\DiscoveryService;
use OCA\Office\Service\WopiTokenIssuer;
use OCP\Files\IRootFolder;
use OCP\IAppConfig;
use OCP\IUserManager;
use OCP\Security\ISecureRandom;
use OCP\Server;

require_once (getenv('NEXTCLOUD_ROOT') ?: '/var/www/html') . '/lib/base.php';
\OC_App::loadApp(Application::APP_ID);

// The validator neither signs requests nor calls from a fixed address.
if (Server::get(DiscoveryService::class)->getProofKeys() !== null
	|| Server::get(IAppConfig::class)->getValueString(Application::APP_ID, 'wopi_allowlist') !== '') {
	fwrite(STDERR, "The editor server publishes proof keys or wopi_allowlist is set, so the validator would be rejected. Use an instance without an editor server.\n");
	exit(1);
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
