<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * Turns editing on, publishes the public halves of two new proof keys as an editor server's
 * discovery would, and creates the empty .wopitest file the WOPI validator works on and a
 * write token for it. Prints "<fileId> <token> <proofKey> <oldProofKey>", the keys as base64
 * PKCS#8 private keys for the validator to sign with. Run as the web server user, from the
 * app directory. With --check, only refuses an instance it mustn't change, and changes nothing.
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

// Where this script serves its discovery. Nothing listens there once it has ended.
$placeholder = 'http://127.0.0.1:9981';

// The editor server's settings are replaced, and the validator calls from no fixed address.
// 127.0.0.1:9 is the placeholder this script used to leave.
if (!in_array($appConfig->getValueString(Application::APP_ID, 'wopi_url'), ['', $placeholder, 'http://127.0.0.1:9'], true)
	|| $appConfig->getValueString(Application::APP_ID, 'wopi_allowlist') !== '') {
	fwrite(STDERR, "An editor server or wopi_allowlist is set up. Use an instance without an editor server.\n");
	exit(1);
}

// While editing is off, sessions have no write rights and every lock and save gets 403.
// `occ office:switch --confirm` would need an editor server that answers, so this records what
// it records.
$availability = Server::get(EditingAvailability::class);
$legacyApps = $availability->allowsAlongsideLegacyApps() ? [] : $availability->enabledLegacyApps();
if ($legacyApps !== []) {
	fwrite(STDERR, 'Editing stays off while another office app is enabled, disable it first: ' . implode(', ', $legacyApps) . "\n");
	exit(1);
}
if (in_array('--check', $argv, true)) {
	exit(0);
}

$privateKeys = [];
$proofKey = [];
foreach (['', 'old'] as $prefix) {
	$key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
	if ($key === false || !openssl_pkey_export($key, $pem)) {
		fwrite(STDERR, 'Could not generate a proof key: ' . openssl_error_string() . "\n");
		exit(1);
	}
	$rsa = openssl_pkey_get_details($key)['rsa'];
	$proofKey[] = sprintf('%smodulus="%s" %sexponent="%s"', $prefix, base64_encode($rsa['n']), $prefix, base64_encode($rsa['e']));
	$privateKeys[] = preg_replace('/-----[^-]+-----|\s/', '', $pem);
}

// Discovery is read the way it is from an editor server, so the keys are stored as office
// stores them.
$root = sys_get_temp_dir() . '/office-validator-' . bin2hex(random_bytes(6));
try {
	mkdir($root . '/hosting', 0700, true);
	file_put_contents($root . '/hosting/discovery', '<?xml version="1.0" encoding="utf-8"?><wopi-discovery><net-zone name="external-http"/><proof-key ' . implode(' ', $proofKey) . '/></wopi-discovery>');
	$server = proc_open(
		[PHP_BINARY, '-S', substr($placeholder, strlen('http://')), '-t', $root],
		[0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
		$pipes,
	);
	for ($attempt = 0; $attempt < 50 && !($socket = @fsockopen('127.0.0.1', 9981)); $attempt++) {
		usleep(100_000);
	}
	$appConfig->setValueString(Application::APP_ID, 'wopi_url', $placeholder);
	$stored = Server::get(DiscoveryService::class)->refresh(force: true, acceptUnsigned: true);
} finally {
	if (isset($server) && is_resource($server)) {
		proc_terminate($server);
		proc_close($server);
	}
	@unlink($root . '/hosting/discovery');
	@rmdir($root . '/hosting');
	@rmdir($root);
}
if (!$stored) {
	fwrite(STDERR, "Could not read the discovery with the test proof keys; see the Nextcloud log.\n");
	exit(1);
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

echo $file->getId() . ' ' . $issued->token() . ' ' . implode(' ', $privateKeys) . "\n";
