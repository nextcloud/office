<?php

declare(strict_types=1);

namespace OCA\Office\AppInfo;

use OCA\Files_Versions\Events\CreateVersionEvent;
use OCA\Files_Versions\Events\VersionRestoredEvent;
use OCA\Office\Capabilities;
use OCA\Office\Listener\AppDisabledListener;
use OCA\Office\Listener\AppMenuActionListener;
use OCA\Office\Listener\CreateVersionListener;
use OCA\Office\Listener\FileCreatedFromTemplateListener;
use OCA\Office\Listener\FileWrittenListener;
use OCA\Office\Listener\LoadAdditionalScriptsListener;
use OCA\Office\Listener\LoadNavigationEntryListener;
use OCA\Office\Listener\NodeDeletedListener;
use OCA\Office\Listener\RegisterTemplateCreatorListener;
use OCA\Office\Listener\ShareDeletedListener;
use OCA\Office\Listener\UserDeletedListener;
use OCA\Office\Middleware\SaveFailureMiddleware;
use OCA\Office\Middleware\WopiAllowlistMiddleware;
use OCA\Office\Middleware\WopiGateMiddleware;
use OCA\Office\Middleware\WopiProofMiddleware;
use OCA\Office\Service\DiscoveryService;
use OCA\Office\Service\EditorCapabilitiesRefresher;
use OCA\Office\SetupCheck\OfficeSetupChecks;
use OCP\App\Events\AppDisableEvent;
use OCP\AppFramework\App;
use OCP\AppFramework\Bootstrap\IBootContext;
use OCP\AppFramework\Bootstrap\IBootstrap;
use OCP\AppFramework\Bootstrap\IRegistrationContext;
use OCP\AppFramework\Http\Events\BeforeTemplateRenderedEvent;
use OCP\Collaboration\Resources\LoadAdditionalScriptsEvent;
use OCP\Files\Events\Node\BeforeNodeDeletedEvent;
use OCP\Files\Events\Node\NodeDeletedEvent;
use OCP\Files\Events\Node\NodeWrittenEvent;
use OCP\Files\Template\FileCreatedFromTemplateEvent;
use OCP\Files\Template\RegisterTemplateCreatorEvent;
use OCP\IAppConfig;
use OCP\Navigation\Events\LoadAdditionalEntriesEvent;
use OCP\SetupCheck\ISetupCheck;
use OCP\Share\Events\ShareDeletedEvent;
use OCP\User\Events\BeforeUserDeletedEvent;
use OCP\User\Events\UserDeletedEvent;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

final class Application extends App implements IBootstrap {
	public const APP_ID = 'office';

	/** @psalm-suppress PossiblyUnusedMethod */
	public function __construct() {
		parent::__construct(self::APP_ID);
	}

	#[\Override]
	public function register(IRegistrationContext $context): void {
		$context->registerEventListener(AppDisableEvent::class, AppDisabledListener::class);
		$context->registerEventListener(LoadAdditionalEntriesEvent::class, AppMenuActionListener::class);
		$context->registerEventListener(LoadAdditionalEntriesEvent::class, LoadNavigationEntryListener::class);
		$context->registerEventListener(LoadAdditionalScriptsEvent::class, LoadAdditionalScriptsListener::class);
		// Public share pages don't fire LoadAdditionalScriptsEvent.
		$context->registerEventListener(BeforeTemplateRenderedEvent::class, LoadAdditionalScriptsListener::class);
		$context->registerEventListener(RegisterTemplateCreatorEvent::class, RegisterTemplateCreatorListener::class);
		$context->registerEventListener(FileCreatedFromTemplateEvent::class, FileCreatedFromTemplateListener::class);
		$context->registerEventListener(BeforeNodeDeletedEvent::class, NodeDeletedListener::class);
		$context->registerEventListener(NodeDeletedEvent::class, NodeDeletedListener::class);
		// Ahead of other apps' listeners: one that fails keeps those after it from running.
		$context->registerEventListener(NodeWrittenEvent::class, FileWrittenListener::class, 1000);
		// The events of an app that may not be there; then nothing sends them.
		$context->registerEventListener(VersionRestoredEvent::class, FileWrittenListener::class, 1000);
		$context->registerEventListener(CreateVersionEvent::class, CreateVersionListener::class);
		$context->registerEventListener(ShareDeletedEvent::class, ShareDeletedListener::class);
		$context->registerEventListener(BeforeUserDeletedEvent::class, UserDeletedListener::class);
		$context->registerEventListener(UserDeletedEvent::class, UserDeletedListener::class);
		$context->registerCapability(Capabilities::class);
		// Cheap address check first, then the signature, then the token and the rights it carries.
		$context->registerMiddleware(WopiAllowlistMiddleware::class);
		$context->registerMiddleware(WopiProofMiddleware::class);
		$context->registerMiddleware(WopiGateMiddleware::class);
		// Only watches the answer to a save, whichever of the above gave it.
		$context->registerMiddleware(SaveFailureMiddleware::class);
		foreach (OfficeSetupChecks::CLASSES as $setupCheck) {
			$context->registerSetupCheck($setupCheck);
		}
		// The same checks for occ office:check, which runs only office's.
		$context->registerService(OfficeSetupChecks::class, static function (ContainerInterface $c): OfficeSetupChecks {
			$checks = [];
			foreach (OfficeSetupChecks::CLASSES as $id => $class) {
				$check = $c->get($class);
				if (!$check instanceof ISetupCheck) {
					throw new \LogicException($class . ' is not a setup check');
				}
				$checks[$id] = $check;
			}
			return new OfficeSetupChecks($c->get(IAppConfig::class), $c->get(DiscoveryService::class), $c->get(EditorCapabilitiesRefresher::class), $checks, $c->get(LoggerInterface::class));
		});
	}

	#[\Override]
	public function boot(IBootContext $context): void {
	}
}
