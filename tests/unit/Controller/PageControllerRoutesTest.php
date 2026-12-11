<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Tests\Unit\Controller;

use OCA\Office\Controller\PageController;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;

/**
 * The server matches an app's routes in the order it reads lib/Controller from disk, which
 * depends on the filesystem. So PageController's catch-all must not match another
 * controller's GET route at all, whichever order they end up in.
 */
final class PageControllerRoutesTest extends TestCase {
	/** @return iterable<string, array{string}> */
	public static function otherGetRoutes(): iterable {
		foreach (glob(__DIR__ . '/../../../lib/Controller/*Controller.php') ?: [] as $file) {
			$class = new ReflectionClass('OCA\\Office\\Controller\\' . basename($file, '.php'));
			if ($class->getName() === PageController::class) {
				continue;
			}
			foreach ($class->getMethods() as $method) {
				foreach ($method->getAttributes(FrontpageRoute::class) as $attribute) {
					$route = $attribute->newInstance();
					if ($route->getVerb() === 'GET') {
						yield $class->getShortName() . '::' . $method->getName() => [$route->getUrl()];
					}
				}
			}
		}
	}

	#[DataProvider('otherGetRoutes')]
	public function testCatchAllDoesNotMatchAnotherControllersRoute(string $url): void {
		$path = ltrim((string)preg_replace('/\{[^}]+\}/', '1', $url), '/');

		$this->assertDoesNotMatchRegularExpression(self::catchAllPattern(), $path);
	}

	/** @return iterable<string, array{string}> */
	public static function overviewPaths(): iterable {
		yield 'a creator' => ['documents'];
		yield 'a fallback creator id' => ['richdocuments-odg'];
		yield 'a path below a creator' => ['documents/anything'];
		yield 'a name that only starts like a backend route' => ['openings'];
	}

	#[DataProvider('overviewPaths')]
	public function testCatchAllStillServesTheOverview(string $path): void {
		$this->assertMatchesRegularExpression(self::catchAllPattern(), $path);
	}

	private static function catchAllPattern(): string {
		foreach ((new ReflectionMethod(PageController::class, 'index'))->getAttributes(FrontpageRoute::class) as $attribute) {
			$requirement = $attribute->newInstance()->getRequirements()['path'] ?? null;
			if ($requirement !== null) {
				return '#^(?:' . $requirement . ')$#sD';
			}
		}
		self::fail('PageController::index has no catch-all route');
	}
}
