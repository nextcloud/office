<?php

declare(strict_types=1);

use OCA\Office\AppInfo\Application;
use OCP\Util;

/**
 * The page asking how to open a file that saving can damage. Its data (file name) comes from the
 * `edit-warning` initial state.
 */

Util::addScript(Application::APP_ID, Application::APP_ID . '-edit-warning');
Util::addStyle(Application::APP_ID, Application::APP_ID . '-edit-warning');

?>
<div id="office-edit-warning"></div>
