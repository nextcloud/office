<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Tests\Unit\Middleware;

use OCA\Office\Controller\WopiController;
use OCP\AppFramework\Http\Attribute\Route;
use PHPUnit\Framework\TestCase;

/**
 * The WOPI middlewares (allowlist, proof, gate) act on WopiController only. A WOPI route on any
 * other controller would skip all three, so every route under wopi/ has to be WopiController's.
 */
final class WopiRoutesTest extends TestCase {
	private const APP_ROOT = __DIR__ . '/../../..';

	public function testEveryWopiRouteIsWopiControllers(): void {
		$wopiRoutes = [];
		foreach ($this->routes() as [$controller, $method, $url]) {
			if (preg_match('#^/?wopi(/|$)#i', $url) !== 1) {
				continue;
			}
			$this->assertSame(WopiController::class, $controller, $url . ' is routed to ' . $controller . '::' . $method);
			$wopiRoutes[] = $method;
		}

		// Found the ones that exist, so the scan itself is looking in the right place.
		$this->assertEqualsCanonicalizing(['checkFileInfo', 'getFile', 'putFile', 'executeOperation'], $wopiRoutes);
	}

	/**
	 * Every route of the app, found the way the server finds them: route attributes on the methods of
	 * lib/Controller/*Controller.php, and appinfo/routes.php if there is one.
	 *
	 * @return list<array{string, string, string}> controller class, method, URL
	 */
	private function routes(): array {
		$routes = [];
		foreach (new \DirectoryIterator(self::APP_ROOT . '/lib/Controller') as $file) {
			if (!str_ends_with($file->getFilename(), 'Controller.php')) {
				continue;
			}
			$class = new \ReflectionClass('OCA\\Office\\Controller\\' . $file->getBasename('.php'));
			foreach ($class->getMethods() as $method) {
				foreach ($method->getAttributes(Route::class, \ReflectionAttribute::IS_INSTANCEOF) as $attribute) {
					$routes[] = [$class->getName(), $method->getName(), $attribute->newInstance()->getUrl()];
				}
			}
		}

		$routesFile = self::APP_ROOT . '/appinfo/routes.php';
		if (is_file($routesFile)) {
			/** @var array{routes?: list<array{name: string, url: string}>, ocs?: list<array{name: string, url: string}>} $declared */
			$declared = require $routesFile;
			foreach ([...($declared['routes'] ?? []), ...($declared['ocs'] ?? [])] as $route) {
				[$controller, $method] = explode('#', $route['name'], 2);
				$routes[] = ['OCA\\Office\\Controller\\' . str_replace('_', '', ucwords($controller, '_')) . 'Controller', $method, $route['url']];
			}
		}

		return $routes;
	}
}
