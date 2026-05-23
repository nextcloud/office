<?php

declare(strict_types=1);

namespace OCA\Office\AppInfo;

use OCA\Office\Listener\AppMenuActionListener;
use OCA\Office\Listener\LoadNavigationEntryListener;
use OCA\Office\Listener\LoadAdditionalScriptsListener;
use OCA\Office\TokenManager;
use OCP\AppFramework\App;
use OCP\AppFramework\Bootstrap\IBootContext;
use OCP\AppFramework\Bootstrap\IBootstrap;
use OCP\AppFramework\Bootstrap\IRegistrationContext;
use OCP\Collaboration\Resources\LoadAdditionalScriptsEvent;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Files\IRootFolder;
use OCP\IURLGenerator;
use OCP\IUserSession;
use OCP\Navigation\Events\LoadAdditionalEntriesEvent;
use Psr\Log\LoggerInterface;

final class Application extends App implements IBootstrap {
	public const APP_ID = 'office';

	/** @psalm-suppress PossiblyUnusedMethod */
	public function __construct() {
		parent::__construct(self::APP_ID);
	}

	#[\Override]
	public function register(IRegistrationContext $context): void {
		$context->registerEventListener(LoadAdditionalEntriesEvent::class, AppMenuActionListener::class);
		$context->registerEventListener(LoadAdditionalEntriesEvent::class, LoadNavigationEntryListener::class);
		$context->registerEventListener(LoadAdditionalScriptsEvent::class, LoadAdditionalScriptsListener::class);

		$context->registerService(TokenManager::class, static function ($c) {
			return new TokenManager(
				$c->get(IRootFolder::class),
				$c->get(\OCA\Office\Db\WopiMapper::class),
				$c->get(IURLGenerator::class),
				$c->get(IEventDispatcher::class),
				$c->get(LoggerInterface::class),
				$c->get(IUserSession::class)->getUser()?->getUID(),
			);
		});
	}

	#[\Override]
	public function boot(IBootContext $context): void {
	}
}
