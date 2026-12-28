<?php
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\AIquila\AppInfo;

use OCA\AIquila\Cowork\CoworkerTaskRegistry;
use OCA\AIquila\Cowork\DocsAskFolderTaskType;
use OCA\AIquila\Cowork\DocsExtractFolderTaskType;
use OCA\AIquila\Cowork\DocsSummarizeFolderTaskType;
use OCA\AIquila\Cowork\DocsTranslateFolderTaskType;
use OCA\AIquila\Cowork\AgentRunTaskType;
use OCA\AIquila\Cowork\VisionClassifyImagesTaskType;
use OCA\AIquila\Public\IAIquila;
use OCA\AIquila\Public\ICoworkManager;
use OCA\AIquila\Service\AIquilaService;
use OCA\AIquila\Service\CoworkManager;
use OCA\AIquila\TaskProcessing\ProviderRegistry;
use OCP\AppFramework\App;
use OCP\AppFramework\Bootstrap\IBootContext;
use OCP\AppFramework\Bootstrap\IBootstrap;
use OCP\AppFramework\Bootstrap\IRegistrationContext;
use Psr\Container\ContainerInterface;

class Application extends App implements IBootstrap {
    public const APP_ID = 'aiquila';

    public function __construct(array $params = []) {
        parent::__construct(self::APP_ID, $params);

        // Load Composer autoloader for Anthropic SDK
        $vendorAutoload = __DIR__ . '/../../vendor/autoload.php';
        if (file_exists($vendorAutoload)) {
            require_once $vendorAutoload;
        }
    }

    public function register(IRegistrationContext $context): void {
        // Register AIquila service for use by other apps
        $context->registerService(IAIquila::class, function ($c) {
            return $c->get(AIquilaService::class);
        });

        // Public Cowork management API for other Nextcloud apps
        $context->registerService(ICoworkManager::class, function ($c) {
            return $c->get(CoworkManager::class);
        });


        // Expose app capabilities via /ocs/v2.php/cloud/capabilities
        $context->registerCapability(\OCA\AIquila\Capabilities\AIquilaCapability::class);

        // Dashboard widgets — conversations, coworkers, and token usage
        $context->registerDashboardWidget(\OCA\AIquila\Dashboard\ConversationsWidget::class);
        $context->registerDashboardWidget(\OCA\AIquila\Dashboard\CoworkersWidget::class);
        $context->registerDashboardWidget(\OCA\AIquila\Dashboard\UsageWidget::class);
        $context->registerDashboardWidget(\OCA\AIquila\Dashboard\CoworkerOutputWidget::class);

        // A user's token usage travels with their account in the user_migration export.
        $context->registerUserMigrator(\OCA\AIquila\UserMigration\UsageMigrator::class);

        // Cowork task-type registry — the set of jobs coworkers can run
        $context->registerService(CoworkerTaskRegistry::class, function (ContainerInterface $c) {
            $visionClassify = $c->get(VisionClassifyImagesTaskType::class);
            assert($visionClassify instanceof VisionClassifyImagesTaskType);
            $docsSummarize = $c->get(DocsSummarizeFolderTaskType::class);
            assert($docsSummarize instanceof DocsSummarizeFolderTaskType);
            $docsTranslate = $c->get(DocsTranslateFolderTaskType::class);
            assert($docsTranslate instanceof DocsTranslateFolderTaskType);
            $docsAsk = $c->get(DocsAskFolderTaskType::class);
            assert($docsAsk instanceof DocsAskFolderTaskType);
            $docsExtract = $c->get(DocsExtractFolderTaskType::class);
            assert($docsExtract instanceof DocsExtractFolderTaskType);

            $agentRun = $c->get(AgentRunTaskType::class);
            assert($agentRun instanceof AgentRunTaskType);

            return new CoworkerTaskRegistry([$visionClassify, $docsSummarize, $docsTranslate, $docsAsk, $docsExtract, $agentRun]);
        });

        // Register AIquila TaskProcessing Providers for Nextcloud Assistant integration
        foreach (ProviderRegistry::PROVIDERS as $provider) {
            $context->registerTaskProcessingProvider($provider);
        }

        // Register notification formatter for AIquila task notifications
        $context->registerNotifierService(\OCA\AIquila\Notifier\AIquilaNotifier::class);

        // Listen for task processing completion events to notify users
        $context->registerEventListener(
            \OCP\TaskProcessing\Events\TaskSuccessfulEvent::class,
            \OCA\AIquila\Listener\TaskSuccessfulListener::class
        );
        $context->registerEventListener(
            \OCP\TaskProcessing\Events\TaskFailedEvent::class,
            \OCA\AIquila\Listener\TaskFailedListener::class
        );

        // Task durations for the OpenMetrics export.
        foreach (\OCA\AIquila\Listener\TaskDurationListener::EVENTS as $event) {
            $context->registerEventListener($event, \OCA\AIquila\Listener\TaskDurationListener::class);
        }

        // By name: the class is only there while the Circles app is enabled.
        $context->registerEventListener(
            'OCA\\Circles\\Events\\CircleDestroyedEvent',
            \OCA\AIquila\Listener\TeamDeletedListener::class
        );

        // Remove a deleted user's coworkers, conversations, projects and prompts.
        $context->registerEventListener(
            \OCP\User\Events\BeforeUserDeletedEvent::class,
            \OCA\AIquila\Listener\UserDeletedListener::class
        );
        $context->registerEventListener(
            \OCP\User\Events\UserDeletedEvent::class,
            \OCA\AIquila\Listener\UserDeletedListener::class
        );

        // Register setup checks for admin overview (Settings → Overview)
        $context->registerSetupCheck(\OCA\AIquila\SetupCheck\ProviderConfigured::class);
        $context->registerSetupCheck(\OCA\AIquila\SetupCheck\ProviderReachable::class);
        $context->registerSetupCheck(\OCA\AIquila\SetupCheck\PhpExtensions::class);
        $context->registerSetupCheck(\OCA\AIquila\SetupCheck\StreamingNotBuffered::class);
        $context->registerSetupCheck(\OCA\AIquila\SetupCheck\TextAssistantAvailable::class);
        $context->registerSetupCheck(\OCA\AIquila\SetupCheck\HetznerModelServed::class);
        $context->registerSetupCheck(\OCA\AIquila\SetupCheck\McpServerReachable::class);

        // Register Unified Search provider for AIquila chat conversations
        $context->registerSearchProvider(\OCA\AIquila\Search\AiquilaSearchProvider::class);

        // Feed conversations into Context Chat (optional app) for the Assistant.
        // The event only fires when Context Chat is installed, so this is inert otherwise.
        $context->registerEventListener(
            \OCP\ContextChat\Events\ContentProviderRegisterEvent::class,
            \OCA\AIquila\Listener\ContextChatProviderListener::class
        );

        // "Ask AIquila" file action in the Files app.
        $context->registerEventListener(
            \OCA\AIquila\Listener\LoadFilesScriptsListener::EVENT,
            \OCA\AIquila\Listener\LoadFilesScriptsListener::class
        );

        // "Process with AIquila" in Settings → Flow (only where Flow runs).
        $context->registerEventListener(
            \OCP\WorkflowEngine\Events\RegisterOperationsEvent::class,
            \OCA\AIquila\Listener\RegisterFlowOperationListener::class
        );

        // The AIquila bot in Talk (only fires where Talk is installed and the
        // bot was set up with occ aiquila:talk-bot install).
        $context->registerEventListener(
            \OCA\AIquila\Listener\TalkBotInvokeListener::EVENT,
            \OCA\AIquila\Listener\TalkBotInvokeListener::class
        );

        // Coworkers that run when files in their input folder change. Inert
        // until an administrator turns coworker triggers on.
        foreach (\OCA\AIquila\Listener\CoworkerFileTriggerListener::EVENTS as $event) {
            $context->registerEventListener($event, \OCA\AIquila\Listener\CoworkerFileTriggerListener::class);
        }

        // AI actions in the Text editor for users without the Assistant app.
        foreach (\OCA\AIquila\Listener\LoadTextAssistantListener::EVENTS as $event) {
            $context->registerEventListener($event, \OCA\AIquila\Listener\LoadTextAssistantListener::class);
        }
    }

    public function boot(IBootContext $context): void {
        // Will be used to load app's main script once we build it
    }
}
