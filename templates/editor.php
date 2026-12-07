<?php

declare(strict_types=1);

use OCA\Office\AppInfo\Application;
use OCP\Util;

/**
 * The editor page. Its data (editor URL, token expiry, file name) comes from the
 * `editor` initial state the controller provides.
 */

Util::addScript(Application::APP_ID, Application::APP_ID . '-editor');
Util::addStyle(Application::APP_ID, Application::APP_ID . '-editor');

?>
<div id="office-editor"></div>
